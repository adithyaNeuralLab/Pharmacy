<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$error = '';
$successMsg = '';

// Resolve active sale ID from URL or session
$sid = (int)($_GET['sid'] ?? $_POST['sid'] ?? $_SESSION['active_admin_sale_id'] ?? 0);
if (isset($_GET['new'])) {
    unset($_SESSION['active_admin_sale_id']);
    $sid = 0;
}

// Lookup Admin's employee ID
$eid = (int)($_SESSION['admin_id'] ?? 1);
$stmtAdmin = $conn->prepare('SELECT id FROM admin WHERE a_username = ? LIMIT 1');
$stmtAdmin->bind_param('s', $_SESSION['user']);
$stmtAdmin->execute();
if ($aRow = $stmtAdmin->get_result()->fetch_assoc()) {
    $eid = (int)$aRow['id'];
}
$stmtAdmin->close();

// Step 1: Start a sale for a customer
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
                $_SESSION['active_admin_sale_id'] = $sid;
                $successMsg = 'Started new order #' . $sid . '. Now select medicines to add.';
            } else {
                $error = 'Could not create sale for the selected customer.';
            }
            $stmtIns->close();
        }
    }
}

// Step 2a: Add medicine item to the active sale
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif ($sid <= 0) {
        $error = 'Please select a customer and click "Start New Sale" first.';
    } else {
        $mid = (int)($_POST['medid'] ?? $_POST['med'] ?? 0);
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
            $stmtEx = $conn->prepare('SELECT sale_qty, tot_price FROM sales_items WHERE sale_id = ? AND med_id = ? LIMIT 1');
            $stmtEx->bind_param('ii', $sid, $mid);
            $stmtEx->execute();
            $existing = $stmtEx->get_result()->fetch_assoc();
            $stmtEx->close();

            $newQty = $qty + (int)($existing['sale_qty'] ?? 0);
            $newTot = round((float)$medData['med_price'] * $newQty, 2);

            $conn->begin_transaction();
            try {
                if ($existing) {
                    $stmtDel = $conn->prepare('DELETE FROM sales_items WHERE sale_id = ? AND med_id = ?');
                    $stmtDel->bind_param('ii', $sid, $mid);
                    $stmtDel->execute();
                    $stmtDel->close();
                }
                $stmtItem = $conn->prepare('INSERT INTO sales_items (sale_id, med_id, sale_qty, tot_price) VALUES (?, ?, ?, ?)');
                $stmtItem->bind_param('iiid', $sid, $mid, $newQty, $newTot);
                $stmtItem->execute();
                $stmtItem->close();
                $conn->commit();

                $conn->query("SET @p0 = $sid");
                $conn->query('CALL `TOTAL_AMT`(@p0, @p1)');
                $successMsg = 'Added ' . $qty . ' × ' . $medData['med_name'] . ' to Order #' . $sid . '.';
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Could not add medicine to order.';
            }
        }
    }
}

