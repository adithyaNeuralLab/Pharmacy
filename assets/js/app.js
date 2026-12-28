/**
 * Pharmacia DBMS - Client-Side Enhancements
 * - Theme toggle (Light / Dark) + OS prefers-color-scheme live sync
 * - Responsive sidebar drawer
 * - Accessible sidebar navigation groups (if present)
 * - Sortable tables via Invoker Commands (`command="--sort"`) + fallback
 * - Live table search filtering + status chip filters + `/` shortcut
 * - CSV export for visible table rows
 * - Native <dialog> delete confirmation modal + closedby fallback
 * - Password visibility toggle (`aria-pressed`) + one-click demo fill
 * - Print button handler (no inline onclick)
 */

document.addEventListener('DOMContentLoaded', () => {
  initThemeToggle();
  initSidebarDrawer();
  initNavGroups();
  initAlertDismiss();
  initPasswordToggles();
  initDemoFill();
  initPrintButtons();
  initSortableTables();
  initTableFilters();
  initSearchShortcut();
  initCsvExports();
  initDeleteDialogs();
  initFormValidation();
  initBarcodeTools();
  initSessionTimeoutMonitor();
  initNotificationCenter();
  initCommandPalette();
  initSubstitutesModal();
});

function initThemeToggle() {
  const applyTheme = (mode) => {
    document.documentElement.setAttribute('data-theme', mode);
  };

  if (window.matchMedia) {
    const mq = window.matchMedia('(prefers-color-scheme: dark)');
    mq.addEventListener('change', (e) => {
      try {
        if (!localStorage.getItem('pharmacia-theme')) {
          applyTheme(e.matches ? 'dark' : 'light');
        }
      } catch (err) {}
    });
  }

  const btn = document.getElementById('theme-toggle');
  if (!btn) return;
  btn.addEventListener('click', () => {
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    const next = isDark ? 'light' : 'dark';
    applyTheme(next);
    try {
      localStorage.setItem('pharmacia-theme', next);
    } catch (e) {}
  });
}

function initSidebarDrawer() {
  const sidebar = document.getElementById('app-sidebar');
  const backdrop = document.querySelector('[data-sidebar-backdrop]');
  const toggleBtn = document.querySelector('[data-sidebar-toggle]');
  const closeBtn = document.querySelector('[data-sidebar-close]');
  if (!sidebar || !backdrop || !toggleBtn) return;

  const setOpen = (open) => {
    sidebar.classList.toggle('is-open', open);
    backdrop.hidden = !open;
    toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && closeBtn) {
      closeBtn.focus();
    } else if (!open && document.activeElement && sidebar.contains(document.activeElement)) {
      toggleBtn.focus();
    }
  };

  toggleBtn.addEventListener('click', () => setOpen(!sidebar.classList.contains('is-open')));
  if (closeBtn) closeBtn.addEventListener('click', () => setOpen(false));
  backdrop.addEventListener('click', () => setOpen(false));
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && sidebar.classList.contains('is-open')) {
      setOpen(false);
    }
  });
}

function initNavGroups() {
  const buttons = document.querySelectorAll('.nav-group-btn[aria-controls]');
  buttons.forEach((btn) => {
    btn.addEventListener('click', () => {
      const targetId = btn.getAttribute('aria-controls');
      const panel = targetId ? document.getElementById(targetId) : null;
      if (!panel) return;
      const expanded = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
      btn.classList.toggle('is-open', !expanded);
      panel.hidden = expanded;
    });
  });
}

function initAlertDismiss() {
  document.querySelectorAll('[data-dismiss-alert]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const alertEl = btn.closest('.alert');
      if (alertEl) alertEl.remove();
    });
  });
}

function initPasswordToggles() {
  document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const targetId = btn.getAttribute('data-toggle-password');
      const input = targetId ? document.getElementById(targetId) : null;
      if (!input) return;
      const showing = input.type === 'text';
      input.type = showing ? 'password' : 'text';
      btn.setAttribute('aria-pressed', showing ? 'false' : 'true');
      btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
    });
  });
}

