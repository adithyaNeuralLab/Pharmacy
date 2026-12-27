<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/analytics_helpers.php';

require_admin();

// Compute 14-day demand forecasts (30/60/90d moving average + weekly seasonality)
$forecastMap = analytics_compute_demand_forecasts($conn, 14);

// Load suppliers and fallback default supplier
$suppliers = [];
$defaultSupId = 0;
if ($sRes = $conn->query('SELECT sup_id, sup_name FROM suppliers ORDER BY sup_id ASC')) {
    while ($s = $sRes->fetch_assoc()) {
        if ($defaultSupId === 0) {
            $defaultSupId = (int)$s['sup_id'];
        }
        $suppliers[(int)$s['sup_id']] = $s['sup_name'];
    }
}

// Compute low-stock medicines and preferred supplier + estimated unit cost
$suggestions = [];
$sql = 'SELECT m.med_id, m.med_name, m.category, m.med_qty, m.min_stock, m.reorder_qty, m.med_price, m.location_rack,
               (SELECT p.sup_id FROM purchase p WHERE p.med_id = m.med_id ORDER BY p.pur_date DESC, p.p_id DESC LIMIT 1) AS last_sup_id,
               (SELECT ROUND(p.p_cost / NULLIF(p.p_qty, 0), 2) FROM purchase p WHERE p.med_id = m.med_id ORDER BY p.pur_date DESC, p.p_id DESC LIMIT 1) AS last_unit_cost
        FROM meds m
        WHERE m.med_qty <= m.min_stock
        ORDER BY (m.min_stock - m.med_qty) DESC, m.med_qty ASC';
