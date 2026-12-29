<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_po'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $supId = (int)($_POST['sup_id'] ?? 0);
        $orderDate = trim($_POST['order_date'] ?? date('Y-m-d'));
        $expectedDate = trim($_POST['expected_date'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        $expParam = $expectedDate !== '' ? $expectedDate : null;
        $createdBy = (string)$_SESSION['user'];

        if ($supId <= 0 || $orderDate === '') {
            $error = 'Please select a supplier and order date.';
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO purchase_orders (sup_id, order_date, expected_date, status, total_cost, notes, created_by)
                 VALUES (?, ?, ?, 'Draft', 0.00, ?, ?)"
            );
            $stmt->bind_param('issss', $supId, $orderDate, $expParam, $notes, $createdBy);
            if ($stmt->execute()) {
                $newPoId = (int)$conn->insert_id;
                $stmt->close();
                audit_log('po_create', 'purchase_order', (string)$newPoId, null, [
                    'sup_id' => $supId,
                    'order_date' => $orderDate,
                    'expected_date' => $expParam,
                    'status' => 'Draft',
                ], $conn);
                $conn->close();
                redirect_with_flash('po-view.php?id=' . $newPoId, 'success', 'Purchase Order #' . $newPoId . ' created. Add medicines below.');
            } else {
                $error = 'Could not create Purchase Order.';
                $stmt->close();
            }
        }
    }
}

$suppliers = [];
if ($sRes = $conn->query('SELECT sup_id, sup_name FROM suppliers ORDER BY sup_name ASC')) {
    while ($s = $sRes->fetch_assoc()) {
        $suppliers[] = $s;
    }
}

$orders = [];
$sql = 'SELECT po.po_id, po.sup_id, s.sup_name, po.order_date, po.expected_date, po.status, po.total_cost, po.notes,
               (SELECT COUNT(*) FROM purchase_order_items poi WHERE poi.po_id = po.po_id) AS item_count
        FROM purchase_orders po
        LEFT JOIN suppliers s ON s.sup_id = po.sup_id
        ORDER BY po.po_id DESC';
if ($res = $conn->query($sql)) {
    while ($r = $res->fetch_assoc()) {
        $orders[] = $r;
    }
}

$draftCount = 0;
$orderedCount = 0;
$receivedCount = 0;
foreach ($orders as $o) {
    if ($o['status'] === 'Draft') $draftCount++;
    elseif (in_array($o['status'], ['Ordered', 'Partially Received'], true)) $orderedCount++;
    elseif ($o['status'] === 'Received') $receivedCount++;
}