function initDemoFill() {
  document.querySelectorAll('[data-fill-demo]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const user = btn.getAttribute('data-demo-user') || '';
      const pass = btn.getAttribute('data-demo-pass') || '';
      const unameInput = document.getElementById('uname');
      const pwdInput = document.getElementById('pwd');
      if (unameInput) unameInput.value = user;
      if (pwdInput) {
        pwdInput.value = pass;
        pwdInput.focus();
      }
    });
  });
}

function initPrintButtons() {
  document.querySelectorAll('[data-print-page]').forEach((btn) => {
    btn.addEventListener('click', () => window.print());
  });
}

function initSortableTables() {
  const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
  const liveStatus = document.getElementById('table-live-status');

  document.querySelectorAll('table[data-sortable]').forEach((table) => {
    const tbody = table.tBodies[0];
    if (!tbody) return;

    const sortBy = (button) => {
      const th = button.closest('th');
      if (!th) return;
      const direction = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
      for (const header of table.tHead.rows[0].cells) {
        header.removeAttribute('aria-sort');
      }
      th.setAttribute('aria-sort', direction);

      const index = th.cellIndex;
      const type = th.dataset.type || 'text';
      const factor = direction === 'ascending' ? 1 : -1;

      const rows = [...tbody.rows].map((row) => {
        const cell = row.cells[index];
        const raw = cell ? (cell.dataset.value ?? cell.textContent.trim()) : '';
        return { row, raw };
      });

      rows.sort((a, b) => {
        if (type === 'number') {
          const numA = parseFloat(a.raw.replace(/[^0-9.-]/g, '')) || 0;
          const numB = parseFloat(b.raw.replace(/[^0-9.-]/g, '')) || 0;
          return factor * (numA - numB);
        }
        return factor * collator.compare(a.raw, b.raw);
      });

      for (const item of rows) {
        if (typeof tbody.moveBefore === 'function') {
          tbody.moveBefore(item.row, null);
        } else {
          tbody.appendChild(item.row);
        }
      }

      if (liveStatus) {
        liveStatus.textContent = `Sorted by ${button.textContent.trim()}, ${direction}, ${rows.length} rows`;
      }
    };

    table.addEventListener('command', (event) => {
      if (event.command === '--sort' && event.source) {
        sortBy(event.source);
      }
    });

    if (!('commandForElement' in HTMLButtonElement.prototype)) {
      table.tHead.querySelectorAll('button[command="--sort"]').forEach((button) => {
        button.addEventListener('click', () => sortBy(button));
      });
    }
  });
}

function initTableFilters() {
  document.querySelectorAll('[data-table-filter]').forEach((input) => {
    const tableId = input.getAttribute('data-table-filter');
    const table = tableId ? document.getElementById(tableId) : null;
    if (!table || !table.tBodies[0]) return;

    const countEl = document.querySelector(`[data-row-count="${tableId}"]`);
    const chipGroup = document.querySelector(`[data-filter-group="${tableId}"]`);
    let activeStatus = 'all';

    const applyFilter = () => {
      const term = input.value.trim().toLowerCase();
      let visible = 0;
      const rows = table.tBodies[0].rows;
      for (const row of rows) {
        if (row.dataset.emptyRow !== undefined) continue;
        const text = row.textContent.toLowerCase();
        const rowStatus = (row.dataset.status || '').toLowerCase();
        const textMatch = term === '' || text.includes(term);
        const statusMatch = activeStatus === 'all' || rowStatus === activeStatus;
        const match = textMatch && statusMatch;
        row.hidden = !match;
        if (match) visible++;
      }
      if (countEl) {
        countEl.textContent = `${visible} record${visible === 1 ? '' : 's'}`;
      }
    };

    input.addEventListener('input', applyFilter);

    if (chipGroup) {
      chipGroup.querySelectorAll('[data-filter-value]').forEach((chip) => {
        chip.addEventListener('click', () => {
          activeStatus = (chip.getAttribute('data-filter-value') || 'all').toLowerCase();
          chipGroup.querySelectorAll('[data-filter-value]').forEach((c) => {
            c.setAttribute('aria-pressed', c === chip ? 'true' : 'false');
          });
          applyFilter();
        });
      });
    }
  });
}