// Step 2b: Adjust line-item quantity (+1 / -1)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['step_qty']) && $sid > 0) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $mid = (int)($_POST['mid'] ?? 0);
        $delta = (int)($_POST['delta'] ?? 0);
        if ($mid > 0 && ($delta === 1 || $delta === -1)) {
            $stmtEx = $conn->prepare('SELECT sale_qty FROM sales_items WHERE sale_id = ? AND med_id = ? LIMIT 1');
            $stmtEx->bind_param('ii', $sid, $mid);
            $stmtEx->execute();
            $existing = $stmtEx->get_result()->fetch_assoc();
            $stmtEx->close();

            $stmtMed = $conn->prepare('SELECT med_name, med_qty, med_price FROM meds WHERE med_id = ? LIMIT 1');
            $stmtMed->bind_param('i', $mid);
            $stmtMed->execute();
            $medData = $stmtMed->get_result()->fetch_assoc();
            $stmtMed->close();

            if ($existing && $medData) {
                $currentQty = (int)$existing['sale_qty'];
                $newQty = $currentQty + $delta;
                if ($delta > 0 && (int)$medData['med_qty'] < 1) {
                    $error = 'No additional stock left for ' . $medData['med_name'] . '.';
                } else {
                    $conn->begin_transaction();
                    try {
                        $stmtDel = $conn->prepare('DELETE FROM sales_items WHERE sale_id = ? AND med_id = ?');
                        $stmtDel->bind_param('ii', $sid, $mid);
                        $stmtDel->execute();
                        $stmtDel->close();

                        if ($newQty > 0) {
                            $newTot = round((float)$medData['med_price'] * $newQty, 2);
                            $stmtIns = $conn->prepare('INSERT INTO sales_items (sale_id, med_id, sale_qty, tot_price) VALUES (?, ?, ?, ?)');
                            $stmtIns->bind_param('iiid', $sid, $mid, $newQty, $newTot);
                            $stmtIns->execute();
                            $stmtIns->close();
                        }
                        $conn->commit();

                        $conn->query("SET @p0 = $sid");
                        $conn->query('CALL `TOTAL_AMT`(@p0, @p1)');
                        $successMsg = $newQty > 0
                            ? 'Updated ' . $medData['med_name'] . ' quantity to ' . $newQty . '.'
                            : 'Removed ' . $medData['med_name'] . ' from Order #' . $sid . '.';
                    } catch (Throwable $e) {
                        $conn->rollback();
                        $error = 'Could not update item quantity.';
                    }
                }
            }
        }
    }
}

// Load dropdown lists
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

// Active order info + line items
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
        $_SESSION['active_admin_sale_id'] = $sid;
        $stmtItems = $conn->prepare(
            'SELECT si.med_id, m.med_name, m.med_price, m.med_qty AS stock_left, si.sale_qty, si.tot_price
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
        unset($_SESSION['active_admin_sale_id']);
    }
}

$headerBtn = $sid > 0
    ? '<a href="pos1.php?new=1" class="btn btn-secondary btn-sm">' . icon('plus', 16) . '<span>Start Fresh Order</span></a>'
    : '';
render_page_start('Point of Sale', 'admin', (string)$_SESSION['user'], 'Select a customer, add medicines, and generate a printable invoice', $headerBtn);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<?php if ($successMsg !== ''): ?>
  <div class="alert alert-success" role="status"><span><?= e($successMsg) ?></span></div>
<?php endif; ?>

