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

  <div id="table-live-status" class="visually-hidden" role="status" aria-live="polite"></div>

  <script src="assets/js/app.js" defer></script>
</body>
</html>
