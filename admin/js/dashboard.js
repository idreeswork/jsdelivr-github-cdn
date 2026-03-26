/* global JCDN */
'use strict';

(function () {

  const HISTORY_KEY = 'jcdn_upload_history';
  const HISTORY_MAX = 200;

  // ══════════════════════════════════════════════════════════════════
  // SECTION 1 — RUNS ON ALL TABS
  // Status fetch, modal, revert handler.
  // These elements are always in the DOM regardless of active tab.
  // ══════════════════════════════════════════════════════════════════

  // ── 1a: Status fetch (token health + rate limit + repo size) ──────
  // Runs on every page load of the plugin dashboard.
  // Repo size → #jcdn-repo-size (Settings tab)
  // Rate remaining → #jcdn-rate-remaining (Migrate tab)
  // Banners → #jcdn-status-banner (always rendered in header)

  if (JCDN.configured === 'yes') {
    fetch(JCDN.statusUrl, { headers: { 'X-WP-Nonce': JCDN.nonce } })
      .then(r => r.json())
      .then(function (d) {
        if (!d.configured) return;

        var html = '';

        // Token invalid / expired
        if (!d.token_valid) {
          html += '<div class="jcdn-notice jcdn-notice-error">' +
            '<span class="dashicons dashicons-dismiss"></span> ' +
            '<strong>GitHub token is invalid or expired.</strong> ' + esc(d.token_error || '') +
            ' <a href="?page=jcdn-dashboard&tab=settings">Go to Settings</a> to enter a new token.' +
            '</div>';
        }

        // Token expiring within 14 days
        if (d.token_valid && d.token_expires) {
          var expiry   = new Date(d.token_expires.replace(' UTC', 'Z'));
          var daysLeft = Math.floor((expiry - Date.now()) / 86400000);
          if (!isNaN(daysLeft) && daysLeft <= 14) {
            var cls = daysLeft <= 3 ? 'jcdn-notice-error' : 'jcdn-notice-warn';
            html += '<div class="jcdn-notice ' + cls + '">' +
              '<span class="dashicons dashicons-warning"></span> ' +
              '<strong>GitHub token expires in ' + daysLeft + ' day' + (daysLeft !== 1 ? 's' : '') + '</strong>' +
              ' (' + esc(d.token_expires) + '). ' +
              '<a href="https://github.com/settings/personal-access-tokens" target="_blank" rel="noopener">Renew it now</a>' +
              ' before uploads stop working.</div>';
          }
        }

        // Rate limit under 200
        if (d.token_valid && d.rate_remaining !== null && d.rate_remaining < 200) {
          html += '<div class="jcdn-notice jcdn-notice-warn">' +
            '<span class="dashicons dashicons-warning"></span> ' +
            '<strong>GitHub API rate limit low:</strong> ' +
            d.rate_remaining + ' / ' + d.rate_limit + ' requests remaining this hour. ' +
            'Resets at the top of the hour.</div>';
        }

        var banner = document.getElementById('jcdn-status-banner');
        if (banner && html) {
          banner.innerHTML = html;
          banner.style.display = '';
        }

        // Repo size — only present on Settings tab
        var repoSizeEl = document.getElementById('jcdn-repo-size');
        if (repoSizeEl && d.repo_size_kb !== null) {
          var mb        = (d.repo_size_kb / 1024).toFixed(1);
          var sizeStyle = '';
          if (d.repo_size_kb > 700 * 1024)     sizeStyle = 'color:#d63638;font-weight:700;';
          else if (d.repo_size_kb > 400 * 1024) sizeStyle = 'color:#d97706;font-weight:700;';
          repoSizeEl.innerHTML =
            'Repo size: <strong style="' + sizeStyle + '">' + mb + ' MB</strong>' +
            ' <span style="color:#999;">/ ~1 GB recommended max</span>';
        }

        // Rate remaining — only present on Migrate tab
        var rateEl = document.getElementById('jcdn-rate-remaining');
        if (rateEl && d.rate_remaining !== null) {
          rateEl.textContent = d.rate_remaining.toLocaleString();
          if (d.rate_remaining < 200) rateEl.style.color = '#d63638';
        }
      })
      .catch(function () {}); // Non-critical — fail silently
  }

  // ── 1b: SPA Tab Switching ─────────────────────────────────────────
  // Intercept tab link clicks — show/hide panels in DOM, update URL.
  // No page reload on tab switch. Pagination links inside Library tab
  // still do full navigation (they need fresh DB data — correct behaviour).

  (function () {
    var tabs   = document.querySelectorAll('.jcdn-tab');
    var panels = document.querySelectorAll('.jcdn-panel');

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function (e) {
        // Let pagination / filter links inside the Library panel do full reloads
        var slug = new URL(tab.href, location.href).searchParams.get('tab') || 'upload';

        // Hide all panels, show target
        panels.forEach(function (p) { p.style.display = 'none'; });
        var target = document.querySelector('.jcdn-panel[data-tab="' + slug + '"]');
        if (target) target.style.display = '';

        // Update tab active state
        tabs.forEach(function (t) { t.classList.remove('jcdn-tab-active'); });
        tab.classList.add('jcdn-tab-active');

        // Push URL without reload
        history.replaceState(null, '', tab.href);

        e.preventDefault();
      });
    });
  }());

  // ── 1c: Apply-to-Post Modal ────────────────────────────────────────
  // The modal is always rendered in the DOM (by render_apply_modal()).
  // Any tab can call openModal(url) to show it.

  var modalOverlay   = document.getElementById('jcdn-modal-overlay');
  var modalClose     = document.getElementById('jcdn-modal-close');
  var modalThumb     = document.getElementById('jcdn-modal-thumb');
  var modalUrlEl     = document.getElementById('jcdn-modal-url');
  var paSearch       = document.getElementById('jcdn-pa-search');
  var paResults      = document.getElementById('jcdn-pa-results');
  var paSelectedWrap = document.getElementById('jcdn-pa-selected-wrap');
  var paSelectedSpan = document.getElementById('jcdn-pa-selected');
  var setFeaturedBtn = document.getElementById('jcdn-set-featured');
  var paFeedback     = document.getElementById('jcdn-pa-feedback');
  var altWrap        = document.getElementById('jcdn-alt-wrap');
  var altInput       = document.getElementById('jcdn-alt-input');
  var altSource      = document.getElementById('jcdn-alt-source');
  var currentFeat    = document.getElementById('jcdn-current-featured');
  var currentFeatThumb = document.getElementById('jcdn-cf-thumb');

  var currentUrl      = null;
  var selectedPostId  = null;
  var selectedTitle   = null;
  var postCache       = [];
  var searchTimer     = null;

  function openModal(url) {
    if (!modalOverlay) return;
    currentUrl     = url;
    selectedPostId = null;
    selectedTitle  = null;

    // Reset state
    if (paSearch)         { paSearch.value = ''; }
    if (paResults)        { paResults.innerHTML = ''; paResults.style.display = 'none'; }
    if (paSelectedWrap)   { paSelectedWrap.style.display = 'none'; }
    if (paSelectedSpan)   { paSelectedSpan.textContent = ''; }
    if (setFeaturedBtn)   { setFeaturedBtn.disabled = true; }
    if (paFeedback)       { paFeedback.className = 'jcdn-pa-feedback'; paFeedback.innerHTML = ''; }
    if (altWrap)          { altWrap.style.display = 'none'; }
    if (altInput)         { altInput.value = ''; }
    if (altSource)        { altSource.textContent = ''; }
    if (currentFeat)      { currentFeat.style.display = 'none'; }
    if (currentFeatThumb) { currentFeatThumb.src = ''; }

    // Set preview
    if (modalThumb) {
      modalThumb.src = url;
      modalThumb.onerror = function () { this.style.display = 'none'; };
    }
    if (modalUrlEl) modalUrlEl.textContent = url;

    modalOverlay.style.display = '';
    document.body.style.overflow = 'hidden';

    // Pre-load posts after a short delay so the modal is visible first
    setTimeout(function () { loadPosts(''); }, 80);
  }

  function closeModal() {
    if (!modalOverlay) return;
    modalOverlay.style.display = 'none';
    document.body.style.overflow = '';
    // Full state reset so re-opening is always clean
    if (paSearch)         { paSearch.value = ''; }
    if (paResults)        { paResults.innerHTML = ''; paResults.style.display = 'none'; }
    if (paSelectedWrap)   { paSelectedWrap.style.display = 'none'; }
    if (altWrap)          { altWrap.style.display = 'none'; }
    if (currentFeat)      { currentFeat.style.display = 'none'; }
    if (paFeedback)       { paFeedback.className = 'jcdn-pa-feedback'; paFeedback.innerHTML = ''; }
    selectedPostId = null;
    selectedTitle  = null;
  }

  if (modalClose) modalClose.addEventListener('click', closeModal);

  // Click on overlay backdrop (outside the modal card) closes modal
  if (modalOverlay) {
    modalOverlay.addEventListener('click', function (e) {
      if (e.target === modalOverlay) closeModal();
    });
    // Escape key
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && modalOverlay.style.display !== 'none') closeModal();
    });
  }

  // Post search
  if (paSearch) {
    paSearch.addEventListener('focus', function () {
      if (postCache.length) renderPostList(postCache);
    });
    paSearch.addEventListener('input', function () {
      clearTimeout(searchTimer);
      var q = paSearch.value.trim();
      searchTimer = setTimeout(function () { loadPosts(q); }, 280);
    });
  }

  async function loadPosts(q) {
    try {
      var url = JCDN.postsUrl + (q ? '?s=' + encodeURIComponent(q) : '');
      var r   = await fetch(url, { headers: { 'X-WP-Nonce': JCDN.nonce } });
      var d   = await r.json();
      postCache = d.posts || [];
      renderPostList(postCache);
    } catch { postCache = []; }
  }

  function renderPostList(posts) {
    if (!paResults) return;
    if (!posts.length) {
      paResults.innerHTML = '<div class="jcdn-pa-no-results">No posts found.</div>';
    } else {
      paResults.innerHTML = posts.map(function (p) {
        return '<div class="jcdn-pa-item" data-id="' + p.id + '" data-title="' + esc(p.title) + '">' +
          '<span class="jcdn-pa-type">' + esc(p.type) + '</span>' +
          esc(p.title) +
          '</div>';
      }).join('');
      paResults.querySelectorAll('.jcdn-pa-item').forEach(function (el) {
        el.addEventListener('click', function () {
          selectPost(parseInt(el.dataset.id, 10), el.dataset.title);
        });
      });
    }
    paResults.style.display = '';
  }

  function selectPost(id, title) {
    selectedPostId = id;
    selectedTitle  = title;
    if (paResults)      paResults.style.display = 'none';
    if (paSearch)       paSearch.value = '';
    if (paSelectedSpan) paSelectedSpan.textContent = '\u201c' + title + '\u201d';
    if (paSelectedWrap) paSelectedWrap.style.display = '';
    if (setFeaturedBtn) setFeaturedBtn.disabled = false;
    if (paFeedback)     { paFeedback.className = 'jcdn-pa-feedback'; paFeedback.innerHTML = ''; }

    // Fetch post meta: alt suggestion + current featured image
    fetch(JCDN.postMetaUrl + id, { headers: { 'X-WP-Nonce': JCDN.nonce } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.success) return;
        if (altWrap && altInput) {
          altInput.value = d.suggested_alt || '';
          if (altSource) altSource.textContent = d.alt_source ? '(\u00a0from ' + d.alt_source + '\u00a0)' : '';
          altWrap.style.display = '';
        }
        if (currentFeat && currentFeatThumb && d.current_featured) {
          currentFeatThumb.src = d.current_featured;
          currentFeat.style.display = '';
        }
      })
      .catch(function () {});
  }

  if (setFeaturedBtn) {
    setFeaturedBtn.addEventListener('click', async function () {
      if (!selectedPostId || !currentUrl) return;
      var lbl = setFeaturedBtn.querySelector('.btn-label');
      setFeaturedBtn.disabled = true;
      if (lbl) lbl.textContent = 'Setting\u2026';
      try {
        var r = await fetch(JCDN.setFeaturedUrl + selectedPostId, {
          method: 'POST',
          headers: { 'X-WP-Nonce': JCDN.nonce, 'Content-Type': 'application/json' },
          body: JSON.stringify({ url: currentUrl, alt: altInput ? altInput.value.trim() : '' }),
        });
        var d = await r.json();
        if (d.success) {
          paFeedback.className = 'jcdn-pa-feedback jcdn-pa-ok';
          paFeedback.innerHTML =
            '<span class="dashicons dashicons-yes-alt"></span> Featured image set on \u201c' +
            esc(selectedTitle) + '\u201d \u2014 ' +
            '<a href="' + esc(d.edit_url) + '" target="_blank" rel="noopener">view post</a>';
        } else {
          paFeedback.className   = 'jcdn-pa-feedback jcdn-pa-err';
          paFeedback.innerHTML   = '<span class="dashicons dashicons-dismiss"></span> ' + esc(d.message || 'Failed');
        }
      } catch {
        paFeedback.className   = 'jcdn-pa-feedback jcdn-pa-err';
        paFeedback.innerHTML   = '<span class="dashicons dashicons-dismiss"></span> Network error';
      }
      setFeaturedBtn.disabled = false;
      if (lbl) lbl.textContent = 'Set as Featured Image';
    });
  }

  // OG button removed

  // ── 1c: Library Tab — Revert handler ──────────────────────────────
  // Works on library tab regardless of upload tab elements existing.

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.jcdn-revert-btn');
    if (!btn) return;
    var id = btn.dataset.id;
    if (!confirm('Remove CDN URL from this image?\n\nIt will revert to your WP server URL. The file in GitHub and the jsDelivr URL remain intact — only the WordPress link is removed.')) return;
    var orig = btn.innerHTML;
    btn.disabled  = true;
    btn.innerHTML = '<span class="dashicons dashicons-update"></span> Reverting\u2026';

    fetch(JCDN.revertUrl + id, {
      method: 'POST',
      headers: { 'X-WP-Nonce': JCDN.nonce, 'Content-Type': 'application/json' },
    })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (d.success) {
        // Swap card state: remove CDN badge, show Push button
        var card = document.getElementById('jcdn-card-' + id);
        if (card) {
          card.classList.remove('jcdn-card-done');
          var badge = card.querySelector('.jcdn-card-badge');
          if (badge) badge.remove();
          var cardBody = card.querySelector('.jcdn-card-body');
          if (cardBody) {
            var btnWrap = cardBody.querySelector('div');
            if (btnWrap) {
              btnWrap.innerHTML =
                '<button class="jcdn-btn jcdn-btn-sm jcdn-btn-primary jcdn-push-btn" data-id="' + id + '">' +
                '<span class="dashicons dashicons-upload"></span> Push to CDN</button>' +
                '<div class="jcdn-push-error" id="jcdn-err-' + id + '" style="display:none;font-size:10px;color:#d63638;margin-top:3px;"></div>';
            }
          }
        }
      } else {
        btn.disabled  = false;
        btn.innerHTML = orig;
        alert('Revert failed: ' + (d.message || 'Unknown error'));
      }
    })
    .catch(function () {
      btn.disabled  = false;
      btn.innerHTML = orig;
      alert('Network error — please try again.');
    });
  });

  // ══════════════════════════════════════════════════════════════════
  // SECTION 2 — UPLOAD TAB ONLY
  // Only runs when the dropzone element exists (Upload tab).
  // ══════════════════════════════════════════════════════════════════

  var dropzone = document.getElementById('jcdn-dropzone');
  if (dropzone) {
    var fileInput    = document.getElementById('jcdn-file-input');
    var queuePanel   = document.getElementById('jcdn-queue');
    var queueList    = document.getElementById('jcdn-queue-list');
    var resPanel     = document.getElementById('jcdn-results');
    var resList      = document.getElementById('jcdn-results-list');
    var historyList  = document.getElementById('jcdn-history-list');
    var histEmpty    = document.getElementById('jcdn-history-empty');
    var histCopyAll  = document.getElementById('jcdn-history-copy-all');
    var histClear    = document.getElementById('jcdn-history-clear');
    var uploadAllBtn = document.getElementById('jcdn-upload-all');
    var clearQueueBtn= document.getElementById('jcdn-clear-queue');
    var copyAllBtn   = document.getElementById('jcdn-copy-all');
    var clearResBtn  = document.getElementById('jcdn-clear-results');

    var queue   = [];
    var results = [];
    var busy    = false;

    // ── Drop zone ────────────────────────────────────────────────────
    dropzone.addEventListener('dragover',  function (e) { e.preventDefault(); dropzone.classList.add('drag-over'); });
    dropzone.addEventListener('dragleave', function ()  { dropzone.classList.remove('drag-over'); });
    dropzone.addEventListener('drop', function (e) {
      e.preventDefault();
      dropzone.classList.remove('drag-over');
      addFiles(Array.from((e.dataTransfer || {}).files || []));
    });
    dropzone.addEventListener('click', function () { fileInput.click(); });
    fileInput.addEventListener('change', function () { addFiles(Array.from(fileInput.files)); fileInput.value = ''; });

    // Ctrl+V / Cmd+V — paste image from clipboard directly into queue
    document.addEventListener('paste', function (e) {
      // Don't intercept paste inside text inputs
      var tag = document.activeElement ? document.activeElement.tagName : '';
      if (tag === 'INPUT' || tag === 'TEXTAREA') return;
      var items = (e.clipboardData || {}).items || [];
      var files = [];
      for (var i = 0; i < items.length; i++) {
        if (items[i].kind === 'file' && items[i].type.startsWith('image/')) {
          var f = items[i].getAsFile();
          if (f) files.push(f);
        }
      }
      if (files.length) { addFiles(files); e.preventDefault(); }
    });

    function addFiles(files) {
      var ok = ['image/jpeg','image/png','image/gif','image/webp','image/svg+xml'];
      files.forEach(function (f) {
        if (!ok.includes(f.type)) return;
        if (f.size > 100 * 1024 * 1024) { alert(f.name + ' exceeds 100 MB'); return; }
        var id      = 'q' + Date.now() + Math.random().toString(36).slice(2, 6);
        var preview = URL.createObjectURL(f);
        queue.push({ id: id, file: f, preview: preview, status: 'pending' });
        prependEl(queueList, makeQueueItem(id, f, preview));
      });
      if (queue.length) queuePanel.style.display = '';
    }

    // Convert original filename to a clean URL slug
    function toSlug(str) {
      return str
        .toLowerCase()
        .replace(/\.[^.]+$/, '')         // strip extension
        .replace(/[^a-z0-9\s\-]/g, '')   // strip unsafe chars
        .trim()
        .replace(/[\s_]+/g, '-')         // spaces → hyphens
        .replace(/-+/g, '-')             // collapse doubles
        .replace(/^-+|-+$/g, '');        // trim edges
    }

    function makeQueueItem(id, file, preview) {
      var slug = toSlug(file.name) || 'image';
      var ext  = (file.name.match(/\.([^.]+)$/) || ['',''])[1].toLowerCase();
      var el   = document.createElement('div');
      el.className = 'jcdn-queue-item';
      el.id        = 'qi-' + id;
      el.innerHTML =
        '<img class="jcdn-qi-thumb" src="' + esc(preview) + '" alt="">' +
        '<div class="jcdn-qi-info">' +
          '<div class="jcdn-qi-name-row">' +
            '<input class="jcdn-qi-slug" id="slug-' + id + '" type="text" value="' + esc(slug) + '" ' +
              'placeholder="image-slug" title="Filename used in GitHub (letters, numbers, hyphens)" ' +
              'spellcheck="false" autocomplete="off">' +
            '<span class="jcdn-qi-ext">.' + esc(ext) + '</span>' +
          '</div>' +
          '<div class="jcdn-qi-size">' + fmtBytes(file.size) + '</div>' +
          '<div class="jcdn-qi-prog-wrap"><div class="jcdn-qi-prog-fill" id="p-' + id + '" style="width:0"></div></div>' +
        '</div>' +
        '<span class="jcdn-qi-status st-pending" id="s-' + id + '">Queued</span>' +
        '<button class="jcdn-qi-remove" data-id="' + id + '" title="Remove">' +
          '<span class="dashicons dashicons-no-alt"></span>' +
        '</button>';
      el.querySelector('.jcdn-qi-remove').addEventListener('click', function () { removeQueueItem(id); });

      // Live-sanitize as user types — only allow valid slug chars
      var inp = el.querySelector('.jcdn-qi-slug');
      inp.addEventListener('input', function () {
        var pos = this.selectionStart;
        this.value = this.value.toLowerCase().replace(/[^a-z0-9\-]/g, '-').replace(/-+/g, '-');
        try { this.setSelectionRange(pos, pos); } catch(e) {}
      });
      inp.addEventListener('blur', function () {
        this.value = (this.value.replace(/^-+|-+$/g, '') || slug);
      });

      return el;
    }

    function removeQueueItem(id) {
      var idx = queue.findIndex(function (q) { return q.id === id; });
      if (idx !== -1) { URL.revokeObjectURL(queue[idx].preview); queue.splice(idx, 1); }
      var el = document.getElementById('qi-' + id);
      if (el) el.remove();
      if (!queue.length) queuePanel.style.display = 'none';
    }

    if (clearQueueBtn) clearQueueBtn.addEventListener('click', function () {
      queue.forEach(function (q) { URL.revokeObjectURL(q.preview); });
      queue.length = 0;
      queueList.innerHTML = '';
      queuePanel.style.display = 'none';
    });

    if (uploadAllBtn) uploadAllBtn.addEventListener('click', function () { if (!busy) runUploads(); });

    async function runUploads() {
      busy = true;
      uploadAllBtn.disabled  = true;
      uploadAllBtn.innerHTML = '<span class="dashicons dashicons-update jcdn-spin"></span> Uploading\u2026';

      var pending  = queue.filter(function (q) { return q.status === 'pending'; });
      var isBatch  = pending.length > 1;
      var lastUrl  = null;
      var CONCURRENT = 2;
      var active = 0, index = 0;

      await new Promise(function (resolve) {
        function next() {
          if (index >= pending.length && active === 0) { resolve(); return; }
          while (active < CONCURRENT && index < pending.length) {
            (function (it) {
              active++;
              uploadOne(it, isBatch).then(function (url) {
                if (url) lastUrl = url;
                active--; next();
              });
            }(pending[index++]));
          }
        }
        next();
      });

      busy = false;
      uploadAllBtn.disabled  = false;
      uploadAllBtn.innerHTML = '<span class="dashicons dashicons-upload"></span> Upload All';
      queue.filter(function (q) { return q.status === 'done'; }).forEach(function (q) { removeQueueItem(q.id); });
      if (isBatch && lastUrl) { openModal(lastUrl); }
    }

    // Returns CDN URL on success, null on failure.
    // isBatch suppresses per-upload modal (batch opens it once at the end).
    async function uploadOne(item, isBatch) {
      setSt(item.id, 'uploading', 'Uploading\u2026');
      setProg(item.id, 30);

      var fd = new FormData();
      fd.append('file', item.file);

      // Read the slug the user set (or default) and send it as custom_name
      var slugEl = document.getElementById('slug-' + item.id);
      var slug   = slugEl ? (slugEl.value.trim().replace(/^-+|-+$/g, '') || toSlug(item.file.name)) : '';
      if (slug) fd.append('custom_name', slug);

      try {
        var res  = await fetch(JCDN.uploadUrl, { method: 'POST', headers: { 'X-WP-Nonce': JCDN.nonce }, body: fd });
        setProg(item.id, 80);
        var data = await res.json();

        if (!res.ok || !data.success) {
          setSt(item.id, 'error', data.message || 'Failed');
          setProg(item.id, 0);
          return null;
        }

        setProg(item.id, 100);
        item.status = 'done';
        setSt(item.id, 'done', data.duplicate ? 'Duplicate' : 'Done');

        var url = data.data.jsdelivr_url;
        results.push({ name: item.file.name, url: url, preview: item.preview });
        prependEl(resList, makeResultItem(item.file.name, url, item.preview));
        resPanel.style.display = '';

        historyAdd({ name: item.file.name, url: url, date: new Date().toISOString() });

        if (!isBatch) openModal(url);
        return url;

      } catch {
        setSt(item.id, 'error', 'Network error');
        setProg(item.id, 0);
        return null;
      }
    }

    function makeResultItem(name, url, preview) {
      var el       = document.createElement('div');
      el.className = 'jcdn-result-item';
      el.innerHTML =
        '<img class="jcdn-ri-thumb" src="' + esc(preview) + '" alt="" onerror="this.style.display=\'none\'">' +
        '<div class="jcdn-ri-info">' +
          '<div class="jcdn-ri-name">' + esc(name) + '</div>' +
          '<div class="jcdn-ri-url-row">' +
            '<a class="jcdn-ri-url" href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(url) + '</a>' +
            '<button class="jcdn-icon-btn jcdn-copy-url-btn" title="Copy URL" data-url="' + esc(url) + '">' +
              '<span class="dashicons dashicons-clipboard"></span>' +
            '</button>' +
            '<button class="jcdn-icon-btn jcdn-apply-btn" title="Apply to Post" data-url="' + esc(url) + '">' +
              '<span class="dashicons dashicons-admin-links"></span>' +
            '</button>' +
          '</div>' +
        '</div>';
      return el;
    }

    if (copyAllBtn)  copyAllBtn.addEventListener('click',  function () { copy(results.map(function (r) { return r.url; }).join('\n'), copyAllBtn); });
    if (clearResBtn) clearResBtn.addEventListener('click', function () {
      results.length = 0;
      resList.innerHTML = '';
      resPanel.style.display = 'none';
    });

    // ── History ──────────────────────────────────────────────────────

    function historyLoad() {
      try { return JSON.parse(localStorage.getItem(HISTORY_KEY) || '[]'); }
      catch { return []; }
    }

    function historyAdd(entry) {
      var list = historyLoad().filter(function (h) { return h.url !== entry.url; });
      list.unshift(entry);
      if (list.length > HISTORY_MAX) list.length = HISTORY_MAX;
      try { localStorage.setItem(HISTORY_KEY, JSON.stringify(list)); } catch {}
      if (historyList) prependEl(historyList, makeHistoryItem(entry));
      historyUpdateUI();
    }

    function historyDelete(url) {
      var list = historyLoad().filter(function (h) { return h.url !== url; });
      try { localStorage.setItem(HISTORY_KEY, JSON.stringify(list)); } catch {}
      var el = document.querySelector('.jcdn-history-item[data-url="' + CSS.escape(url) + '"]');
      if (el) el.remove();
      historyUpdateUI();
    }

    function historyUpdateUI() {
      var count = historyLoad().length;
      if (histEmpty)   histEmpty.style.display   = count ? 'none' : '';
      if (histCopyAll) histCopyAll.style.display = count ? ''     : 'none';
    }

    function makeHistoryItem(entry) {
      var date    = new Date(entry.date);
      var dateStr = isNaN(date.getTime()) ? '' : date.toLocaleString(undefined, {
        month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit',
      });
      var el       = document.createElement('div');
      el.className = 'jcdn-history-item';
      el.dataset.url = entry.url;
      el.innerHTML =
        '<img class="jcdn-hi-thumb" src="' + esc(entry.url) + '" alt="" loading="lazy"' +
          ' onerror="this.style.display=\'none\'">' +
        '<div class="jcdn-hi-info">' +
          '<div class="jcdn-hi-name">' + esc(entry.name) + '</div>' +
          '<div class="jcdn-hi-date">' + esc(dateStr) + '</div>' +
          '<a class="jcdn-hi-url" href="' + esc(entry.url) + '" target="_blank" rel="noopener">' + esc(entry.url) + '</a>' +
        '</div>' +
        '<div class="jcdn-hi-actions">' +
          '<button class="jcdn-icon-btn jcdn-copy-url-btn" title="Copy URL" data-url="' + esc(entry.url) + '">' +
            '<span class="dashicons dashicons-clipboard"></span>' +
          '</button>' +
          '<button class="jcdn-icon-btn jcdn-apply-btn" title="Apply to Post" data-url="' + esc(entry.url) + '">' +
            '<span class="dashicons dashicons-admin-links"></span>' +
          '</button>' +
          '<button class="jcdn-icon-btn jcdn-icon-btn-danger jcdn-hi-del" title="Remove">' +
            '<span class="dashicons dashicons-trash"></span>' +
          '</button>' +
        '</div>';
      el.querySelector('.jcdn-hi-del').addEventListener('click', function () { historyDelete(entry.url); });
      return el;
    }

    function historyRenderAll() {
      if (!historyList) return;
      historyList.innerHTML = '';
      historyLoad().forEach(function (e) { historyList.appendChild(makeHistoryItem(e)); });
      historyUpdateUI();
    }

    if (histClear) histClear.addEventListener('click', function () {
      if (!confirm('Clear all upload history? This cannot be undone.')) return;
      try { localStorage.removeItem(HISTORY_KEY); } catch {}
      if (historyList) historyList.innerHTML = '';
      historyUpdateUI();
    });

    if (histCopyAll) histCopyAll.addEventListener('click', function () {
      copy(historyLoad().map(function (h) { return h.url; }).join('\n'), histCopyAll);
    });

    historyRenderAll();
  } // end if (dropzone)

  // ══════════════════════════════════════════════════════════════════
  // SECTION 3 — MIGRATE TAB ONLY
  // ══════════════════════════════════════════════════════════════════

  var startBtn   = document.getElementById('jcdn-migrate-start');
  var pauseBtn   = document.getElementById('jcdn-migrate-pause');
  var logPanel   = document.getElementById('jcdn-log');
  var logBody    = document.getElementById('jcdn-log-body');
  var logSum     = document.getElementById('jcdn-log-summary');
  var progBar    = document.getElementById('jcdn-prog-bar');
  var progLbl    = document.getElementById('jcdn-prog-label');
  var webpToggle = document.getElementById('jcdn-migrate-webp');

  var migRunning = false;
  var migOk = 0, migFail = 0, migDupe = 0;
  var migTotal = JCDN.stats ? JCDN.stats.total : 0;
  var migDone  = JCDN.stats ? JCDN.stats.migrated : 0;

  if (startBtn) {
    startBtn.addEventListener('click', function () {
      migRunning = true;
      startBtn.style.display = 'none';
      if (pauseBtn) pauseBtn.style.display = '';
      if (logPanel) logPanel.style.display = '';
      var mode = webpToggle && webpToggle.checked ? ' (with WebP conversion)' : '';
      logLine('info', 'Migration started' + mode + '\u2026');
      runMigrate();
    });
  }

  if (pauseBtn) {
    pauseBtn.addEventListener('click', function () {
      migRunning = false;
      pauseBtn.style.display = 'none';
      if (startBtn) {
        startBtn.style.display  = '';
        startBtn.innerHTML = '<span class="dashicons dashicons-controls-play"></span> Resume Migration';
      }
      logLine('info', 'Paused.');
    });
  }

  async function runMigrate() {
    // Uses /jcdn/v1/pending — only returns IDs not yet on CDN.
    // As each batch is migrated, those IDs leave the pending list.
    // We always fetch the next batch from the top of the pending queue.
    while (migRunning) {
      var ids = await fetchPendingIds();
      if (!ids.length) {
        logLine('info', 'Finished! ' + migOk + ' migrated \xb7 ' + migDupe + ' duplicates \xb7 ' + migFail + ' errors.');
        migRunning = false;
        if (pauseBtn) pauseBtn.style.display = 'none';
        if (startBtn) {
          startBtn.innerHTML = '<span class="dashicons dashicons-yes-alt"></span> Done';
          startBtn.disabled  = true;
          startBtn.style.display = '';
        }
        break;
      }
      for (var i = 0; i < ids.length; i++) {
        if (!migRunning) break;
        await migrateOne(ids[i]);
      }
    }
  }

  async function fetchPendingIds() {
    try {
      var r = await fetch(JCDN.pendingUrl + '?per_page=50', { headers: { 'X-WP-Nonce': JCDN.nonce } });
      if (!r.ok) return [];
      var d = await r.json();

      // Update total pending count from fresh data
      if (d.total_pending !== undefined) {
        migTotal = migDone + d.total_pending;
      }
      return d.ids || [];
    } catch { return []; }
  }

  async function migrateOne(id) {
    var convertWebp = webpToggle ? webpToggle.checked : false;
    try {
      var r = await fetch(JCDN.migrateUrl + id, {
        method: 'POST',
        headers: { 'X-WP-Nonce': JCDN.nonce, 'Content-Type': 'application/json' },
        body: JSON.stringify({ convert_webp: convertWebp }),
      });
      var d = await r.json();
      if (d.success) {
        if (d.already_done) {
          logLine('skip', '#' + id + ' already on CDN');
        } else if (d.duplicate) {
          migDupe++; migDone++;
          logLine('skip', '#' + id + ' duplicate \u2014 reused existing CDN URL');
        } else {
          migOk++; migDone++;
          var short = (d.data.jsdelivr_url || '').replace('https://cdn.jsdelivr.net/', '\u2026/');
          logLine('ok', '#' + id + ' \u2192 ' + short);
        }
      } else {
        migFail++;
        logLine('err', '#' + id + ' \u2014 ' + (d.message || 'Error'));
      }
    } catch {
      migFail++;
      logLine('err', '#' + id + ' \u2014 Network error');
    }

    if (migTotal > 0 && progBar && progLbl) {
      var pct = Math.min(100, Math.round(migDone / migTotal * 100));
      progBar.style.width = pct + '%';
      progLbl.textContent = pct + '% migrated';
    }
    if (logSum) logSum.textContent = migDone + ' done \xb7 ' + migDupe + ' dupes \xb7 ' + migFail + ' errors';

    await sleep(850);
  }

  // ── Free Server Space ──────────────────────────────────────────────
  var freeBtn = document.getElementById('jcdn-free-space');
  if (freeBtn) {
    freeBtn.addEventListener('click', async function () {
      var count = parseInt(this.dataset.count, 10) || 0;
      if (!confirm(
        'Delete local files for ' + count + ' images already on jsDelivr CDN?\n\n' +
        'CDN URLs are permanent \u2014 your site keeps working.\n\nContinue?'
      )) return;

      this.disabled  = true;
      this.innerHTML = '<span class="dashicons dashicons-update jcdn-spin"></span> Deleting\u2026';
      if (logPanel) logPanel.style.display = '';
      var logTitle = document.getElementById('jcdn-log-title');
      if (logTitle) logTitle.textContent = 'Cleanup Log';
      logLine('info', 'Deleting local files for ' + count + ' migrated images\u2026');

      var page = 1, deleted = 0, errors = 0;

      // Use WP REST media endpoint here since we need ALL migrated images,
      // not just pending ones.
      while (true) {
        var ids;
        try {
          var r = await fetch(
            'https:' + '//' + location.host + '/wp-json/wp/v2/media?per_page=20&page=' + page + '&mime_type=image&_fields=id',
            { headers: { 'X-WP-Nonce': JCDN.nonce } }
          );
          if (!r.ok) break;
          var items = await r.json();
          if (!items.length) break;
          ids = items.map(function (i) { return i.id; });
          page++;
        } catch { break; }

        for (var j = 0; j < ids.length; j++) {
          try {
            var dr = await fetch(JCDN.deleteLocalUrl + ids[j], {
              method: 'POST',
              headers: { 'X-WP-Nonce': JCDN.nonce, 'Content-Type': 'application/json' },
            });
            var dd = await dr.json();
            if (dd.success)                   { deleted++; logLine('ok',   '#' + ids[j] + ' \u2014 local files removed'); }
            else if (dd.code === 'not_migrated') { logLine('skip', '#' + ids[j] + ' \u2014 not on CDN, skipped'); }
            else                              { errors++;  logLine('err',  '#' + ids[j] + ' \u2014 ' + dd.message); }
          } catch { errors++; logLine('err', '#' + ids[j] + ' \u2014 network error'); }
          await sleep(100);
        }
      }

      freeBtn.innerHTML = '<span class="dashicons dashicons-yes-alt"></span> Done \u2014 ' + deleted + ' freed, ' + errors + ' errors';
      logLine('info', 'Done. ' + deleted + ' images freed from server.');
    });
  }

  // ══════════════════════════════════════════════════════════════════
  // SECTION 4 — GLOBAL CLICK DELEGATION
  // Handles delegated events that apply across multiple tabs.
  // ══════════════════════════════════════════════════════════════════

  document.addEventListener('click', function (e) {
    // Copy URL button
    var copyBtn = e.target.closest('.jcdn-copy-url-btn');
    if (copyBtn) {
      copy(copyBtn.dataset.url, copyBtn);
      return;
    }

    // Apply to Post button (opens modal)
    var applyBtn = e.target.closest('.jcdn-apply-btn');
    if (applyBtn) {
      openModal(applyBtn.dataset.url);
      return;
    }
  });

  // ══════════════════════════════════════════════════════════════════
  // SECTION 5 — SHARED HELPERS
  // ══════════════════════════════════════════════════════════════════

  function prependEl(parent, el) {
    if (parent.firstChild) parent.insertBefore(el, parent.firstChild);
    else parent.appendChild(el);
  }

  function setSt(id, cls, text) {
    var el = document.getElementById('s-' + id);
    if (!el) return;
    el.className   = 'jcdn-qi-status st-' + cls;
    el.textContent = text;
  }

  function setProg(id, pct) {
    var el = document.getElementById('p-' + id);
    if (el) el.style.width = pct + '%';
  }

  function logLine(type, msg) {
    if (!logBody) return;
    var el       = document.createElement('div');
    el.className = 'jcdn-log-line ' + type;
    el.textContent = '[' + ts() + '] ' + msg;
    logBody.appendChild(el);
    logBody.scrollTop = logBody.scrollHeight;
  }

  function ts()       { return new Date().toTimeString().slice(0, 8); }
  function sleep(ms)  { return new Promise(function (r) { setTimeout(r, ms); }); }

  function fmtBytes(b) {
    if (b < 1024)    return b + ' B';
    if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
    return (b / 1048576).toFixed(1) + ' MB';
  }

  function esc(s) {
    return String(s)
      .replace(/&/g, '&amp;')
      .replace(/"/g, '&quot;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  function copy(text, btn) {
    navigator.clipboard.writeText(text).finally(function () {
      if (!btn) return;
      var lbl  = btn.querySelector('.btn-label');
      if (lbl) {
        var origText = lbl.textContent;
        lbl.textContent = ' Copied!';
        btn.classList.add('copied');
        setTimeout(function () { lbl.textContent = origText; btn.classList.remove('copied'); }, 2000);
      } else {
        var orig = btn.innerHTML;
        btn.innerHTML = '<span class="dashicons dashicons-yes"></span> Copied!';
        btn.classList.add('copied');
        setTimeout(function () { btn.innerHTML = orig; btn.classList.remove('copied'); }, 2000);
      }
    });
  }

})();