<div class="pos-grid">
  <div class="stack-lg">
    <!-- Step 1: Customer Selection -->
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">1. Customer &amp; Order</h2>
        <?php if ($activeSale): ?>
          <span class="badge badge-success">Active Order #<?= (int)$activeSale['sale_id'] ?></span>
        <?php endif; ?>
      </div>

      <form method="post" action="pos1.php">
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
          <a href="customer-add.php" class="btn btn-secondary">New Customer</a>
        </div>
      </form>
    </section>

    <!-- Step 2: Add Medicine -->
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">2. Add Medicine to Order</h2>
      </div>

      <form method="post" action="pos1.php<?= $sid > 0 ? '?sid=' . $sid : '' ?>" id="pos-med-form" data-validate>
        <?= csrf_field() ?>
        <input type="hidden" name="sid" value="<?= (int)$sid ?>">
        <input type="hidden" id="medid" name="medid" value="<?= e($selectedMed['med_id'] ?? '') ?>">

        <div class="form-field" style="margin-block-end: 0.75rem;">
          <label for="med-quick-filter">Find Medicine</label>
          <div class="search-box" style="max-inline-size: none;">
            <span class="search-icon"><?= icon('search', 16) ?></span>
            <input type="search" id="med-quick-filter" placeholder="Type name, category, or rack to narrow list..." autocomplete="off">
          </div>
        </div>

        <div class="form-field" style="margin-block-end: 0.9rem;">
          <label for="med-select">Medicine <span class="req" aria-hidden="true">*</span></label>
          <select id="med-select" name="med" required>
            <option value="">Choose medicine...</option>
            <?php foreach ($meds as $m):
              $avail = (int)$m['med_qty'];
            ?>
              <option value="<?= (int)$m['med_id'] ?>"
                      data-id="<?= (int)$m['med_id'] ?>"
                      data-name="<?= e($m['med_name']) ?>"
                      data-cat="<?= e($m['category']) ?>"
                      data-loc="<?= e($m['location_rack']) ?>"
                      data-qty="<?= $avail ?>"
                      data-price="<?= e($m['med_price']) ?>"
                      <?= $avail <= 0 ? 'disabled' : '' ?>
                      <?= ($selectedMed && (int)$selectedMed['med_id'] === (int)$m['med_id']) ? ' selected' : '' ?>>
                <?= e($m['med_name']) ?> &mdash; <?= $avail <= 0 ? 'Out of stock' : ($avail . ' avail • ' . format_currency($m['med_price'])) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="med-preview-card" id="med-preview"<?= $selectedMed ? '' : ' hidden' ?>>
          <div class="med-preview-grid">
            <div class="med-preview-stat">
              <small>Category</small>
              <strong id="preview-cat"><?= e($selectedMed['category'] ?? '—') ?></strong>
            </div>
            <div class="med-preview-stat">
              <small>Rack</small>
              <strong id="preview-loc"><?= e($selectedMed['location_rack'] ?? '—') ?></strong>
            </div>
            <div class="med-preview-stat">
              <small>In Stock</small>
              <strong id="preview-qty"><?= e($selectedMed['med_qty'] ?? '0') ?></strong>
            </div>
            <div class="med-preview-stat">
              <small>Unit Price</small>
              <strong id="preview-price"><?= $selectedMed ? e(format_currency($selectedMed['med_price'])) : '₹0.00' ?></strong>
            </div>
          </div>
        </div>

        <div class="pos-qty-row">
          <div class="form-field">
            <label for="mcqty">Quantity <span class="req" aria-hidden="true">*</span></label>
            <input type="number" id="mcqty" name="mcqty" min="1" value="1" required>
          </div>
          <div class="line-total-preview" id="line-total-preview" aria-live="polite">
            <span>Line Total:</span>
            <strong id="line-total-value">₹0.00</strong>
          </div>
        </div>

        <div style="display: flex; gap: 0.65rem; flex-wrap: wrap;">
          <button type="submit" name="add" value="1" class="btn btn-primary"<?= $sid <= 0 ? ' aria-describedby="pos-start-hint"' : '' ?>>
            <?= icon('plus', 16) ?><span>Add to Order</span>
          </button>
          <noscript>
            <button type="submit" name="search" value="1" class="btn btn-secondary">Load Medicine Details</button>
          </noscript>
        </div>
        <?php if ($sid <= 0): ?>
          <p id="pos-start-hint" class="field-hint" style="margin-block-start: 0.5rem;">Start a customer order in Step 1 before adding medicines.</p>
        <?php endif; ?>
      </form>
    </section>
  </div>

  <!-- Live Order Cart Preview -->
  <section class="card">
    <div class="card-header">
      <h2 class="card-title">Current Order Summary</h2>
      <?php if ($activeSale): ?>
        <a href="pos2.php?sid=<?= (int)$activeSale['sale_id'] ?>" class="btn btn-primary btn-sm">
          <?= icon('receipt', 16) ?><span>Checkout &amp; Print</span>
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
                  <td class="num">
                    <div class="qty-stepper">
                      <form method="post" action="pos1.php?sid=<?= (int)$activeSale['sale_id'] ?>" style="display:inline;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="sid" value="<?= (int)$activeSale['sale_id'] ?>">
                        <input type="hidden" name="mid" value="<?= (int)$item['med_id'] ?>">
                        <input type="hidden" name="delta" value="-1">
                        <button type="submit" name="step_qty" value="1" class="qty-step-btn" aria-label="Decrease quantity of <?= e($item['med_name']) ?>">&minus;</button>
                      </form>
                      <span><?= (int)$item['sale_qty'] ?></span>
                      <form method="post" action="pos1.php?sid=<?= (int)$activeSale['sale_id'] ?>" style="display:inline;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="sid" value="<?= (int)$activeSale['sale_id'] ?>">
                        <input type="hidden" name="mid" value="<?= (int)$item['med_id'] ?>">
                        <input type="hidden" name="delta" value="1">
                        <button type="submit" name="step_qty" value="1" class="qty-step-btn"<?= (int)$item['stock_left'] <= 0 ? ' disabled' : '' ?> aria-label="Increase quantity of <?= e($item['med_name']) ?>">+</button>
                      </form>
                    </div>
                  </td>
                  <td class="num"><?= e(format_currency($item['med_price'])) ?></td>
                  <td class="num"><strong><?= e(format_currency($item['tot_price'])) ?></strong></td>
                  <td>
                    <button type="button"
                            class="btn btn-sm btn-danger-soft"
                            data-delete-action="pos-delete.php"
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
          <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;">
            <div class="invoice-total-amount"><?= e(format_currency($runningTotal)) ?></div>
            <a href="pos2.php?sid=<?= (int)$activeSale['sale_id'] ?>" class="btn btn-primary">
              <?= icon('check', 16) ?><span>Proceed to Checkout</span>
            </a>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>

