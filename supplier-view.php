<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$rows = [];
$res = $conn->query('SELECT sup_id, sup_name, sup_add, sup_phno, sup_mail FROM suppliers ORDER BY sup_id ASC');
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$headerBtn = '<a href="supplier-add.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Supplier</span></a>';
render_page_start('Suppliers', 'admin', (string)$_SESSION['user'], 'Manage pharmaceutical distributors and contact details', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="supplier-search" placeholder="Filter suppliers by name, address, phone, or email..." aria-label="Filter suppliers" data-table-filter="suppliers-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="suppliers-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="suppliers-table" data-export-name="suppliers.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="suppliers-caption">
    <table class="data-table" id="suppliers-table" data-sortable>
      <caption id="suppliers-caption" class="visually-hidden">Suppliers directory</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>Company Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>Address</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>Phone</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="suppliers-table" command="--sort" aria-description="Sortable"><span>Email</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="6" class="empty-state">No suppliers registered yet. <a href="supplier-add.php">Add a supplier</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['sup_id'] ?>">#<?= (int)$row['sup_id'] ?></td>
              <td><strong><?= e($row['sup_name']) ?></strong></td>
              <td><?= e($row['sup_add']) ?></td>
              <td class="num"><?= e($row['sup_phno']) ?></td>
              <td><?= e($row['sup_mail']) ?></td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-success-soft" href="supplier-update.php?id=<?= (int)$row['sup_id'] ?>" aria-label="Edit <?= e($row['sup_name']) ?>">
                    <?= icon('edit', 14) ?><span>Edit</span>
                  </a>
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="supplier-delete.php"
                          data-delete-label="<?= e($row['sup_name']) ?>"
                          data-delete-params="<?= e(json_encode(['id' => (int)$row['sup_id']])) ?>"
                          aria-label="Delete <?= e($row['sup_name']) ?>">
                    <?= icon('trash', 14) ?><span>Delete</span>
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
