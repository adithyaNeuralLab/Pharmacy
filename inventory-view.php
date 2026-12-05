<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$rows = [];
$res = $conn->query('SELECT med_id, med_name, med_qty, category, med_price, location_rack FROM meds ORDER BY med_id ASC');
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$headerBtn = '<a href="inventory-add.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Medicine</span></a>';
render_page_start('Medicine Inventory', 'admin', (string)$_SESSION['user'], 'Manage stock levels, categories, pricing, and rack locations', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="inventory-search" placeholder="Filter by ID, name, category, or rack..." aria-label="Filter medicines" data-table-filter="inventory-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="filter-chips" data-filter-group="inventory-table" role="group" aria-label="Filter by stock status">
      <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
      <button type="button" class="chip-btn" data-filter-value="healthy" aria-pressed="false">In Stock</button>
      <button type="button" class="chip-btn" data-filter-value="low" aria-pressed="false">Low (&lt;50)</button>
      <button type="button" class="chip-btn" data-filter-value="out" aria-pressed="false">Out</button>
    </div>
    <div class="toolbar-meta">
      <span data-row-count="inventory-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="inventory-table" data-export-name="inventory.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="inventory-caption">
    <table class="data-table" id="inventory-table" data-sortable>
      <caption id="inventory-caption" class="visually-hidden">Medicine inventory list</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Medicine Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Quantity</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Category</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Unit Price</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Rack Location</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="7" class="empty-state">No medicines in inventory yet. <a href="inventory-add.php">Add your first medicine</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $qty = (int)$row['med_qty'];
            $badgeClass = $qty <= 0 ? 'badge-danger' : ($qty < 50 ? 'badge-warning' : 'badge-success');
            $rowStatus = $qty <= 0 ? 'out' : ($qty < 50 ? 'low' : 'healthy');
          ?>
            <tr data-status="<?= $rowStatus ?>">
              <td class="num" data-value="<?= (int)$row['med_id'] ?>">#<?= (int)$row['med_id'] ?></td>
              <td><strong><?= e($row['med_name']) ?></strong></td>
              <td class="num" data-value="<?= $qty ?>"><span class="badge <?= $badgeClass ?>"><?= $qty ?> units</span></td>
              <td><span class="badge badge-neutral"><?= e($row['category']) ?></span></td>
              <td class="num" data-value="<?= (float)$row['med_price'] ?>"><?= e(format_currency($row['med_price'])) ?></td>
              <td><?= e($row['location_rack']) ?></td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-success-soft" href="inventory-update.php?id=<?= (int)$row['med_id'] ?>" aria-label="Edit <?= e($row['med_name']) ?>">
                    <?= icon('edit', 14) ?><span>Edit</span>
                  </a>
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="inventory-delete.php"
                          data-delete-label="<?= e($row['med_name']) ?>"
                          data-delete-params="<?= e(json_encode(['id' => (int)$row['med_id']])) ?>"
                          aria-label="Delete <?= e($row['med_name']) ?>">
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