<script>
  (function () {
    const sel = document.getElementById('med-select');
    const filterInput = document.getElementById('med-quick-filter');
    const preview = document.getElementById('med-preview');
    const qtyInput = document.getElementById('mcqty');
    const lineTotalEl = document.getElementById('line-total-value');
    if (!sel) return;

    const allOptions = [...sel.options].slice(1).map((opt) => ({
      opt,
      searchText: `${opt.dataset.name || ''} ${opt.dataset.cat || ''} ${opt.dataset.loc || ''} ${opt.dataset.id || ''}`.toLowerCase()
    }));

    const updateLineTotal = () => {
      const opt = sel.options[sel.selectedIndex];
      const price = opt && opt.value ? parseFloat(opt.dataset.price || '0') : 0;
      const qty = Math.max(0, parseInt(qtyInput?.value || '0', 10) || 0);
      if (lineTotalEl) {
        lineTotalEl.textContent = '₹' + (price * qty).toFixed(2);
      }
    };

    const fill = () => {
      const opt = sel.options[sel.selectedIndex];
      const medIdInput = document.getElementById('medid');
      if (!opt || !opt.value) {
        if (medIdInput) medIdInput.value = '';
        if (preview) preview.hidden = true;
        updateLineTotal();
        return;
      }
      if (medIdInput) medIdInput.value = opt.dataset.id || '';
      if (preview) preview.hidden = false;
      document.getElementById('preview-cat').textContent = opt.dataset.cat || '—';
      document.getElementById('preview-loc').textContent = opt.dataset.loc || '—';
      document.getElementById('preview-qty').textContent = `${opt.dataset.qty || '0'} units`;
      document.getElementById('preview-price').textContent = '₹' + (parseFloat(opt.dataset.price || '0')).toFixed(2);
      if (qtyInput) {
        qtyInput.max = opt.dataset.qty || '';
        if (!qtyInput.value || parseInt(qtyInput.value, 10) < 1) qtyInput.value = '1';
      }
      updateLineTotal();
    };

    if (filterInput) {
      filterInput.addEventListener('input', () => {
        const term = filterInput.value.trim().toLowerCase();
        allOptions.forEach(({ opt, searchText }) => {
          opt.hidden = term !== '' && !searchText.includes(term);
        });
      });
    }

    sel.addEventListener('change', fill);
    if (qtyInput) qtyInput.addEventListener('input', updateLineTotal);
    fill();
  })();
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
