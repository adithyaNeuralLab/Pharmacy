<?php
/**
 * Shared application footer, accessible delete confirmation modal, and script loader.
 */
?>
      </main>

      <footer class="app-footer">
        <p>Pharmacia Drug Database Management System &bull; Developed by Adarsha A P &amp; Adithya M</p>
      </footer>
    </div>
  </div>

  <!-- Accessible Native Modal Dialog for Destructive Confirmations -->
  <dialog id="confirm-delete-dialog" class="modal-dialog" aria-labelledby="confirm-delete-title" closedby="any">
    <form method="post" action="" id="confirm-delete-form" class="modal-card">
      <?= csrf_field() ?>
      <div id="confirm-delete-fields"></div>
      <div class="modal-header">
        <span class="modal-icon-danger"><?= icon('alert', 22) ?></span>
        <div>
          <h2 id="confirm-delete-title" class="modal-title">Confirm Deletion</h2>
          <p id="confirm-delete-message" class="modal-desc">Are you sure you want to remove this record? This action cannot be undone.</p>
        </div>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" data-dialog-close autofocus>Cancel</button>
        <button type="submit" class="btn btn-danger">Delete Record</button>
      </div>
    </form>
  </dialog>

  <!-- Accessible Camera Barcode Scanner Modal -->
  <dialog id="barcode-scanner-dialog" class="modal-dialog" aria-labelledby="barcode-scanner-title" closedby="any">
    <div class="modal-card">
      <div class="modal-header">
        <span class="modal-icon-info"><?= icon('camera', 22) ?></span>
        <div>
          <h2 id="barcode-scanner-title" class="modal-title">Scan Medicine Barcode</h2>
          <p id="barcode-scanner-status" class="modal-desc">Point your camera at a medicine barcode or enter it manually.</p>
        </div>
      </div>
      <div class="scanner-viewport-wrap">
        <video id="barcode-scanner-video" class="scanner-video" playsinline muted></video>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" data-scanner-close autofocus>Close</button>
      </div>
    </div>
  </dialog>

  <!-- Session Inactivity Timeout Warning Dialog (Shown 1 Minute Before Logout) -->
  <?php $footerLogoutHref = (string)($GLOBALS['PHARMACIA_LOGOUT_HREF'] ?? (($_SESSION['role'] ?? '') === 'pharmacist' ? 'logout1.php' : 'logout.php')); ?>
  <dialog id="session-timeout-dialog" class="modal-dialog" aria-labelledby="session-timeout-title">
    <div class="modal-card">
      <div class="modal-header">
        <span class="modal-icon-danger"><?= icon('clock', 22) ?></span>
        <div>
          <h2 id="session-timeout-title" class="modal-title">Session Expiring Soon</h2>
          <p class="modal-desc">
            You have been inactive. For security, you will be automatically signed out in
            <strong id="session-timeout-countdown">60</strong> seconds.
          </p>
        </div>
      </div>
      <div class="modal-actions">
        <form method="post" action="<?= e($footerLogoutHref) ?>" id="session-logout-form" style="display:inline;">
          <?= csrf_field() ?>
          <button type="submit" class="btn btn-secondary">Sign Out Now</button>
        </form>
        <button type="button" class="btn btn-primary" id="session-stay-btn" autofocus>Stay Signed In</button>
      </div>
    </div>
  </dialog>

  <!-- Global Quick-Search Command Palette (Ctrl+K) -->
  <dialog id="cmd-palette-dialog" class="modal-dialog cmd-palette-dialog" aria-labelledby="cmd-palette-title" closedby="any">
    <div class="cmd-palette-card">
      <div class="cmd-palette-input-row">
        <span class="cmd-palette-icon"><?= icon('search', 18) ?></span>
        <input type="search"
               id="cmd-palette-input"
               placeholder="Search medicines, customers, invoices, suppliers..."
               aria-label="Global quick search"
               autocomplete="off">
        <button type="button" class="btn btn-ghost btn-sm" id="cmd-palette-close" aria-label="Close search">Esc</button>
      </div>
      <div id="cmd-palette-title" class="visually-hidden">Global Quick Search</div>
      <div class="cmd-palette-results" id="cmd-palette-results" role="listbox" aria-label="Search results">
        <div class="cmd-palette-empty">Type to search medicines, customers, invoices, or suppliers...</div>
      </div>
      <div class="cmd-palette-footer">
        <span><kbd>&uarr;</kbd> <kbd>&darr;</kbd> Navigate</span>
        <span><kbd>Enter</kbd> Open</span>
        <span><kbd>Esc</kbd> Close</span>
      </div>
    </div>
  </dialog>

  <!-- Reusable Generic Substitutes Modal (Inventory Lookup & POS) -->
  <dialog id="substitutes-dialog" class="modal-dialog" style="max-inline-size: min(680px, calc(100dvw - 2rem));" aria-labelledby="substitutes-dialog-title" closedby="any">
    <div class="modal-card">
      <div class="modal-header">
        <span class="modal-icon-info"><?= icon('repeat', 20) ?></span>
        <div>
          <h2 id="substitutes-dialog-title" class="modal-title">In-Stock Generic Substitutes</h2>
          <p id="substitutes-dialog-sub" class="modal-desc">Same normalized salt &amp; strength, sorted cheapest first.</p>
        </div>
      </div>
      <div id="substitutes-dialog-body" style="margin-block-start: 1rem;"></div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" data-subs-close autofocus>Close</button>
      </div>
    </div>
  </dialog>

  <div id="table-live-status" class="visually-hidden" role="status" aria-live="polite"></div>

  <script src="assets/js/app.js" defer></script>
</body>
</html>
