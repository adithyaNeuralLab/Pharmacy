<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$auth = require_authenticated($conn);
$isAdmin = $auth['is_admin'];

$error = '';
if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_interaction'])) {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } else {
        $m1 = (int)($_POST['med_id_1'] ?? 0);
        $m2 = (int)($_POST['med_id_2'] ?? 0);
        $severity = $_POST['severity'] ?? 'Moderate';
        $desc = trim($_POST['description'] ?? '');
        if ($m1 <= 0 || $m2 <= 0 || $m1 === $m2 || !in_array($severity, ['Mild', 'Moderate', 'Severe'], true) || $desc === '') {
            $error = 'Select two different medicines, a valid severity, and clinical description.';
        } else {
            $idA = min($m1, $m2);
            $idB = max($m1, $m2);
            $stmt = $conn->prepare(
                'INSERT INTO drug_interactions (med_id_1, med_id_2, severity, description)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE severity = VALUES(severity), description = VALUES(description)'
            );
            $stmt->bind_param('iiss', $idA, $idB, $severity, $desc);
            $stmt->execute();
            $stmt->close();
            $conn->close();
            redirect_with_flash('drug-interactions.php', 'success', 'Drug interaction rule saved.');
        }
    }
}

$meds = [];
$medsById = [];
if ($mRes = $conn->query('SELECT med_id, med_name, category, composition, contraindications, requires_rx FROM meds ORDER BY med_name ASC')) {
    while ($m = $mRes->fetch_assoc()) {
        $meds[] = $m;
        $medsById[(int)$m['med_id']] = $m;
    }
}

$selectedIds = array_values(array_unique(array_filter(array_map('intval', $_POST['check_meds'] ?? $_GET['meds'] ?? []), fn ($id) => isset($medsById[$id]))));
$checked = isset($_POST['run_check']) || !empty($_GET['meds']);
$foundInteractions = $checked ? check_drug_interactions($conn, $selectedIds) : [];

$allRules = [];
$sql = 'SELECT di.*, m1.med_name AS med1_name, m1.composition AS med1_comp,
               m2.med_name AS med2_name, m2.composition AS med2_comp
        FROM drug_interactions di
        INNER JOIN meds m1 ON m1.med_id = di.med_id_1
        INNER JOIN meds m2 ON m2.med_id = di.med_id_2
        ORDER BY FIELD(di.severity, "Severe", "Moderate", "Mild"), m1.med_name ASC';
if ($res = $conn->query($sql)) {
    while ($r = $res->fetch_assoc()) {
        $allRules[] = $r;
    }
}

render_page_start('Drug Interaction Checker', $auth['role'], $auth['label'], 'Verify active compositions, contraindications, and multi-drug interactions before dispensing');
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Check Medicine Combination</h2>
    <span class="field-hint">Select 2 or more medicines to screen</span>
  </div>

  <form method="post" action="drug-interactions.php">
    <?= csrf_field() ?>
    <div class="check-pill-grid">
      <?php foreach ($meds as $m):
        $mid = (int)$m['med_id'];
        $isChecked = in_array($mid, $selectedIds, true);
      ?>
        <label class="check-pill" for="chk-med-<?= $mid ?>">
          <input type="checkbox" id="chk-med-<?= $mid ?>" name="check_meds[]" value="<?= $mid ?>"<?= $isChecked ? ' checked' : '' ?>>
          <span>
            <strong><?= e($m['med_name']) ?></strong>
            <?php if (!empty($m['composition'])): ?>
              <div class="field-hint"><?= e($m['composition']) ?></div>
            <?php endif; ?>
          </span>
        </label>
      <?php endforeach; ?>
    </div>
    <div class="form-actions">
      <button type="submit" name="run_check" value="1" class="btn btn-primary"><?= icon('shield-alert', 16) ?><span>Screen Selected Medicines</span></button>
      <?php if ($checked): ?>
        <a href="drug-interactions.php" class="btn btn-ghost">Reset</a>
      <?php endif; ?>
    </div>
  </form>

  <?php if ($checked): ?>
    <div style="margin-block-start: 1.25rem;">
      <?php if (count($selectedIds) < 2): ?>
        <div class="alert alert-warning" role="status"><span>Select at least 2 medicines to check drug-to-drug interactions.</span></div>
      <?php elseif (empty($foundInteractions)): ?>
        <div class="alert alert-success" role="status"><span>No recorded drug-to-drug interactions found among the <?= count($selectedIds) ?> selected medicines. Review individual contraindications below.</span></div>
      <?php else:
        $hasSevere = false;
        foreach ($foundInteractions as $fi) {
            if ($fi['severity'] === 'Severe') $hasSevere = true;
        }
      ?>
        <div class="clinical-warning-card<?= $hasSevere ? ' is-severe' : '' ?>" role="alert">
          <div class="clinical-warning-title">
            <?= icon('shield-alert', 18) ?>
            <span><?= count($foundInteractions) ?> Potential Interaction<?= count($foundInteractions) === 1 ? '' : 's' ?> Detected</span>
          </div>
          <ul class="clinical-warning-list">
            <?php foreach ($foundInteractions as $fi):
              $sevBadge = $fi['severity'] === 'Severe' ? 'badge-danger' : ($fi['severity'] === 'Moderate' ? 'badge-warning' : 'badge-info');
            ?>
              <li>
                <span class="badge <?= $sevBadge ?>"><?= e($fi['severity']) ?></span>
                <strong><?= e($fi['med1_name']) ?> + <?= e($fi['med2_name']) ?>:</strong>
                <?= e($fi['description']) ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if (!empty($selectedIds)): ?>
        <div class="table-wrapper" tabindex="0" role="region" aria-label="Selected medicines composition and contraindications">
          <table class="data-table">
            <thead>
              <tr>
                <th scope="col">Medicine</th>
                <th scope="col">Active Composition</th>
                <th scope="col">Contraindications &amp; Warnings</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($selectedIds as $id):
                $m = $medsById[$id];
              ?>
                <tr>
                  <td><strong><?= e($m['med_name']) ?></strong></td>
                  <td><?= e($m['composition'] ?: 'Not specified') ?></td>
                  <td><?= e($m['contraindications'] ?: 'No special contraindications recorded') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>