function initSearchShortcut() {
  const searchInput = document.querySelector('[data-table-filter]');
  if (!searchInput) return;

  document.addEventListener('keydown', (e) => {
    if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
    const tag = document.activeElement ? document.activeElement.tagName : '';
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || document.activeElement?.isContentEditable) {
      return;
    }
    e.preventDefault();
    searchInput.focus();
    searchInput.select();
  });
}

function initCsvExports() {
  document.querySelectorAll('[data-export-csv]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const tableId = btn.getAttribute('data-export-csv');
      const filename = btn.getAttribute('data-export-name') || `${tableId || 'export'}.csv`;
      const table = tableId ? document.getElementById(tableId) : null;
      if (!table) return;

      const skipLastCol = btn.hasAttribute('data-export-skip-last');
      const escapeCsv = (val) => {
        let s = String(val);
        if (/^[=+\-@\t\r]/.test(s) && !/^-\d+(\.\d+)?$/.test(s)) {
          s = "'" + s;
        }
        return `"${s.replace(/"/g, '""')}"`;
      };

      const lines = [];
      const headCells = [...(table.tHead?.rows[0]?.cells || [])];
      const maxCols = skipLastCol ? Math.max(0, headCells.length - 1) : headCells.length;
      if (maxCols > 0) {
        lines.push(headCells.slice(0, maxCols).map((th) => escapeCsv(th.textContent.trim())).join(','));
      }

      const bodyRows = [...(table.tBodies[0]?.rows || [])];
      for (const row of bodyRows) {
        if (row.hidden || row.dataset.emptyRow !== undefined) continue;
        const cells = [...row.cells].slice(0, maxCols);
        lines.push(cells.map((td) => escapeCsv(td.textContent.replace(/\s+/g, ' ').trim())).join(','));
      }

      const blob = new Blob([lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
    });
  });
}

function initDeleteDialogs() {
  const dialog = document.getElementById('confirm-delete-dialog');
  if (!dialog) return;

  const form = document.getElementById('confirm-delete-form');
  const fieldsBox = document.getElementById('confirm-delete-fields');
  const messageEl = document.getElementById('confirm-delete-message');

  if (!('closedBy' in HTMLDialogElement.prototype)) {
    const outside = (e) => {
      const r = dialog.getBoundingClientRect();
      return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
    };
    let pressedOutside = false;
    dialog.addEventListener('pointerdown', (e) => {
      pressedOutside = outside(e);
    });
    dialog.addEventListener('pointerup', (e) => {
      if (pressedOutside && outside(e)) dialog.close();
    });
  }

  dialog.querySelectorAll('[data-dialog-close]').forEach((btn) => {
    btn.addEventListener('click', () => dialog.close());
  });

  document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-delete-action]');
    if (!trigger) return;
    event.preventDefault();

    const action = trigger.getAttribute('data-delete-action') || '';
    const itemName = trigger.getAttribute('data-delete-label') || 'this record';
    const paramsRaw = trigger.getAttribute('data-delete-params') || '{}';

    form.setAttribute('action', action);
    fieldsBox.innerHTML = '';

    try {
      const params = JSON.parse(paramsRaw);
      Object.entries(params).forEach(([key, val]) => {
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = key;
        hidden.value = String(val);
        fieldsBox.appendChild(hidden);
      });
    } catch (e) {}

    messageEl.textContent = `Are you sure you want to delete ${itemName}? This action cannot be undone.`;
    dialog.showModal();
  });
}

function initFormValidation() {
  document.querySelectorAll('form[data-validate]').forEach((form) => {
    form.addEventListener('submit', () => {
      const invalid = form.querySelector(':invalid');
      if (invalid) {
        invalid.focus();
      }
    });
  });
}

