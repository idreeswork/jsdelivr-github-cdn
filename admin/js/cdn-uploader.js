/* jshint esversion: 11 */
/* global JCDNData */
'use strict';

(function () {

  // ── State ──────────────────────────────────────────────────────────
  const queue   = [];   // { id, file, previewUrl, status }
  const results = [];   // { name, url, previewUrl }
  let   isUploading = false;

  // ── DOM ────────────────────────────────────────────────────────────
  const dropzone     = document.getElementById('jcdn-dropzone');
  const fileInput    = document.getElementById('jcdn-file-input');
  const queuePanel   = document.getElementById('jcdn-queue');
  const queueItems   = document.getElementById('jcdn-queue-items');
  const resultsPanel = document.getElementById('jcdn-results');
  const resultsList  = document.getElementById('jcdn-results-list');
  const uploadAllBtn = document.getElementById('jcdn-upload-all');
  const clearQueueBtn= document.getElementById('jcdn-clear-queue');
  const copyAllBtn   = document.getElementById('jcdn-copy-all');
  const clearResBtn  = document.getElementById('jcdn-clear-results');

  if (!dropzone) return; // Not on our page

  // ── Drop zone events ───────────────────────────────────────────────
  dropzone.addEventListener('dragover', (e) => {
    e.preventDefault();
    dropzone.classList.add('jcdn-drag-over');
  });

  dropzone.addEventListener('dragleave', () => {
    dropzone.classList.remove('jcdn-drag-over');
  });

  dropzone.addEventListener('drop', (e) => {
    e.preventDefault();
    dropzone.classList.remove('jcdn-drag-over');
    if (e.dataTransfer && e.dataTransfer.files) {
      addFiles(Array.from(e.dataTransfer.files));
    }
  });

  dropzone.addEventListener('click', () => fileInput.click());

  fileInput.addEventListener('change', () => {
    addFiles(Array.from(fileInput.files));
    fileInput.value = '';
  });

  // ── Queue management ───────────────────────────────────────────────
  function addFiles(files) {
    const allowed = ['image/jpeg','image/png','image/gif','image/webp','image/svg+xml'];
    files.forEach((file) => {
      if (!allowed.includes(file.type)) {
        alert(`"${file.name}" is not a supported image type.`);
        return;
      }
      if (file.size > 100 * 1024 * 1024) {
        alert(`"${file.name}" exceeds the 100 MB limit.`);
        return;
      }
      const id = 'q-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
      const previewUrl = URL.createObjectURL(file);
      queue.push({ id, file, previewUrl, status: 'pending' });
      renderQueueItem(id, file, previewUrl);
    });

    if (queue.length > 0) {
      queuePanel.style.display = '';
    }
  }

  function renderQueueItem(id, file, previewUrl) {
    const row = document.createElement('div');
    row.className = 'jcdn-queue-item';
    row.id = 'qi-' + id;
    row.innerHTML = `
      <img class="jcdn-queue-thumb" src="${escHtml(previewUrl)}" alt="">
      <div style="flex:1;min-width:0;">
        <div class="jcdn-queue-name">${escHtml(file.name)}</div>
        <div class="jcdn-queue-size">${formatBytes(file.size)}</div>
        <div class="jcdn-item-progress"><div class="jcdn-item-progress-fill" id="prog-${id}"></div></div>
      </div>
      <span class="jcdn-queue-status jcdn-status-pending" id="st-${id}">Queued</span>
      <button class="jcdn-queue-remove" title="Remove" data-id="${id}">✕</button>
    `;
    queueItems.appendChild(row);

    row.querySelector('.jcdn-queue-remove').addEventListener('click', () => removeFromQueue(id));
  }

  function removeFromQueue(id) {
    const idx = queue.findIndex((q) => q.id === id);
    if (idx !== -1) {
      URL.revokeObjectURL(queue[idx].previewUrl);
      queue.splice(idx, 1);
    }
    document.getElementById('qi-' + id)?.remove();
    if (queue.length === 0) queuePanel.style.display = 'none';
  }

  clearQueueBtn.addEventListener('click', () => {
    queue.forEach((q) => URL.revokeObjectURL(q.previewUrl));
    queue.length = 0;
    queueItems.innerHTML = '';
    queuePanel.style.display = 'none';
  });

  // ── Upload ─────────────────────────────────────────────────────────
  uploadAllBtn.addEventListener('click', () => {
    if (!isUploading) uploadQueue();
  });

  async function uploadQueue() {
    isUploading = true;
    uploadAllBtn.disabled = true;
    uploadAllBtn.textContent = 'Uploading…';

    const pending = queue.filter((q) => q.status === 'pending');

    for (const item of pending) {
      await uploadOne(item);
    }

    isUploading = false;
    uploadAllBtn.disabled = false;
    uploadAllBtn.textContent = 'Upload All';

    // Remove done items from queue
    const done = queue.filter((q) => q.status === 'done').map((q) => q.id);
    done.forEach(removeFromQueue);
  }

  async function uploadOne(item) {
    setStatus(item.id, 'uploading', 'Uploading…');
    setProgress(item.id, 30);

    const formData = new FormData();
    formData.append('file', item.file);

    try {
      const res = await fetch(JCDNData.restUrl, {
        method: 'POST',
        headers: { 'X-WP-Nonce': JCDNData.nonce },
        body: formData,
      });

      setProgress(item.id, 80);
      const data = await res.json();

      if (!res.ok || !data.success) {
        const msg = data.message || data.data?.message || 'Upload failed';
        setStatus(item.id, 'error', '❌ ' + msg);
        setProgress(item.id, 0);
        return;
      }

      setProgress(item.id, 100);
      setStatus(item.id, 'done', '✅ Done');

      item.status = 'done';

      const cdnUrl = data.data.jsdelivr_url;
      results.push({ name: item.file.name, url: cdnUrl, previewUrl: item.previewUrl });
      renderResult(item.file.name, cdnUrl, item.previewUrl);
      resultsPanel.style.display = '';

    } catch (err) {
      setStatus(item.id, 'error', '❌ Network error');
      setProgress(item.id, 0);
    }
  }

  // ── Results ────────────────────────────────────────────────────────
  function renderResult(name, url, previewUrl) {
    const item = document.createElement('div');
    item.className = 'jcdn-result-item';
    item.innerHTML = `
      <img class="jcdn-result-thumb" src="${escHtml(previewUrl)}" alt="">
      <div class="jcdn-result-info">
        <div class="jcdn-result-name">${escHtml(name)}</div>
        <div class="jcdn-result-url-row">
          <a class="jcdn-result-url" href="${escHtml(url)}" target="_blank" rel="noopener">${escHtml(url)}</a>
          <button class="jcdn-copy-btn" data-url="${escHtml(url)}">Copy</button>
        </div>
      </div>
    `;
    item.querySelector('.jcdn-copy-btn').addEventListener('click', function () {
      copyToClipboard(this.dataset.url, this);
    });
    resultsList.appendChild(item);
  }

  copyAllBtn.addEventListener('click', () => {
    const all = results.map((r) => r.url).join('\n');
    copyToClipboard(all, copyAllBtn);
  });

  clearResBtn.addEventListener('click', () => {
    results.length = 0;
    resultsList.innerHTML = '';
    resultsPanel.style.display = 'none';
  });

  // ── Helpers ────────────────────────────────────────────────────────
  function setStatus(id, cls, text) {
    const el = document.getElementById('st-' + id);
    if (!el) return;
    el.className = `jcdn-queue-status jcdn-status-${cls}`;
    el.textContent = text;
  }

  function setProgress(id, pct) {
    const el = document.getElementById('prog-' + id);
    if (el) el.style.width = pct + '%';
  }

  function copyToClipboard(text, btn) {
    navigator.clipboard.writeText(text).then(() => {
      const orig = btn.textContent;
      btn.textContent = '✅ Copied!';
      btn.classList.add('copied');
      setTimeout(() => {
        btn.textContent = orig;
        btn.classList.remove('copied');
      }, 2000);
    }).catch(() => {
      // Fallback
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
      btn.textContent = '✅ Copied!';
      setTimeout(() => { btn.textContent = 'Copy'; }, 2000);
    });
  }

  function formatBytes(bytes) {
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
  }

  function escHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/"/g, '&quot;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

})();
