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
      const escapeCsv = (val) => `"${String(val).replace(/"/g, '""')}"`;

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