function initBarcodeTools() {
  // Generate valid EAN-13 barcode helper
  document.querySelectorAll('[data-generate-barcode]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const targetId = btn.getAttribute('data-generate-barcode');
      const input = targetId ? document.getElementById(targetId) : null;
      if (!input) return;
      const base12 = '890' + String(Math.floor(100000000 + Math.random() * 900000000));
      let sum = 0;
      for (let i = 0; i < 12; i++) {
        sum += parseInt(base12[i], 10) * (i % 2 === 0 ? 1 : 3);
      }
      const check = (10 - (sum % 10)) % 10;
      input.value = base12 + String(check);
      input.dispatchEvent(new Event('input', { bubbles: true }));
    });
  });

  // Keyboard-wedge USB barcode scanner input handling
  document.querySelectorAll('[data-barcode-input]').forEach((input) => {
    input.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter') return;
      const code = input.value.trim();
      if (!code) return;
      e.preventDefault();
      input.dispatchEvent(new CustomEvent('barcode:detected', { bubbles: true, detail: { code } }));
    });
  });

  // Camera BarcodeDetector modal
  const dialog = document.getElementById('barcode-scanner-dialog');
  if (!dialog) return;

  const video = document.getElementById('barcode-scanner-video');
  const statusEl = document.getElementById('barcode-scanner-status');
  let activeStream = null;
  let scanFrameId = null;
  let activeTargetInput = null;

  const stopScanner = () => {
    if (scanFrameId) {
      cancelAnimationFrame(scanFrameId);
      scanFrameId = null;
    }
    if (activeStream) {
      activeStream.getTracks().forEach((t) => t.stop());
      activeStream = null;
    }
    if (video) video.srcObject = null;
  };

  dialog.addEventListener('close', stopScanner);
  dialog.querySelectorAll('[data-scanner-close]').forEach((btn) => {
    btn.addEventListener('click', () => dialog.close());
  });

  document.querySelectorAll('[data-barcode-scan-btn]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const targetId = btn.getAttribute('data-barcode-scan-btn');
      activeTargetInput = targetId ? document.getElementById(targetId) : null;
      dialog.showModal();

      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        if (statusEl) statusEl.textContent = 'Camera access requires HTTPS or localhost. Use a USB scanner or type the barcode manually.';
        return;
      }

      if (!('BarcodeDetector' in window)) {
        if (statusEl) statusEl.textContent = 'Live camera BarcodeDetector is not supported in this browser. Use a USB barcode scanner or type the code manually.';
        return;
      }

      try {
        if (statusEl) statusEl.textContent = 'Starting camera... Point at a barcode.';
        activeStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        if (video) {
          video.srcObject = activeStream;
          await video.play();
        }
        const detector = new window.BarcodeDetector({
          formats: ['ean_13', 'ean_8', 'code_128', 'code_39', 'upc_a', 'upc_e', 'qr_code']
        });

        const tick = async () => {
          if (!dialog.open || !video || video.readyState < 2) {
            if (dialog.open) scanFrameId = requestAnimationFrame(tick);
            return;
          }
          try {
            const barcodes = await detector.detect(video);
            if (barcodes.length > 0 && barcodes[0].rawValue) {
              const code = barcodes[0].rawValue.trim();
              if (activeTargetInput) {
                activeTargetInput.value = code;
                activeTargetInput.dispatchEvent(new Event('input', { bubbles: true }));
                activeTargetInput.dispatchEvent(new CustomEvent('barcode:detected', { bubbles: true, detail: { code } }));
              }
              dialog.close();
              return;
            }
          } catch (err) {}
          scanFrameId = requestAnimationFrame(tick);
        };
        scanFrameId = requestAnimationFrame(tick);
      } catch (err) {
        if (statusEl) statusEl.textContent = 'Camera permission denied or unavailable. Please enter the barcode manually.';
      }
    });
  });
}