<?php if ($isAdmin): ?>
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Add / Update Interaction Rule</h2>
  </div>
  <form method="post" action="drug-interactions.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="int-m1">Medicine A <span class="req" aria-hidden="true">*</span></label>
        <select id="int-m1" name="med_id_1" required>
          <option value="">Select medicine...</option>
          <?php foreach ($meds as $m): ?>
            <option value="<?= (int)$m['med_id'] ?>"><?= e($m['med_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="int-m2">Medicine B <span class="req" aria-hidden="true">*</span></label>
        <select id="int-m2" name="med_id_2" required>
          <option value="">Select medicine...</option>
          <?php foreach ($meds as $m): ?>
            <option value="<?= (int)$m['med_id'] ?>"><?= e($m['med_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="int-sev">Severity <span class="req" aria-hidden="true">*</span></label>
        <select id="int-sev" name="severity" required>
          <option value="Mild">Mild</option>
          <option value="Moderate" selected>Moderate</option>
          <option value="Severe">Severe</option>
        </select>
      </div>
      <div class="form-field span-full">
        <label for="int-desc">Clinical Guidance / Warning <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="int-desc" name="description" placeholder="Describe interaction mechanism and pharmacist action..." required>
      </div>
    </div>
    <div class="form-actions">
      <button type="submit" name="add_interaction" value="1" class="btn btn-primary"><?= icon('plus', 16) ?><span>Save Rule</span></button>
    </div>
  </form>
</section>
<?php endif; ?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="int-search" placeholder="Filter interaction rules..." aria-label="Filter interaction rules" data-table-filter="interactions-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="interactions-table"><?= count($allRules) ?> rule<?= count($allRules) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="interactions-table" data-export-name="drug-interactions.csv">
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="int-caption">
    <table class="data-table" id="interactions-table" data-sortable>
      <caption id="int-caption" class="visually-hidden">Recorded drug interaction pairs</caption>
      <thead>
        <tr>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="interactions-table" command="--sort" aria-description="Sortable"><span>Medicine Pair</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="interactions-table" command="--sort" aria-description="Sortable"><span>Severity</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="interactions-table" command="--sort" aria-description="Sortable"><span>Clinical Warning</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($allRules)): ?>
          <tr data-empty-row><td colspan="3" class="empty-state">No interaction rules defined yet.</td></tr>
        <?php else: ?>
          <?php foreach ($allRules as $r):
            $sevBadge = $r['severity'] === 'Severe' ? 'badge-danger' : ($r['severity'] === 'Moderate' ? 'badge-warning' : 'badge-info');
          ?>
            <tr>
              <td>
                <strong><?= e($r['med1_name']) ?></strong> + <strong><?= e($r['med2_name']) ?></strong>
                <div class="field-hint"><?= e($r['med1_comp']) ?> / <?= e($r['med2_comp']) ?></div>
              </td>
              <td><span class="badge <?= $sevBadge ?>"><?= e($r['severity']) ?></span></td>
              <td><?= e($r['description']) ?></td>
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