$headerBtn = '<a href="reorder-suggestions.php" class="btn btn-secondary btn-sm">' . icon('sparkles', 16) . '<span>Reorder Suggestions</span></a>';
render_page_start('Purchase Orders', 'admin', (string)$_SESSION['user'], 'Create, track, and receive supplier purchase orders into batch inventory', $headerBtn);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="kpi-grid" aria-label="Purchase order summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Draft Orders</div>
      <div class="kpi-value"><?= $draftCount ?></div>
      <div class="kpi-sub">Ready to review &amp; send</div>
    </div>
    <span class="kpi-icon"><?= icon('file-text', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">In-Transit / Ordered</div>
      <div class="kpi-value"><?= $orderedCount ?></div>
      <div class="kpi-sub">Awaiting supplier delivery</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('truck', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Received Orders</div>
      <div class="kpi-value"><?= $receivedCount ?></div>
      <div class="kpi-sub">Added to batch inventory</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('check', 22) ?></span>
  </div>
</section>

<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Create New Purchase Order</h2>
  </div>
  <form method="post" action="purchase-orders.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="po-sup">Supplier <span class="req" aria-hidden="true">*</span></label>
        <select id="po-sup" name="sup_id" required>
          <option value="">Select supplier...</option>
          <?php foreach ($suppliers as $s): ?>
            <option value="<?= (int)$s['sup_id'] ?>"><?= e($s['sup_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="po-date">Order Date <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="po-date" name="order_date" value="<?= e(date('Y-m-d')) ?>" required>
      </div>
      <div class="form-field">
        <label for="po-exp">Expected Delivery</label>
        <input type="date" id="po-exp" name="expected_date" value="<?= e(date('Y-m-d', strtotime('+5 days'))) ?>">
      </div>
      <div class="form-field">
        <label for="po-notes">Notes</label>
        <input type="text" id="po-notes" name="notes" placeholder="Optional order reference or instructions">
      </div>
    </div>
    <div class="form-actions">
      <button type="submit" name="create_po" value="1" class="btn btn-primary"><?= icon('plus', 16) ?><span>Create Draft PO</span></button>
    </div>
  </form>
</section>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="po-search" placeholder="Filter by PO ID, supplier, or notes..." aria-label="Filter purchase orders" data-table-filter="po-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="filter-chips" data-filter-group="po-table" role="group" aria-label="Filter purchase orders by status">
      <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
      <button type="button" class="chip-btn" data-filter-value="draft" aria-pressed="false">Draft</button>
      <button type="button" class="chip-btn" data-filter-value="ordered" aria-pressed="false">Ordered</button>
      <button type="button" class="chip-btn" data-filter-value="received" aria-pressed="false">Received</button>
      <button type="button" class="chip-btn" data-filter-value="cancelled" aria-pressed="false">Cancelled</button>
    </div>
    <div class="toolbar-meta">
      <span data-row-count="po-table"><?= count($orders) ?> order<?= count($orders) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="po-table" data-export-name="purchase-orders.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="po-caption">
    <table class="data-table" id="po-table" data-sortable>
      <caption id="po-caption" class="visually-hidden">Supplier purchase orders</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="po-table" command="--sort" aria-description="Sortable"><span>PO #</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="po-table" command="--sort" aria-description="Sortable"><span>Supplier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="po-table" command="--sort" aria-description="Sortable"><span>Order Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="po-table" command="--sort" aria-description="Sortable"><span>Items</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="po-table" command="--sort" aria-description="Sortable"><span>Total Cost</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="po-table" command="--sort" aria-description="Sortable"><span>Status</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($orders)): ?>
          <tr data-empty-row><td colspan="7" class="empty-state">No purchase orders created yet.</td></tr>
        <?php else: ?>
          <?php foreach ($orders as $row):
            $st = $row['status'];
            $badge = $st === 'Received' ? 'badge-success' : ($st === 'Partially Received' ? 'badge-info' : ($st === 'Ordered' ? 'badge-info' : ($st === 'Cancelled' ? 'badge-danger' : 'badge-warning')));
          ?>
            <tr data-status="<?= e(strtolower($st)) ?>">
              <td class="num" data-value="<?= (int)$row['po_id'] ?>"><strong>#<?= (int)$row['po_id'] ?></strong></td>
              <td>
                <strong><?= e($row['sup_name'] ?: ('Supplier #' . $row['sup_id'])) ?></strong>
                <?php if (!empty($row['notes'])): ?>
                  <div class="field-hint"><?= e($row['notes']) ?></div>
                <?php endif; ?>
              </td>
              <td class="num">
                <?= e($row['order_date']) ?>
                <?php if (!empty($row['expected_date'])): ?>
                  <div class="field-hint">ETA: <?= e($row['expected_date']) ?></div>
                <?php endif; ?>
              </td>
              <td class="num" data-value="<?= (int)$row['item_count'] ?>"><?= (int)$row['item_count'] ?></td>
              <td class="num" data-value="<?= (float)$row['total_cost'] ?>"><strong><?= e(format_currency($row['total_cost'])) ?></strong></td>
              <td><span class="badge <?= $badge ?>"><?= e($st) ?></span></td>
              <td>
                <a href="po-view.php?id=<?= (int)$row['po_id'] ?>" class="btn btn-sm btn-secondary">Open PO</a>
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