function initSessionTimeoutMonitor() {
  const timeoutSec = parseInt(document.body?.dataset?.sessionTimeout || '0', 10);
  const dialog = document.getElementById('session-timeout-dialog');
  const countdownEl = document.getElementById('session-timeout-countdown');
  const stayBtn = document.getElementById('session-stay-btn');
  const logoutForm = document.getElementById('session-logout-form');
  const csrfToken = document.body?.dataset?.csrfToken || '';
  if (!timeoutSec || timeoutSec < 60 || !dialog) return;

  const warningLeadSec = 60;
  let expiresAt = Date.now() + timeoutSec * 1000;
  let lastPingAt = Date.now();
  let warningOpen = false;
  let loggingOut = false;

  const triggerAutoLogout = () => {
    if (loggingOut) return;
    loggingOut = true;
    if (logoutForm) {
      logoutForm.submit();
    } else {
      window.location.href = document.body?.dataset?.logoutUrl || 'mainpage.php';
    }
  };

  const keepAlive = async () => {
    try {
      const fd = new FormData();
      fd.append('csrf_token', csrfToken);
      const res = await fetch('session-keepalive.php', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
      });
      if (res.status === 401) {
        triggerAutoLogout();
        return false;
      }
      const data = await res.json();
      if (data && data.ok) {
        const nextSec = parseInt(data.timeout_seconds || timeoutSec, 10) || timeoutSec;
        expiresAt = Date.now() + nextSec * 1000;
        lastPingAt = Date.now();
        return true;
      }
    } catch (e) {}
    return false;
  };

  // Lightly keep session alive during active user interaction (at most once every 2 minutes)
  const onUserActivity = () => {
    if (warningOpen || loggingOut) return;
    const now = Date.now();
    if (now - lastPingAt > 120000) {
      lastPingAt = now;
      keepAlive();
    }
  };

  ['click', 'keydown', 'scroll'].forEach((evt) => {
    document.addEventListener(evt, onUserActivity, { passive: true });
  });

  if (stayBtn) {
    stayBtn.addEventListener('click', async () => {
      const ok = await keepAlive();
      if (ok && dialog.open) {
        warningOpen = false;
        dialog.close();
      }
    });
  }

  setInterval(() => {
    if (loggingOut) return;
    const remainingSec = Math.ceil((expiresAt - Date.now()) / 1000);
    if (remainingSec <= 0) {
      triggerAutoLogout();
      return;
    }
    if (remainingSec <= warningLeadSec) {
      if (countdownEl) countdownEl.textContent = String(remainingSec);
      if (!warningOpen && !dialog.open) {
        warningOpen = true;
        dialog.showModal();
      }
    }
  }, 1000);
}

