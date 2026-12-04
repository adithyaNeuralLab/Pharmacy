/**
 * Pharmacia DBMS - Client-Side Enhancements
 * - Theme toggle (Light / Dark)
 * - Responsive sidebar drawer
 * - Accessible sidebar navigation groups
 * - Sortable tables via Invoker Commands (`command="--sort"`) + fallback
 * - Live table search filtering
 * - Native <dialog> delete confirmation modal + closedby fallback
 * - Password visibility toggle (`aria-pressed`)
 */

document.addEventListener('DOMContentLoaded', () => {
  initThemeToggle();
  initSidebarDrawer();
  initNavGroups();
  initAlertDismiss();
  initPasswordToggles();
  initSortableTables();
  initTableFilters();
  initDeleteDialogs();
  initFormValidation();
});

function initThemeToggle() {
  const btn = document.getElementById('theme-toggle');
  if (!btn) return;
  btn.addEventListener('click', () => {
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    const next = isDark ? 'light' : 'dark';
    if (next === 'dark') {
      document.documentElement.setAttribute('data-theme', 'dark');
    } else {
      document.documentElement.removeAttribute('data-theme');
    }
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

    const applyFilter = () => {
      const term = input.value.trim().toLowerCase();
      let visible = 0;
      const rows = table.tBodies[0].rows;
      for (const row of rows) {
        if (row.dataset.emptyRow !== undefined) continue;
        const text = row.textContent.toLowerCase();
        const match = term === '' || text.includes(term);
        row.hidden = !match;
        if (match) visible++;
      }
      if (countEl) {
        countEl.textContent = `${visible} record${visible === 1 ? '' : 's'}`;
      }
    };

    input.addEventListener('input', applyFilter);
  });
}

function initDeleteDialogs() {
  const dialog = document.getElementById('confirm-delete-dialog');
  if (!dialog) return;

  const form = document.getElementById('confirm-delete-form');
  const fieldsBox = document.getElementById('confirm-delete-fields');
  const messageEl = document.getElementById('confirm-delete-message');

  // Fallback for browsers without closedby="any"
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
