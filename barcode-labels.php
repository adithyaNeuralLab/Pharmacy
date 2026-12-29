<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/stock_helpers.php';

$actor = require_authenticated($conn);
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$pharmacyName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');

// Load medicines + active batches as printable label items
$catalogItems = [];
$sql = "SELECT m.med_id, m.med_name, m.mrp, m.med_price, m.barcode, m.location_rack,
               COALESCE(m.storage_category, 'Room Temp') AS storage_category,
               b.batch_id, b.batch_no, b.exp_date, b.batch_qty
        FROM meds m
        LEFT JOIN med_batches b ON b.med_id = m.med_id AND b.batch_qty > 0
        ORDER BY m.med_name ASC, b.exp_date ASC";
if ($res = $conn->query($sql)) {
    while ($r = $res->fetch_assoc()) {
        $key = (int)$r['med_id'] . ':' . (int)($r['batch_id'] ?? 0);
        $catalogItems[$key] = $r;
    }
}

$labelSize = trim((string)($_POST['label_size'] ?? $_GET['size'] ?? 'a4_3x8'));
if (!in_array($labelSize, ['38x25mm', '50x25mm', 'a4_3x8'], true)) {
    $labelSize = 'a4_3x8';
}

$selectedKeys = [];
$copiesMap = [];
$labelsToPrint = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate_labels'])) {
    if (verify_csrf()) {
        $sel = is_array($_POST['selected'] ?? null) ? $_POST['selected'] : [];
        $copies = is_array($_POST['copies'] ?? null) ? $_POST['copies'] : [];
        foreach ($sel as $k) {
            $kStr = (string)$k;
            if (!isset($catalogItems[$kStr])) {
                continue;
            }
            $selectedKeys[$kStr] = true;
            $cnt = max(1, min(48, (int)($copies[$kStr] ?? 1)));
            $copiesMap[$kStr] = $cnt;
            for ($i = 0; $i < $cnt; $i++) {
                $labelsToPrint[] = $catalogItems[$kStr];
            }
        }
    }
} else {
    // Default quick preview: first 3 items (1 copy each) so print sheet is immediately previewable
    $previewSlice = array_slice($catalogItems, 0, 3, true);
    foreach ($previewSlice as $k => $item) {
        $selectedKeys[$k] = true;
        $copiesMap[$k] = 1;
        $labelsToPrint[] = $item;
    }
}

$sizeClassMap = [
    '38x25mm' => 'label-sheet-38x25',
    '50x25mm' => 'label-sheet-50x25',
    'a4_3x8' => 'label-sheet-a4-3x8',
];
$sheetClass = $sizeClassMap[$labelSize] ?? 'label-sheet-a4-3x8';

$headerActions = '<button type="button" class="btn btn-primary btn-sm no-print" data-print-page>' . icon('printer', 15) . '<span>Print Labels</span></button>';
render_page_start(
    'Barcode & Shelf Labels',
    $actor['role'],
    $actor['label'],
    'Generate printable EAN-13 pure-SVG barcode and shelf-label sheets (38×25mm, 50×25mm, A4 3×8)',
    $headerActions
);
?>