if ($res = $conn->query($sql)) {
    while ($r = $res->fetch_assoc()) {
        $supId = (int)($r['last_sup_id'] ?: $defaultSupId);
        $unitCost = $r['last_unit_cost'] !== null ? (float)$r['last_unit_cost'] : round((float)$r['med_price'] * 0.65, 2);
        $fc = $forecastMap[(int)$r['med_id']] ?? ['forecast_14d' => 0, 'forecast_daily' => 0.0, 'seasonality_factor' => 1.0, 'days_remaining' => null, 'suggested_reorder' => 0];
        $forecast14d = (int)$fc['forecast_14d'];
        $suggestedQty = max((int)$r['reorder_qty'], ((int)$r['min_stock'] * 2) - (int)$r['med_qty'], (int)$fc['suggested_reorder']);
        $r['sup_id'] = $supId;
        $r['sup_name'] = $suppliers[$supId] ?? 'No Supplier';
        $r['unit_cost'] = $unitCost;
        $r['forecast_14d'] = $forecast14d;
        $r['forecast_daily'] = (float)$fc['forecast_daily'];
        $r['seasonality_factor'] = (float)$fc['seasonality_factor'];
        $r['days_remaining'] = $fc['days_remaining'];
        $r['suggested_qty'] = $suggestedQty;
        $r['est_total'] = round($unitCost * $suggestedQty, 2);
        $suggestions[] = $r;
    }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['create_single_po'])) {
        $medId = (int)($_POST['med_id'] ?? 0);
        $supId = (int)($_POST['sup_id'] ?? 0);
        $qty = max(1, (int)($_POST['qty'] ?? 0));
        $unitCost = max(0.0, (float)($_POST['unit_cost'] ?? 0));

        if ($medId <= 0 || $supId <= 0) {
            $error = 'A valid medicine and supplier are required to create a Purchase Order.';
        } else {
            $conn->begin_transaction();
            try {
                $today = date('Y-m-d');
                $expected = date('Y-m-d', strtotime('+5 days'));
                $totalCost = round($qty * $unitCost, 2);
                $note = 'Auto-generated from Reorder Suggestions';
                $createdBy = (string)$_SESSION['user'];

                $stmtPo = $conn->prepare(
                    "INSERT INTO purchase_orders (sup_id, order_date, expected_date, status, total_cost, notes, created_by)
                     VALUES (?, ?, ?, 'Draft', ?, ?, ?)"
                );
                $stmtPo->bind_param('issdss', $supId, $today, $expected, $totalCost, $note, $createdBy);
                $stmtPo->execute();
                $poId = (int)$conn->insert_id;
                $stmtPo->close();

                $stmtItem = $conn->prepare(
                    'INSERT INTO purchase_order_items (po_id, med_id, ordered_qty, unit_cost) VALUES (?, ?, ?, ?)'
                );
                $stmtItem->bind_param('iiid', $poId, $medId, $qty, $unitCost);
                $stmtItem->execute();
                $stmtItem->close();

                $conn->commit();
                $conn->close();
                redirect_with_flash('po-view.php?id=' . $poId, 'success', 'Draft Purchase Order #' . $poId . ' created.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Could not generate Purchase Order.';
            }
        }
    } elseif (isset($_POST['create_all_pos'])) {
        if (empty($suggestions) || $defaultSupId === 0) {
            $error = 'No reorder suggestions or suppliers available.';
        } else {
            $grouped = [];
            foreach ($suggestions as $s) {
                if ((int)$s['sup_id'] <= 0) {
                    continue;
                }
                $grouped[(int)$s['sup_id']][] = $s;
            }
            $conn->begin_transaction();
            try {
                $createdCount = 0;
                $today = date('Y-m-d');
                $expected = date('Y-m-d', strtotime('+5 days'));
                $note = 'Bulk auto-generated from Reorder Suggestions';
                $createdBy = (string)$_SESSION['user'];

                foreach ($grouped as $supId => $items) {
                    $totalCost = 0.0;
                    foreach ($items as $it) {
                        $totalCost += $it['est_total'];
                    }
                    $stmtPo = $conn->prepare(
                        "INSERT INTO purchase_orders (sup_id, order_date, expected_date, status, total_cost, notes, created_by)
                         VALUES (?, ?, ?, 'Draft', ?, ?, ?)"
                    );
                    $stmtPo->bind_param('issdss', $supId, $today, $expected, $totalCost, $note, $createdBy);
                    $stmtPo->execute();
                    $poId = (int)$conn->insert_id;
                    $stmtPo->close();

                    $stmtItem = $conn->prepare(
                        'INSERT INTO purchase_order_items (po_id, med_id, ordered_qty, unit_cost) VALUES (?, ?, ?, ?)'
                    );
                    foreach ($items as $it) {
                        $mId = (int)$it['med_id'];
                        $q = (int)$it['suggested_qty'];
                        $uc = (float)$it['unit_cost'];
                        $stmtItem->bind_param('iiid', $poId, $mId, $q, $uc);
                        $stmtItem->execute();
                    }
                    $stmtItem->close();
                    $createdCount++;
                }
                $conn->commit();
                $conn->close();
                redirect_with_flash('purchase-orders.php', 'success', 'Generated ' . $createdCount . ' Draft Purchase Order(s) grouped by supplier.');
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Could not generate bulk Purchase Orders.';
            }
        }
    }
}

$totalEstCost = array_reduce($suggestions, fn ($c, $i) => $c + $i['est_total'], 0.0);

