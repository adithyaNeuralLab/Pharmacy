<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_pharmacist();
ensure_pharmacy_upgrade_schema($conn);
get_pharmacy_settings($conn);
$ename = get_pharmacist_name($conn);

$searchTerm = trim($_POST['valuetosearch'] ?? $_GET['q'] ?? '');
$rows = [];

if ($searchTerm !== '') {
    $stmt = $conn->prepare('CALL `SEARCH_INVENTORY`(?)');
    $stmt->bind_param('s', $searchTerm);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $res->free();
    }
    $stmt->close();
    while ($conn->more_results() && $conn->next_result()) {
    }
} else {
    $res = $conn->query('SELECT med_id AS medid, med_name AS medname, med_qty AS medqty, category AS medcategory, med_price AS medprice, mrp AS medmrp, hsn_code AS medhsn, gst_percent AS medgst, drug_schedule AS drugschedule, requires_rx AS requiresrx, location_rack AS medlocation FROM meds ORDER BY med_name ASC');
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }
}

$storageMap = [];
if ($stRes = $conn->query('SELECT med_id, storage_category FROM meds')) {
    while ($sr = $stRes->fetch_assoc()) {
        $storageMap[(int)$sr['med_id']] = (string)($sr['storage_category'] ?? 'Room Temp');
    }
    $stRes->free();
}

$headerBtn = '<a href="pharm-pos1.php" class="btn btn-primary btn-sm">' . icon('cart', 16) . '<span>Go to POS</span></a>';
render_page_start('Inventory Lookup', 'pharmacist', $ename, 'Search medicines by name, category, ID, or rack location', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search style="flex: 1 1 320px; max-inline-size: 620px;">
      <form method="post" action="pharm-inventory.php" style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
        <div class="search-box" style="flex: 1 1 220px;">
          <span class="search-icon"><?= icon('search', 16) ?></span>
          <input type="search" id="pharm-inv-search" name="valuetosearch" value="<?= e($searchTerm) ?>" placeholder="Search or scan barcode, name, rack..." aria-label="Search medicines" data-table-filter="pharm-inv-table" data-barcode-input>
          <kbd class="search-kbd" aria-hidden="true">/</kbd>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" data-barcode-scan-btn="pharm-inv-search" title="Scan barcode with camera">
          <?= icon('camera', 15) ?><span>Scan</span>
        </button>
        <button type="submit" name="search" value="1" class="btn btn-primary">Search</button>
        <?php if ($searchTerm !== ''): ?>
          <a href="pharm-inventory.php" class="btn btn-secondary">Reset</a>
        <?php endif; ?>
      </form>
    </search>
    <div class="toolbar-meta">
      <div class="filter-chips" data-filter-group="pharm-inv-table" role="group" aria-label="Filter by stock status">
        <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
        <button type="button" class="chip-btn" data-filter-value="healthy" aria-pressed="false">In Stock</button>
        <button type="button" class="chip-btn" data-filter-value="low" aria-pressed="false">Low (&lt;50)</button>
        <button type="button" class="chip-btn" data-filter-value="out" aria-pressed="false">Out</button>
      </div>
      <span data-row-count="pharm-inv-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="pharm-inv-caption">
    <table class="data-table" id="pharm-inv-table" data-sortable>
      <caption id="pharm-inv-caption" class="visually-hidden">Medicine inventory search results</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="pharm-inv-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-inv-table" command="--sort" aria-description="Sortable"><span>Medicine Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="pharm-inv-table" command="--sort" aria-description="Sortable"><span>Available</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-inv-table" command="--sort" aria-description="Sortable"><span>Category</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-inv-table" command="--sort" aria-description="Sortable"><span>HSN / GST</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="pharm-inv-table" command="--sort" aria-description="Sortable"><span>Price / MRP</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-inv-table" command="--sort" aria-description="Sortable"><span>Rack Location</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="8" class="empty-state">No medicines matched your search.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $qty = (int)$row['medqty'];
            $badgeClass = $qty <= 0 ? 'badge-danger' : ($qty < 50 ? 'badge-warning' : 'badge-success');
            $rowStatus = $qty <= 0 ? 'out' : ($qty < 50 ? 'low' : 'healthy');
            $gstVal = (float)($row['medgst'] ?? 12);
            $storCat = $storageMap[(int)$row['medid']] ?? 'Room Temp';
          ?>
            <tr data-status="<?= $rowStatus ?>">
              <td class="num" data-value="<?= (int)$row['medid'] ?>">#<?= (int)$row['medid'] ?></td>
              <td>
                <a href="med-view.php?id=<?= (int)$row['medid'] ?>"><strong><?= e($row['medname']) ?></strong></a>
                <?= drug_schedule_badge_html((string)($row['drugschedule'] ?? 'OTC'), (int)($row['requiresrx'] ?? 0) === 1) ?>
                <?= storage_category_badge_html($storCat) ?>
              </td>
              <td class="num" data-value="<?= $qty ?>"><span class="badge <?= $badgeClass ?>"><?= $qty ?> units</span></td>
              <td><span class="badge badge-neutral"><?= e($row['medcategory']) ?></span></td>
              <td>
                <code><?= e(!empty($row['medhsn']) ? $row['medhsn'] : '—') ?></code>
                <div class="field-hint">GST <?= e(rtrim(rtrim(number_format($gstVal, 2), '0'), '.')) ?>%</div>
              </td>
              <td class="num" data-value="<?= (float)$row['medprice'] ?>"><?= e(format_currency($row['medprice'])) ?></td>
              <td><strong><?= e($row['medlocation']) ?></strong></td>
              <td>
                <button type="button"
                        class="btn btn-sm btn-secondary"
                        data-substitutes-btn
                        data-med-id="<?= (int)$row['medid'] ?>"
                        data-pos-base="pharm-pos1.php">
                  <?= icon('repeat', 14) ?><span>Substitutes</span>
                </button>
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
