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
          <h1 id="confirm-delete-title" class="modal-title">Confirm Deletion</h1>
          <p id="confirm-delete-message" class="modal-desc">Are you sure you want to remove this record? This action cannot be undone.</p>
        </div>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" data-dialog-close autofocus>Cancel</button>
        <button type="submit" class="btn btn-danger">Delete Record</button>
      </div>
    </form>
  </dialog>

  <div id="table-live-status" class="visually-hidden" role="status" aria-live="polite"></div>

  <script src="assets/js/app.js" defer></script>
</body>
</html>