function initNotificationCenter() {
  const container = document.getElementById('notif-center');
  const bellBtn = document.getElementById('notif-bell-btn');
  const badge = document.getElementById('notif-unread-badge');
  const dropdown = document.getElementById('notif-dropdown');
  const listEl = document.getElementById('notif-dropdown-list');
  const markAllBtn = document.getElementById('notif-mark-all-btn');
  const csrfToken = document.body?.dataset?.csrfToken || '';
  if (!container || !bellBtn || !dropdown || !listEl) return;

  const POLL_INTERVAL_MS = 60000;
  let pollTimer = null;
  let isFetching = false;

  const isSafeRelativeLink = (url) => {
    if (!url || typeof url !== 'string') return false;
    const trimmed = url.trim();
    if (!trimmed || /^[a-z][a-z0-9+.-]*:/i.test(trimmed) || trimmed.startsWith('//')) {
      return false;
    }
    return true;
  };

  const updateBadge = (count) => {
    const num = Math.max(0, parseInt(count || 0, 10) || 0);
    if (!badge) return;
    if (num <= 0) {
      badge.hidden = true;
      badge.textContent = '0';
    } else {
      badge.hidden = false;
      badge.textContent = num > 99 ? '99+' : String(num);
    }
  };

  const renderNotifications = (items) => {
    listEl.textContent = '';
    if (!Array.isArray(items) || items.length === 0) {
      const empty = document.createElement('div');
      empty.className = 'notif-empty';
      empty.textContent = 'All caught up — no notifications right now.';
      listEl.appendChild(empty);
      return;
    }

    items.forEach((n) => {
      const row = document.createElement('div');
      row.className = 'notif-item' + (n.is_read ? ' is-read' : ' is-unread');
      row.setAttribute('role', 'listitem');

      const top = document.createElement('div');
      top.className = 'notif-item-top';

      const pill = document.createElement('span');
      pill.className = 'badge ' + (n.badge_class || 'badge-neutral');
      pill.textContent = n.type_label || n.type || 'Alert';
      top.appendChild(pill);

      const ts = document.createElement('span');
      ts.className = 'notif-time';
      ts.textContent = (n.created_at || '').slice(0, 16);
      top.appendChild(ts);
      row.appendChild(top);

      const title = document.createElement('div');
      title.className = 'notif-item-title';
      title.textContent = n.title || '';
      row.appendChild(title);

      const msg = document.createElement('div');
      msg.className = 'notif-item-msg';
      msg.textContent = n.message || '';
      row.appendChild(msg);

      const actions = document.createElement('div');
      actions.className = 'notif-item-actions';

      if (isSafeRelativeLink(n.link)) {
        const a = document.createElement('a');
        a.className = 'notif-open-link';
        a.href = n.link;
        a.textContent = 'Open';
        a.addEventListener('click', () => {
          if (!n.is_read) {
            markSingleRead(n.id, true);
          }
        });
        actions.appendChild(a);
      }

      if (!n.is_read) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'notif-read-btn';
        btn.textContent = 'Mark read';
        btn.addEventListener('click', (e) => {
          e.stopPropagation();
          markSingleRead(n.id, false);
        });
        actions.appendChild(btn);
      }

      if (actions.childNodes.length > 0) {
        row.appendChild(actions);
      }
      listEl.appendChild(row);
    });
  };

  const fetchNotifications = async () => {
    if (isFetching || document.hidden) return;
    isFetching = true;
    try {
      const res = await fetch('notifications-api.php?limit=15', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
      });
      if (!res.ok) return;
      const data = await res.json();
      if (data && data.ok) {
        updateBadge(data.unread_count);
        renderNotifications(data.notifications);
      }
    } catch (e) {
      // Ignore transient network errors during background polling
    } finally {
      isFetching = false;
    }
  };

  const markSingleRead = async (id, keepalive) => {
    try {
      const fd = new FormData();
      fd.append('csrf_token', csrfToken);
      fd.append('action', 'mark_read');
      fd.append('id', String(id));
      const res = await fetch('notifications-api.php', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
        keepalive: Boolean(keepalive),
      });
      if (!keepalive && res.ok) {
        const data = await res.json();
        if (data && data.ok) {
          updateBadge(data.unread_count);
          fetchNotifications();
        }
      }
    } catch (e) {}
  };

  const markAllRead = async () => {
    try {
      const fd = new FormData();
      fd.append('csrf_token', csrfToken);
      fd.append('action', 'mark_all_read');
      const res = await fetch('notifications-api.php', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
      });
      if (res.ok) {
        const data = await res.json();
        if (data && data.ok) {
          updateBadge(data.unread_count);
          fetchNotifications();
        }
      }
    } catch (e) {}
  };

  const startPolling = () => {
    stopPolling();
    if (!document.hidden) {
      pollTimer = setInterval(fetchNotifications, POLL_INTERVAL_MS);
    }
  };

  const stopPolling = () => {
    if (pollTimer !== null) {
      clearInterval(pollTimer);
      pollTimer = null;
    }
  };

  const closeDropdown = () => {
    dropdown.hidden = true;
    bellBtn.setAttribute('aria-expanded', 'false');
  };

  bellBtn.addEventListener('click', (e) => {
    e.stopPropagation();
    const willOpen = dropdown.hidden;
    dropdown.hidden = !willOpen;
    bellBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    if (willOpen) {
      fetchNotifications();
    }
  });

  if (markAllBtn) {
    markAllBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      markAllRead();
    });
  }

  document.addEventListener('click', (e) => {
    if (!dropdown.hidden && !container.contains(e.target)) {
      closeDropdown();
    }
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !dropdown.hidden) {
      closeDropdown();
      bellBtn.focus();
    }
  });

  document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
      stopPolling();
    } else {
      fetchNotifications();
      startPolling();
    }
  });

  fetchNotifications();
  startPolling();
}

