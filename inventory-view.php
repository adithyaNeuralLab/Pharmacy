<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
get_pharmacy_settings($conn);

$rows = [];
$res = $conn->query(
    'SELECT med_id, med_name, med_qty, min_stock, category, med_price, mrp, hsn_code, gst_percent, location_rack, barcode, composition, storage_category, drug_schedule, requires_rx
     FROM meds ORDER BY med_id ASC'
);
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;"><a href="batches.php" class="btn btn-secondary btn-sm">' . icon('layers', 16) . '<span>Batches &amp; FEFO</span></a><a href="inventory-add.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Medicine</span></a></div>';
render_page_start('Medicine Inventory', 'admin', (string)$_SESSION['user'], 'Manage stock levels, barcodes, reorder thresholds, and rack locations', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <div class="scan-bar" style="flex: 1 1 300px; max-inline-size: 460px;">
      <search class="search-box">
        <span class="search-icon"><?= icon('search', 16) ?></span>
        <input type="search" id="inventory-search" placeholder="Filter or scan barcode, ID, name, rack..." aria-label="Filter medicines" data-table-filter="inventory-table" data-barcode-input>
        <kbd class="search-kbd" aria-hidden="true">/</kbd>
      </search>
      <button type="button" class="btn btn-secondary btn-sm" data-barcode-scan-btn="inventory-search" title="Scan medicine barcode with camera">
        <?= icon('camera', 15) ?><span>Scan</span>
      </button>
    </div>

    <div class="filter-chips" data-filter-group="inventory-table" role="group" aria-label="Filter by stock status">
      <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
      <button type="button" class="chip-btn" data-filter-value="healthy" aria-pressed="false">In Stock</button>
      <button type="button" class="chip-btn" data-filter-value="low" aria-pressed="false">Low Stock</button>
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
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Medicine &amp; Barcode</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Quantity</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Category</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>HSN / GST</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Price / MRP</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="inventory-table" command="--sort" aria-description="Sortable"><span>Rack</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="8" class="empty-state">No medicines in inventory yet. <a href="inventory-add.php">Add your first medicine</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $qty = (int)$row['med_qty'];
            $minStock = (int)($row['min_stock'] ?? 50);
            $badgeClass = $qty <= 0 ? 'badge-danger' : ($qty < $minStock ? 'badge-warning' : 'badge-success');
            $rowStatus = $qty <= 0 ? 'out' : ($qty < $minStock ? 'low' : 'healthy');
            $mrpVal = (float)($row['mrp'] ?? 0) > 0 ? (float)$row['mrp'] : (float)$row['med_price'];
            $gstVal = (float)($row['gst_percent'] ?? 12);
          ?>
            <tr data-status="<?= $rowStatus ?>">
              <td class="num" data-value="<?= (int)$row['med_id'] ?>">#<?= (int)$row['med_id'] ?></td>
              <td>
                <a href="med-view.php?id=<?= (int)$row['med_id'] ?>"><strong><?= e($row['med_name']) ?></strong></a>
                <?= drug_schedule_badge_html((string)($row['drug_schedule'] ?? 'OTC'), (int)$row['requires_rx'] === 1) ?>
                <?= storage_category_badge_html((string)($row['storage_category'] ?? 'Room Temp')) ?>
                <?php if (!empty($row['barcode'])): ?>
                  <div class="field-hint"><code><?= e($row['barcode']) ?></code></div>
                <?php endif; ?>
              </td>
              <td class="num" data-value="<?= $qty ?>"><span class="badge <?= $badgeClass ?>"><?= $qty ?> units</span></td>
              <td><span class="badge badge-neutral"><?= e($row['category']) ?></span></td>
              <td>
                <code><?= e($row['hsn_code'] !== '' ? $row['hsn_code'] : '—') ?></code>
                <div class="field-hint">GST <?= e(rtrim(rtrim(number_format($gstVal, 2), '0'), '.')) ?>%</div>
              </td>
              <td class="num" data-value="<?= (float)$row['med_price'] ?>">
                <strong><?= e(format_currency($row['med_price'])) ?></strong>
                <?php if (abs($mrpVal - (float)$row['med_price']) >= 0.01): ?>
                  <div class="field-hint">MRP <?= e(format_currency($mrpVal)) ?></div>
                <?php endif; ?>
              </td>
              <td><?= e($row['location_rack']) ?></td>
              <td>
                <div class="table-actions">
                  <button type="button"
                          class="btn btn-sm btn-secondary"
                          data-substitutes-btn
                          data-med-id="<?= (int)$row['med_id'] ?>"
                          data-pos-base="pos1.php">
                    <?= icon('repeat', 14) ?><span>Substitutes</span>
                  </button>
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
