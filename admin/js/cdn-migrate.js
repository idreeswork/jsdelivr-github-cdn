/* jshint esversion: 11 */
/* global JCDNMigrate */
'use strict';

(function () {

  const startBtn  = document.getElementById('jcdn-migrate-start');
  const stopBtn   = document.getElementById('jcdn-migrate-stop');
  const logPanel  = document.getElementById('jcdn-migrate-log');
  const logEntries= document.getElementById('jcdn-log-entries');
  const logCount  = document.getElementById('jcdn-log-count');

  if (!startBtn && !logPanel) return;

  let running   = false;
  let page      = 1;
  let processed = 0;
  let succeeded = 0;
  let failed    = 0;

  if (startBtn) {
    startBtn.addEventListener('click', () => {
      running = true;
      startBtn.style.display = 'none';
      if (stopBtn) stopBtn.style.display = '';
      logPanel.style.display = '';
      log('info', '🚀 Migration started...');
      runMigration();
    });
  }

  if (stopBtn) {
    stopBtn.addEventListener('click', () => {
      running = false;
      stopBtn.style.display = 'none';
      if (startBtn) {
        startBtn.style.display = '';
        startBtn.textContent = '▶ Resume Migration';
      }
      log('info', '⏸ Paused by user.');
    });
  }

  async function runMigration() {
    // Fetch all pending attachments in pages of 20
    while (running) {
      const ids = await fetchPendingPage(page);

      if (!ids || ids.length === 0) {
        log('info', `✅ All done! Migrated ${succeeded} images. ${failed} errors.`);
        running = false;
        if (stopBtn) stopBtn.style.display = 'none';
        if (startBtn) {
          startBtn.disabled = true;
          startBtn.textContent = '✅ Migration Complete';
        }
        break;
      }

      for (const id of ids) {
        if (!running) break;
        await migrateOne(id);
      }

      page++;
    }
  }

  async function fetchPendingPage(pageNum) {
    try {
      const res = await fetch(
        `/wp-json/wp/v2/media?per_page=20&page=${pageNum}&mime_type=image&_fields=id,title,source_url`,
        {
          headers: { 'X-WP-Nonce': JCDNMigrate.nonce },
        }
      );

      if (res.status === 400 || res.status === 404) {
        return []; // no more pages
      }

      if (!res.ok) return [];

      const data = await res.json();
      return data.map((item) => item.id);
    } catch {
      return [];
    }
  }

  async function migrateOne(id) {
    processed++;
    updateCount();

    try {
      const res = await fetch(`${JCDNMigrate.restUrl}${id}`, {
        method: 'POST',
        headers: {
          'X-WP-Nonce': JCDNMigrate.nonce,
          'Content-Type': 'application/json',
        },
      });

      const data = await res.json();

      if (res.ok && data.success) {
        if (data.already_done) {
          log('skip', `⏭ #${id} — already on CDN`);
        } else {
          succeeded++;
          const shortUrl = data.data.jsdelivr_url.replace('https://cdn.jsdelivr.net/', '…/');
          log('ok', `✅ #${id} → ${shortUrl}`);

          // Update table row if visible
          updateTableRow(id, data.data.jsdelivr_url);
        }
      } else {
        failed++;
        log('error', `❌ #${id} — ${data.message || 'Unknown error'}`);
      }
    } catch {
      failed++;
      log('error', `❌ #${id} — Network error`);
    }

    // Small delay to avoid hammering GitHub API rate limits
    await sleep(800);
  }

  function updateTableRow(id, cdnUrl) {
    const row = document.getElementById(`jcdn-row-${id}`);
    if (!row) return;

    const cells = row.querySelectorAll('td');
    if (cells[3]) cells[3].innerHTML = '<span style="color:#2ea44f;font-weight:600;">✅ CDN</span>';
    if (cells[4]) cells[4].innerHTML = `<a href="${cdnUrl}" target="_blank" rel="noopener" style="font-size:11px;word-break:break-all;">${cdnUrl}</a>`;
  }

  function log(type, message) {
    const entry = document.createElement('div');
    entry.className = `jcdn-log-entry ${type}`;
    entry.textContent = `[${timestamp()}] ${message}`;
    logEntries.appendChild(entry);
    logEntries.scrollTop = logEntries.scrollHeight;
    updateCount();
  }

  function updateCount() {
    if (logCount) {
      logCount.textContent = `${processed} processed · ${succeeded} succeeded · ${failed} failed`;
    }
  }

  function timestamp() {
    const d = new Date();
    return d.toTimeString().slice(0, 8);
  }

  function sleep(ms) {
    return new Promise((r) => setTimeout(r, ms));
  }

})();