function initCommandPalette() {
  const dialog = document.getElementById('cmd-palette-dialog');
  const input = document.getElementById('cmd-palette-input');
  const resultsEl = document.getElementById('cmd-palette-results');
  const trigger = document.getElementById('cmd-palette-trigger');
  const closeBtn = document.getElementById('cmd-palette-close');
  if (!dialog || !input || !resultsEl) return;

  let debounceTimer = null;
  let activeIndex = -1;
  let flatLinks = [];

  const isSafeHref = (href) => {
    if (!href || typeof href !== 'string') return false;
    const t = href.trim();
    return t !== '' && !/^[a-z][a-z0-9+.-]*:/i.test(t) && !t.startsWith('//');
  };

  const openPalette = () => {
    if (!dialog.open) {
      dialog.showModal();
    }
    input.focus();
    input.select();
  };

  const closePalette = () => {
    if (dialog.open) {
      dialog.close();
    }
  };

  const setActive = (idx) => {
    flatLinks.forEach((el, i) => {
      const selected = i === idx;
      el.classList.toggle('is-selected', selected);
      el.setAttribute('aria-selected', selected ? 'true' : 'false');
      if (selected) {
        el.scrollIntoView({ block: 'nearest' });
      }
    });
    activeIndex = idx;
  };

  const renderMessage = (msg) => {
    resultsEl.textContent = '';
    flatLinks = [];
    activeIndex = -1;
    const div = document.createElement('div');
    div.className = 'cmd-palette-empty';
    div.textContent = msg;
    resultsEl.appendChild(div);
  };

  const renderGroups = (groups) => {
    resultsEl.textContent = '';
    flatLinks = [];
    activeIndex = -1;
    if (!Array.isArray(groups) || groups.length === 0) {
      renderMessage('No matching medicines, customers, invoices, or suppliers found.');
      return;
    }

    groups.forEach((grp) => {
      if (!Array.isArray(grp.items) || grp.items.length === 0) return;
      const head = document.createElement('div');
      head.className = 'cmd-group-heading';
      head.textContent = grp.label || '';
      resultsEl.appendChild(head);

      grp.items.forEach((item) => {
        if (!isSafeHref(item.href)) return;
        const a = document.createElement('a');
        a.className = 'cmd-result-item';
        a.href = item.href;
        a.setAttribute('role', 'option');
        a.setAttribute('aria-selected', 'false');

        const main = document.createElement('div');
        main.className = 'cmd-result-main';
        const title = document.createElement('strong');
        title.textContent = item.title || '';
        const sub = document.createElement('span');
        sub.className = 'cmd-result-sub';
        sub.textContent = item.subtitle || '';
        main.appendChild(title);
        main.appendChild(sub);
        a.appendChild(main);

        if (item.badge) {
          const b = document.createElement('span');
          b.className = 'badge badge-neutral';
          b.textContent = item.badge;
          a.appendChild(b);
        }

        const idx = flatLinks.length;
        a.addEventListener('mouseenter', () => setActive(idx));
        resultsEl.appendChild(a);
        flatLinks.push(a);
      });
    });

    if (flatLinks.length > 0) {
      setActive(0);
    } else {
      renderMessage('No matching results found.');
    }
  };

  const runSearch = async (term) => {
    const q = term.trim();
    if (!q) {
      renderMessage('Type to search medicines, customers, invoices, or suppliers...');
      return;
    }
    renderMessage('Searching...');
    try {
      const res = await fetch('search-api.php?q=' + encodeURIComponent(q), {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
      });
      if (!res.ok) {
        renderMessage('Unable to search right now.');
        return;
      }
      const data = await res.json();
      if (data && data.ok) {
        renderGroups(data.groups);
      } else {
        renderMessage('No results returned.');
      }
    } catch (e) {
      renderMessage('Search request failed.');
    }
  };

  if (trigger) {
    trigger.addEventListener('click', openPalette);
  }
  if (closeBtn) {
    closeBtn.addEventListener('click', closePalette);
  }

  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      if (dialog.open) {
        closePalette();
      } else {
        openPalette();
      }
    }
  });

  input.addEventListener('input', () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => runSearch(input.value), 180);
  });

  input.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      if (flatLinks.length > 0) {
        setActive((activeIndex + 1) % flatLinks.length);
      }
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      if (flatLinks.length > 0) {
        setActive((activeIndex - 1 + flatLinks.length) % flatLinks.length);
      }
    } else if (e.key === 'Enter') {
      if (activeIndex >= 0 && flatLinks[activeIndex]) {
        e.preventDefault();
        window.location.href = flatLinks[activeIndex].getAttribute('href');
      }
    }
  });

  dialog.addEventListener('click', (e) => {
    if (e.target === dialog) closePalette();
  });
}

