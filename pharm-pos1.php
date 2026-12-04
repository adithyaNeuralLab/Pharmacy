<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_pharmacist();
$ename = get_pharmacist_name($conn);
$eid = (int)$_SESSION['user'];

$error = '';
$successMsg = '';

$sid = (int)($_GET['sid'] ?? $_POST['sid'] ?? $_SESSION['active_pharm_sale_id'] ?? 0);
if (isset($_GET['new'])) {
    unset($_SESSION['active_pharm_sale_id']);
    $sid = 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['custadd'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $cid = (int)($_POST['cid'] ?? 0);
        if ($cid <= 0) {
            $error = 'Please select a valid customer to start a sale.';
        } else {
            $stmtIns = $conn->prepare('INSERT INTO sales (c_id, e_id) VALUES (?, ?)');
            $stmtIns->bind_param('ii', $cid, $eid);
            if ($stmtIns->execute()) {
                $sid = (int)$conn->insert_id;
                $_SESSION['active_pharm_sale_id'] = $sid;
                $successMsg = 'Started new order #' . $sid . '. Now select medicines to add.';
            } else {
                $error = 'Could not start sale for the selected customer.';
            }
            $stmtIns->close();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        if ($sid <= 0) {
            $error = 'Please select a customer and click "Start New Sale" first.';
        } else {
            $mid = (int)($_POST['medid'] ?? 0);
            $qty = (int)($_POST['mcqty'] ?? 0);

            $stmtMed = $conn->prepare('SELECT med_id, med_name, med_qty, med_price FROM meds WHERE med_id = ? LIMIT 1');
            $stmtMed->bind_param('i', $mid);
            $stmtMed->execute();
            $medData = $stmtMed->get_result()->fetch_assoc();
            $stmtMed->close();

            if (!$medData) {
                $error = 'Please select a valid medicine.';
            } elseif ($qty <= 0 || $qty > (int)$medData['med_qty']) {
                $error = 'Invalid quantity. Available stock for ' . $medData['med_name'] . ' is ' . (int)$medData['med_qty'] . '.';
            } else {
                $totPrice = (float)$medData['med_price'] * $qty;
                $stmtItem = $conn->prepare(
                    'INSERT INTO sales_items (sale_id, med_id, sale_qty, tot_price) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE sale_qty = sale_qty + VALUES(sale_qty), tot_price = tot_price + VALUES(tot_price)'
                );
                $stmtItem->bind_param('iiid', $sid, $mid, $qty, $totPrice);
                if ($stmtItem->execute()) {
                    $conn->query("SET @p0 = $sid");
                    $conn->query('CALL `TOTAL_AMT`(@p0, @p1)');
                    $successMsg = 'Added ' . $qty . ' × ' . $medData['med_name'] . ' to Order #' . $sid . '.';
                } else {
                    $error = 'Could not add medicine to order.';
                }
                $stmtItem->close();
            }
        }
    }
}

$customers = [];
if ($cRes = $conn->query('SELECT c_id, c_fname, c_lname, c_phno FROM customer ORDER BY c_fname ASC, c_lname ASC')) {
    while ($c = $cRes->fetch_assoc()) {
        $customers[] = $c;
    }
}

$meds = [];
if ($mRes = $conn->query('SELECT med_id, med_name, med_qty, category, med_price, location_rack FROM meds ORDER BY med_name ASC')) {
    while ($m = $mRes->fetch_assoc()) {
        $meds[] = $m;
    }
}

$selectedMed = null;
if (isset($_POST['search']) && !empty($_POST['med'])) {
    $medSearchId = (int)$_POST['med'];
    foreach ($meds as $m) {
        if ((int)$m['med_id'] === $medSearchId) {
            $selectedMed = $m;
            break;
        }
    }
}

$activeSale = null;
$orderItems = [];
if ($sid > 0) {
    $stmtSale = $conn->prepare(
        "SELECT s.sale_id, s.c_id, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, s.s_date, s.total_amt
         FROM sales s
         LEFT JOIN customer c ON c.c_id = s.c_id
         WHERE s.sale_id = ? LIMIT 1"
    );
    $stmtSale->bind_param('i', $sid);
    $stmtSale->execute();
    $activeSale = $stmtSale->get_result()->fetch_assoc();
    $stmtSale->close();

    if ($activeSale) {
        $_SESSION['active_pharm_sale_id'] = $sid;
        $stmtItems = $conn->prepare(
            'SELECT si.med_id, m.med_name, m.med_price, si.sale_qty, si.tot_price
             FROM sales_items si
             LEFT JOIN meds m ON m.med_id = si.med_id
             WHERE si.sale_id = ?'
        );
        $stmtItems->bind_param('i', $sid);
        $stmtItems->execute();
        $resItems = $stmtItems->get_result();
        while ($it = $resItems->fetch_assoc()) {
            $orderItems[] = $it;
        }
        $stmtItems->close();
    } else {
        $sid = 0;
        unset($_SESSION['active_pharm_sale_id']);
    }
}

$headerBtn = $sid > 0
    ? '<a href="pharm-pos1.php?new=1" class="btn btn-secondary btn-sm">' . icon('plus', 16) . '<span>Start Fresh Order</span></a>'
    : '';
render_page_start('Point of Sale', 'pharmacist', $ename, 'Select a customer, add medicines, and generate a receipt', $headerBtn);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<?php if ($successMsg !== ''): ?>
  <div class="alert alert-success" role="status"><span><?= e($successMsg) ?></span></div>
<?php endif; ?>

<div class="pos-grid">
  <div class="stack-lg">
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">1. Customer &amp; Order</h2>
        <?php if ($activeSale): ?>
          <span class="badge badge-success">Active Order #<?= (int)$activeSale['sale_id'] ?></span>
        <?php endif; ?>
      </div>

      <form method="post" action="pharm-pos1.php">
        <?= csrf_field() ?>
        <div class="form-field" style="margin-block-end: 0.9rem;">
          <label for="cid">Select Customer <span class="req" aria-hidden="true">*</span></label>
          <select id="cid" name="cid" required>
            <option value="">Choose a customer...</option>
            <?php foreach ($customers as $c): ?>
              <option value="<?= (int)$c['c_id'] ?>"<?= ($activeSale && (int)$activeSale['c_id'] === (int)$c['c_id']) ? ' selected' : '' ?>>
                <?= e($c['c_fname'] . ' ' . $c['c_lname']) ?> (#<?= (int)$c['c_id'] ?> &bull; <?= e($c['c_phno']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="display: flex; gap: 0.65rem; flex-wrap: wrap;">
          <button type="submit" name="custadd" value="1" class="btn btn-primary">
            <?= $activeSale ? 'Start Another Sale' : 'Start New Sale' ?>
          </button>
          <a href="pharm-customer.php" class="btn btn-secondary">New Customer</a>
        </div>
      </form>
    </section>

    <section class="card">
      <div class="card-header">
        <h2 class="card-title">2. Add Medicine to Order</h2>
      </div>

      <form method="post" action="pharm-pos1.php<?= $sid > 0 ? '?sid=' . $sid : '' ?>" id="pharm-pos-med-form">
        <?= csrf_field() ?>
        <input type="hidden" name="sid" value="<?= (int)$sid ?>">

        <div class="form-field" style="margin-block-end: 1rem;">
          <label for="med-select">Medicine <span class="req" aria-hidden="true">*</span></label>
          <select id="med-select" name="med">
            <option value="">Choose medicine...</option>
            <?php foreach ($meds as $m): ?>
              <option value="<?= (int)$m['med_id'] ?>"
                      data-id="<?= (int)$m['med_id'] ?>"
                      data-cat="<?= e($m['category']) ?>"
                      data-loc="<?= e($m['location_rack']) ?>"
                      data-qty="<?= (int)$m['med_qty'] ?>"
                      data-price="<?= e($m['med_price']) ?>"
                      <?= ($selectedMed && (int)$selectedMed['med_id'] === (int)$m['med_id']) ? ' selected' : '' ?>>
                <?= e($m['med_name']) ?> (<?= (int)$m['med_qty'] ?> avail &bull; <?= e(format_currency($m['med_price'])) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-grid" style="margin-block-end: 1rem;">
          <div class="form-field">
            <label for="medid">Medicine ID</label>
            <input type="number" id="medid" name="medid" value="<?= e($selectedMed['med_id'] ?? '') ?>" readonly>
          </div>
          <div class="form-field">
            <label for="mcat">Category</label>
            <input type="text" id="mcat" name="mcat" value="<?= e($selectedMed['category'] ?? '') ?>" readonly>
          </div>
          <div class="form-field">
            <label for="mloc">Rack Location</label>
            <input type="text" id="mloc" name="mloc" value="<?= e($selectedMed['location_rack'] ?? '') ?>" readonly>
          </div>
          <div class="form-field">
            <label for="mqty">Available Stock</label>
            <input type="number" id="mqty" name="mqty" value="<?= e($selectedMed['med_qty'] ?? '') ?>" readonly>
          </div>
          <div class="form-field">
            <label for="mprice">Unit Price (₹)</label>
            <input type="number" step="0.01" id="mprice" name="mprice" value="<?= e($selectedMed['med_price'] ?? '') ?>" readonly>
          </div>
          <div class="form-field">
            <label for="mcqty">Quantity Required <span class="req" aria-hidden="true">*</span></label>
            <input type="number" id="mcqty" name="mcqty" min="1" placeholder="1">
          </div>
        </div>

        <div style="display: flex; gap: 0.65rem; flex-wrap: wrap;">
          <button type="submit" name="add" value="1" class="btn btn-primary">
            <?= icon('plus', 16) ?><span>Add to Order</span>
          </button>
          <noscript>
            <button type="submit" name="search" value="1" class="btn btn-secondary">Load Medicine Details</button>
          </noscript>
        </div>
      </form>
    </section>
  </div>

  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Current Order Summary</h2>
      <?php if ($activeSale): ?>
        <a href="pharm-pos2.php?sid=<?= (int)$activeSale['sale_id'] ?>" class="btn btn-primary btn-sm">
          <?= icon('receipt', 16) ?><span>View Invoice &amp; Checkout</span>
        </a>
      <?php endif; ?>
    </div>

    <?php if (!$activeSale): ?>
      <div class="empty-state">
        Select a customer and click <strong>Start New Sale</strong> to begin building an invoice.
      </div>
    <?php else: ?>
      <div class="invoice-meta">
        <div class="invoice-meta-item">
          <small>Order ID</small>
          <strong>#<?= (int)$activeSale['sale_id'] ?></strong>
        </div>
        <div class="invoice-meta-item">
          <small>Customer</small>
          <strong><?= e($activeSale['customer_name'] ?: ('Customer #' . $activeSale['c_id'])) ?></strong>
        </div>
        <div class="invoice-meta-item">
          <small>Date</small>
          <strong><?= e($activeSale['s_date']) ?></strong>
        </div>
      </div>

      <div class="table-wrapper" tabindex="0" role="region" aria-label="Current order items">
        <table class="data-table" style="min-inline-size: 460px;">
          <thead>
            <tr>
              <th scope="col">Medicine</th>
              <th scope="col">Qty</th>
              <th scope="col">Unit Price</th>
              <th scope="col">Total</th>
              <th scope="col">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($orderItems)): ?>
              <tr><td colspan="5" class="empty-state">No medicines added to this order yet.</td></tr>
            <?php else: ?>
              <?php
              $runningTotal = 0.0;
              foreach ($orderItems as $item):
                $runningTotal += (float)$item['tot_price'];
              ?>
                <tr>
                  <td><strong><?= e($item['med_name'] ?: ('Med #' . $item['med_id'])) ?></strong></td>
                  <td class="num"><?= (int)$item['sale_qty'] ?></td>
                  <td class="num"><?= e(format_currency($item['med_price'])) ?></td>
                  <td class="num"><strong><?= e(format_currency($item['tot_price'])) ?></strong></td>
                  <td>
                    <button type="button"
                            class="btn btn-sm btn-danger-soft"
                            data-delete-action="pharm-pos-delete.php"
                            data-delete-label="<?= e($item['med_name'] ?: 'Item') ?> from Order #<?= (int)$activeSale['sale_id'] ?>"
                            data-delete-params="<?= e(json_encode(['slid' => (int)$activeSale['sale_id'], 'mid' => (int)$item['med_id'], 'return' => 'pos1'])) ?>">
                      <?= icon('trash', 14) ?><span>Remove</span>
                    </button>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <?php if (!empty($orderItems)): ?>
        <div class="invoice-total-bar">
          <div>
            <strong>Order Subtotal</strong>
            <div class="field-hint"><?= count($orderItems) ?> line item<?= count($orderItems) === 1 ? '' : 's' ?></div>
          </div>
          <div class="invoice-total-amount"><?= e(format_currency($runningTotal)) ?></div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>

<script>
  (function () {
    const sel = document.getElementById('med-select');
    if (!sel) return;
    sel.addEventListener('change', () => {
      const opt = sel.options[sel.selectedIndex];
      if (!opt || !opt.value) {
        ['medid', 'mcat', 'mloc', 'mqty', 'mprice'].forEach((id) => {
          const el = document.getElementById(id);
          if (el) el.value = '';
        });
        return;
      }
      document.getElementById('medid').value = opt.dataset.id || '';
      document.getElementById('mcat').value = opt.dataset.cat || '';
      document.getElementById('mloc').value = opt.dataset.loc || '';
      document.getElementById('mqty').value = opt.dataset.qty || '';
      document.getElementById('mprice').value = opt.dataset.price || '';
      const qtyInput = document.getElementById('mcqty');
      if (qtyInput) {
        qtyInput.max = opt.dataset.qty || '';
        if (!qtyInput.value) qtyInput.value = '1';
      }
    });
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