<div class="stack-lg">
  <section class="card no-print">
    <div class="card-header">
      <div>
        <h2 class="card-title">Configure Printable Label Sheet</h2>
        <p class="card-subtitle">Select medicines/batches, set label copies, choose sheet format, and click Generate or Print.</p>
      </div>
    </div>

    <form method="post" action="barcode-labels.php">
      <?= csrf_field() ?>
      <div class="form-grid" style="margin-block-end: 1rem; align-items: end;">
        <div class="form-field">
          <label for="label_size">Label Sheet Format</label>
          <select id="label_size" name="label_size">
            <option value="a4_3x8"<?= $labelSize === 'a4_3x8' ? ' selected' : '' ?>>A4 Sheet — 3 &times; 8 Grid (24 labels / page)</option>
            <option value="38x25mm"<?= $labelSize === '38x25mm' ? ' selected' : '' ?>>Thermal Roll — 38 &times; 25 mm (Compact)</option>
            <option value="50x25mm"<?= $labelSize === '50x25mm' ? ' selected' : '' ?>>Thermal Roll — 50 &times; 25 mm (Standard)</option>
          </select>
        </div>
        <div class="form-field">
          <search class="search-box">
            <span class="search-icon"><?= icon('search', 16) ?></span>
            <input type="search" placeholder="Filter medicines or batches..." data-table-filter="label-picker-table" aria-label="Filter label picker">
          </search>
        </div>
        <div class="form-field">
          <button type="submit" name="generate_labels" value="1" class="btn btn-primary">
            <?= icon('scan', 16) ?><span>Generate Label Preview</span>
          </button>
        </div>
      </div>

      <div class="table-wrapper" tabindex="0" style="max-block-size: 360px;">
        <table class="data-table" id="label-picker-table">
          <thead>
            <tr>
              <th scope="col" style="inline-size:48px;">Print</th>
              <th scope="col">Medicine</th>
              <th scope="col">Batch &amp; Expiry</th>
              <th scope="col">MRP</th>
              <th scope="col">EAN-13 Code</th>
              <th scope="col" style="inline-size:110px;">Copies</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($catalogItems as $k => $it):
              $checked = isset($selectedKeys[$k]);
              $mrp = (float)($it['mrp'] ?? 0) > 0 ? (float)$it['mrp'] : (float)$it['med_price'];
              $ean = normalize_ean13_code((string)($it['barcode'] ?? ''), (int)$it['med_id']);
            ?>
              <tr>
                <td>
                  <input type="checkbox" name="selected[]" value="<?= e($k) ?>"<?= $checked ? ' checked' : '' ?> aria-label="Select <?= e($it['med_name']) ?>" style="inline-size:18px;block-size:18px;">
                </td>
                <td>
                  <strong><?= e($it['med_name']) ?></strong>
                  <?= storage_category_badge_html((string)$it['storage_category']) ?>
                  <div class="field-hint">Rack: <?= e($it['location_rack']) ?></div>
                </td>
                <td>
                  <code><?= e($it['batch_no'] ?: 'General') ?></code>
                  <?php if (!empty($it['exp_date'])): ?><div class="field-hint">Exp: <?= e($it['exp_date']) ?></div><?php endif; ?>
                </td>
                <td class="num"><?= e(format_currency($mrp)) ?></td>
                <td><code><?= e($ean) ?></code></td>
                <td>
                  <input type="number" name="copies[<?= e($k) ?>]" min="1" max="48" value="<?= (int)($copiesMap[$k] ?? 1) ?>" style="min-block-size:34px;padding:0.25rem 0.5rem;">
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </form>
  </section>

  <!-- Printable Label Sheet Preview -->
  <section class="card label-sheet-card">
    <div class="card-header no-print">
      <div>
        <h2 class="card-title">Label Sheet Preview (<?= count($labelsToPrint) ?> label<?= count($labelsToPrint) === 1 ? '' : 's' ?>)</h2>
        <p class="card-subtitle">Format: <strong><?= e($labelSize) ?></strong> &bull; Pure-SVG ISO/IEC 15420 EAN-13 vector barcodes.</p>
      </div>
      <button type="button" class="btn btn-primary btn-sm" data-print-page>
        <?= icon('printer', 15) ?><span>Print Sheet</span>
      </button>
    </div>

    <?php if (empty($labelsToPrint)): ?>
      <p class="empty-state">Select at least one medicine/batch above and click Generate Label Preview.</p>
    <?php else: ?>
      <div class="barcode-label-sheet <?= e($sheetClass) ?>">
        <?php foreach ($labelsToPrint as $lb):
          $mrp = (float)($lb['mrp'] ?? 0) > 0 ? (float)$lb['mrp'] : (float)$lb['med_price'];
          $svg = generate_ean13_svg((string)($lb['barcode'] ?? ''), (int)$lb['med_id']);
        ?>
          <article class="shelf-label">
            <div class="shelf-label-head">
              <span class="shelf-label-store"><?= e(mb_substr($pharmacyName, 0, 26)) ?></span>
              <strong class="shelf-label-mrp">MRP <?= e(format_currency($mrp)) ?></strong>
            </div>
            <div class="shelf-label-name"><?= e($lb['med_name']) ?></div>
            <div class="shelf-label-meta">
              <span>B: <?= e($lb['batch_no'] ?: 'N/A') ?></span>
              <span>Exp: <?= e(!empty($lb['exp_date']) ? date('m/y', strtotime((string)$lb['exp_date'])) : '—') ?></span>
              <?php if (($lb['storage_category'] ?? '') === 'Cold Chain'): ?><span>2–8°C</span><?php endif; ?>
            </div>
            <div class="shelf-label-barcode"><?= $svg ?></div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