function initSubstitutesModal() {
  const dialog = document.getElementById('substitutes-dialog');
  const titleEl = document.getElementById('substitutes-dialog-title');
  const subEl = document.getElementById('substitutes-dialog-sub');
  const bodyEl = document.getElementById('substitutes-dialog-body');
  if (!dialog || !bodyEl) return;

  const closeBtn = dialog.querySelector('[data-subs-close]');
  if (closeBtn) {
    closeBtn.addEventListener('click', () => dialog.close());
  }
  dialog.addEventListener('click', (e) => {
    if (e.target === dialog) dialog.close();
  });

  document.querySelectorAll('[data-substitutes-btn]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const medId = btn.dataset.medId || '';
      const posBase = btn.dataset.posBase || 'pos1.php';
      if (!medId) return;

      if (titleEl) titleEl.textContent = 'Loading Substitutes...';
      if (subEl) subEl.textContent = 'Checking normalized salt & strength equivalents...';
      bodyEl.textContent = 'Loading...';
      if (!dialog.open) dialog.showModal();

      try {
        const res = await fetch('substitutes-api.php?med_id=' + encodeURIComponent(medId), {
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json' },
        });
        const data = await res.json();
        if (!res.ok || !data || !data.ok) {
          bodyEl.textContent = (data && data.error) ? data.error : 'Could not load substitutes.';
          return;
        }

        const sym = data.currency || '₹';
        const saltText = (data.salts || []).map((s) => `${s.salt_name} ${s.strength || ''}`.trim()).join(' + ');
        if (titleEl) titleEl.textContent = `Substitutes for ${data.medicine.med_name}`;
        if (subEl) {
          subEl.textContent = (saltText ? `Composition: ${saltText} • ` : '')
            + `Current Price: ${sym}${Number(data.medicine.med_price).toFixed(2)}`;
        }

        bodyEl.textContent = '';
        const subs = data.substitutes || [];
        if (subs.length === 0) {
          const empty = document.createElement('p');
          empty.className = 'empty-state';
          empty.textContent = 'No in-stock substitutes found with identical salt and strength.';
          bodyEl.appendChild(empty);
          return;
        }

        const list = document.createElement('div');
        list.className = 'alerts-widget-list';
        subs.forEach((s) => {
          const row = document.createElement('div');
          row.className = 'alerts-widget-item';

          const info = document.createElement('div');
          info.style.flex = '1';
          const nameLink = document.createElement('a');
          nameLink.href = 'med-view.php?id=' + encodeURIComponent(String(s.med_id));
          const strong = document.createElement('strong');
          strong.textContent = s.med_name;
          nameLink.appendChild(strong);
          info.appendChild(nameLink);

          const meta = document.createElement('div');
          meta.className = 'field-hint';
          const parts = [
            `${sym}${Number(s.med_price).toFixed(2)}`,
            `${s.med_qty} in stock`,
          ];
          if (s.savings_amount > 0) {
            parts.push(`Customer saves ${sym}${Number(s.savings_amount).toFixed(2)} (${s.savings_pct}%)`);
          }
          if (data.is_admin && s.margin_pct !== null && s.margin_pct !== undefined) {
            parts.push(`Margin ${s.margin_pct}%`);
          }
          if (s.storage_category === 'Cold Chain') {
            parts.push('Cold Chain');
          }
          meta.textContent = parts.join(' • ');
          info.appendChild(meta);
          row.appendChild(info);

          const addLink = document.createElement('a');
          addLink.className = 'btn btn-sm btn-primary';
          addLink.href = `${posBase}?premed=${encodeURIComponent(String(s.med_id))}`;
          addLink.textContent = 'Add in POS';
          row.appendChild(addLink);

          list.appendChild(row);
        });
        bodyEl.appendChild(list);
      } catch (err) {
        bodyEl.textContent = 'Could not load substitutes.';
      }
    });
  });
}