$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;"><a href="purchase-orders.php" class="btn btn-secondary btn-sm">' . icon('package', 16) . '<span>Purchase Orders</span></a></div>';
render_page_start('Automatic Reorder Suggestions', 'admin', (string)$_SESSION['user'], 'Medicines at or below minimum stock thresholds with smart PO generation', $headerBtn);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="kpi-grid" aria-label="Reorder summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Items Needing Reorder</div>
      <div class="kpi-value"><?= count($suggestions) ?></div>
      <div class="kpi-sub">At or below min stock level</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('alert', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Estimated Restock Cost</div>
      <div class="kpi-value"><?= e(format_currency($totalEstCost)) ?></div>
      <div class="kpi-sub">Based on latest supplier cost</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('chart', 22) ?></span>
  </div>
</section>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="reorder-search" placeholder="Filter suggestions by medicine or supplier..." aria-label="Filter reorder suggestions" data-table-filter="reorder-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="reorder-table"><?= count($suggestions) ?> suggestion<?= count($suggestions) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="reorder-table" data-export-name="reorder-suggestions.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
      <?php if (!empty($suggestions) && $defaultSupId > 0): ?>
        <form method="post" action="reorder-suggestions.php" style="display:inline;">
          <?= csrf_field() ?>
          <button type="submit" name="create_all_pos" value="1" class="btn btn-primary btn-sm">
            <?= icon('sparkles', 15) ?><span>Generate All Draft POs</span>
          </button>
        </form>
      <?php endif; ?>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="reorder-caption">
    <table class="data-table" id="reorder-table" data-sortable>
      <caption id="reorder-caption" class="visually-hidden">Automatic reorder suggestions</caption>
      <thead>
        <tr>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="reorder-table" command="--sort" aria-description="Sortable"><span>Medicine</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="reorder-table" command="--sort" aria-description="Sortable"><span>Current / Min</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="reorder-table" command="--sort" aria-description="Sortable"><span>Forecast need for next 14 days</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="reorder-table" command="--sort" aria-description="Sortable"><span>Preferred Supplier</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="reorder-table" command="--sort" aria-description="Sortable"><span>Suggested Qty</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="reorder-table" command="--sort" aria-description="Sortable"><span>Est. Total</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($suggestions)): ?>
          <tr data-empty-row><td colspan="7" class="empty-state">All medicines are above their minimum stock thresholds.</td></tr>
        <?php else: ?>
          <?php foreach ($suggestions as $row):
            $cur = (int)$row['med_qty'];
            $min = (int)$row['min_stock'];
          ?>
            <tr>
              <td>
                <strong><?= e($row['med_name']) ?></strong>
                <div class="field-hint"><?= e($row['category']) ?> &bull; <?= e($row['location_rack']) ?></div>
              </td>
              <td class="num" data-value="<?= $cur ?>">
                <span class="badge <?= $cur <= 0 ? 'badge-danger' : 'badge-warning' ?>"><?= $cur ?> / <?= $min ?></span>
              </td>
              <td class="num" data-value="<?= (int)$row['forecast_14d'] ?>">
                <strong><?= (int)$row['forecast_14d'] ?></strong> units
                <div class="field-hint">
                  <?= e(number_format((float)$row['forecast_daily'], 2)) ?>/day (&times;<?= e(number_format((float)$row['seasonality_factor'], 2)) ?>)
                  <?php if ($row['days_remaining'] !== null): ?>&bull; ~<?= e(number_format((float)$row['days_remaining'], 0)) ?>d left<?php endif; ?>
                </div>
              </td>
              <td><?= e($row['sup_name']) ?></td>
              <td class="num" data-value="<?= (int)$row['suggested_qty'] ?>"><strong><?= (int)$row['suggested_qty'] ?></strong> units</td>
              <td class="num" data-value="<?= (float)$row['est_total'] ?>"><?= e(format_currency($row['est_total'])) ?></td>
              <td>
                <form method="post" action="reorder-suggestions.php" style="display:inline;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="med_id" value="<?= (int)$row['med_id'] ?>">
                  <input type="hidden" name="sup_id" value="<?= (int)$row['sup_id'] ?>">
                  <input type="hidden" name="qty" value="<?= (int)$row['suggested_qty'] ?>">
                  <input type="hidden" name="unit_cost" value="<?= e($row['unit_cost']) ?>">
                  <button type="submit" name="create_single_po" value="1" class="btn btn-sm btn-primary"<?= (int)$row['sup_id'] <= 0 ? ' disabled' : '' ?>>
                    <?= icon('plus', 14) ?><span>Create PO</span>
                  </button>
                </form>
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
