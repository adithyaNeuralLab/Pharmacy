<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$auth = require_authenticated($conn);
ensure_pharmacy_upgrade_schema($conn);
$isAdmin = $auth['is_admin'];
$posTarget = $isAdmin ? 'pos1.php' : 'pharm-pos1.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['add_rx'])) {
        $cid = (int)($_POST['c_id'] ?? 0);
        $doctorId = (int)($_POST['doctor_id'] ?? 0);
        $doctorIdParam = null;
        $doctor = trim($_POST['doctor_name'] ?? '');
        $doctorReg = trim($_POST['doctor_reg_no'] ?? '');

        if ($doctorId > 0) {
            $stmtD = $conn->prepare('SELECT doctor_id, name, registration_no FROM doctors WHERE doctor_id = ? LIMIT 1');
            if ($stmtD) {
                $stmtD->bind_param('i', $doctorId);
                $stmtD->execute();
                if ($dRow = $stmtD->get_result()->fetch_assoc()) {
                    $doctorIdParam = (int)$dRow['doctor_id'];
                    if ($doctor === '') {
                        $doctor = (string)$dRow['name'];
                    }
                    if ($doctorReg === '') {
                        $doctorReg = (string)$dRow['registration_no'];
                    }
                }
                $stmtD->close();
            }
        }

        $doctorRegParam = $doctorReg !== '' ? mb_substr($doctorReg, 0, 60) : null;
        $rxDate = trim($_POST['rx_date'] ?? date('Y-m-d'));
        $notes = trim($_POST['notes'] ?? '');

        if ($cid <= 0 || $doctor === '' || !valid_iso_date($rxDate)) {
            $error = 'Please select a customer, doctor name (or directory doctor), and a valid prescription date.';
        } else {
            try {
                $filePath = save_prescription_upload($_FILES['rx_file'] ?? []);
                $stmt = $conn->prepare(
                    "INSERT INTO prescriptions (c_id, doctor_id, doctor_name, doctor_reg_no, rx_date, notes, file_path, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending')"
                );
                $stmt->bind_param('iisssss', $cid, $doctorIdParam, $doctor, $doctorRegParam, $rxDate, $notes, $filePath);
                $stmt->execute();
                $newId = (int)$conn->insert_id;
                $stmt->close();
                $conn->close();
                redirect_with_flash('prescriptions.php', 'success', 'Prescription #' . $newId . ' uploaded and queued for verification.');
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    } elseif (isset($_POST['rx_action'])) {
        $rxId = (int)($_POST['rx_id'] ?? 0);
        $action = $_POST['rx_action'];
        if ($rxId > 0 && in_array($action, ['Verified', 'Rejected'], true)) {
            $verifier = $auth['label'];
            $stmt = $conn->prepare(
                "UPDATE prescriptions SET status = ?, verified_by = ?, verified_at = NOW() WHERE rx_id = ? AND status = 'Pending'"
            );
            $stmt->bind_param('ssi', $action, $verifier, $rxId);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected > 0) {
                $auditAct = $action === 'Verified' ? 'rx_verify' : 'rx_reject';
                audit_log($auditAct, 'prescription', (string)$rxId, ['status' => 'Pending'], ['status' => $action, 'verified_by' => $verifier], $conn);
                $conn->close();
                redirect_with_flash('prescriptions.php', 'success', 'Prescription #' . $rxId . ' marked as ' . $action . '.');
            }
            $conn->close();
            redirect_with_flash('prescriptions.php', 'warning', 'Prescription #' . $rxId . ' is no longer pending.');
        }
    }
}

$customers = [];
if ($cRes = $conn->query('SELECT c_id, c_fname, c_lname, c_phno FROM customer ORDER BY c_fname ASC, c_lname ASC')) {
    while ($c = $cRes->fetch_assoc()) {
        $customers[] = $c;
    }
}

$doctorsList = [];
if ($dRes = $conn->query('SELECT doctor_id, name, specialization, registration_no, clinic FROM doctors ORDER BY name ASC')) {
    while ($d = $dRes->fetch_assoc()) {
        $doctorsList[] = $d;
    }
}

$rows = [];
$sql = "SELECT p.*, CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno
        FROM prescriptions p
        LEFT JOIN customer c ON c.c_id = p.c_id
        ORDER BY p.rx_id DESC";
if ($res = $conn->query($sql)) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$pendingCnt = 0;
$verifiedCnt = 0;
$dispensedCnt = 0;
foreach ($rows as $r) {
    if ($r['status'] === 'Pending') $pendingCnt++;
    elseif ($r['status'] === 'Verified') $verifiedCnt++;
    elseif ($r['status'] === 'Dispensed') $dispensedCnt++;
}

render_page_start('Digital Prescriptions', $auth['role'], $auth['label'], 'Upload, verify, and link patient prescriptions directly to POS billing');
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="kpi-grid" aria-label="Prescription summary">
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Pending Verification</div>
      <div class="kpi-value"><?= $pendingCnt ?></div>
      <div class="kpi-sub">Awaiting pharmacist review</div>
    </div>
    <span class="kpi-icon is-warning"><?= icon('clock', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Verified &amp; Ready</div>
      <div class="kpi-value"><?= $verifiedCnt ?></div>
      <div class="kpi-sub">Ready for POS dispensing</div>
    </div>
    <span class="kpi-icon"><?= icon('clipboard-check', 22) ?></span>
  </div>
  <div class="kpi-card">
    <div>
      <div class="kpi-label">Dispensed</div>
      <div class="kpi-value"><?= $dispensedCnt ?></div>
      <div class="kpi-sub">Completed orders linked</div>
    </div>
    <span class="kpi-icon is-info"><?= icon('check', 22) ?></span>
  </div>
</section>

<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Upload Digital Prescription</h2>
  </div>
  <form method="post" action="prescriptions.php" enctype="multipart/form-data" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="rx-cust">Patient / Customer <span class="req" aria-hidden="true">*</span></label>
        <select id="rx-cust" name="c_id" required>
          <option value="">Select customer...</option>
          <?php foreach ($customers as $c): ?>
            <option value="<?= (int)$c['c_id'] ?>"><?= e($c['c_fname'] . ' ' . $c['c_lname']) ?> (<?= e($c['c_phno']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="rx-doc-filter">Directory Doctor (Searchable)</label>
        <input type="search" id="rx-doc-filter" placeholder="Type doctor name, reg. no., or clinic..." autocomplete="off" style="margin-block-end: 0.4rem;">
        <select id="rx-doc-id" name="doctor_id">
          <option value="">External / Enter manually below...</option>
          <?php foreach ($doctorsList as $doc): ?>
            <option value="<?= (int)$doc['doctor_id'] ?>"
                    data-name="<?= e($doc['name']) ?>"
                    data-reg="<?= e($doc['registration_no']) ?>"
                    data-search="<?= e(strtolower($doc['name'] . ' ' . $doc['registration_no'] . ' ' . $doc['specialization'] . ' ' . $doc['clinic'])) ?>">
              <?= e($doc['name']) ?> &bull; <?= e($doc['registration_no']) ?><?= !empty($doc['specialization']) ? (' (' . e($doc['specialization']) . ')') : '' ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="rx-doc">Prescribing Doctor Name <span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="rx-doc" name="doctor_name" placeholder="e.g., Dr. Vikram Bhat" required>
      </div>
      <div class="form-field">
        <label for="rx-doc-reg">Doctor Registration No.</label>
        <input type="text" id="rx-doc-reg" name="doctor_reg_no" maxlength="60" placeholder="e.g., KMC-48210 (required for H1/X/NDPS)">
      </div>
      <div class="form-field">
        <label for="rx-date">Prescription Date <span class="req" aria-hidden="true">*</span></label>
        <input type="date" id="rx-date" name="rx_date" value="<?= e(date('Y-m-d')) ?>" required>
      </div>
      <div class="form-field">
        <label for="rx-file">Scan / Photo (JPG, PNG, WEBP, PDF)</label>
        <input type="file" id="rx-file" name="rx_file" accept=".jpg,.jpeg,.png,.webp,.pdf">
      </div>
      <div class="form-field span-full">
        <label for="rx-notes">Prescribed Medicines &amp; Dosage Notes</label>
        <textarea id="rx-notes" name="notes" rows="2" placeholder="e.g., Amoxicillin 250mg TID x 5 days..."></textarea>
      </div>
    </div>
    <div class="form-actions">
      <button type="submit" name="add_rx" value="1" class="btn btn-primary"><?= icon('plus', 16) ?><span>Save Prescription</span></button>
    </div>
  </form>
</section>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="rx-search" placeholder="Filter by Rx ID, patient, doctor, or notes..." aria-label="Filter prescriptions" data-table-filter="rx-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="filter-chips" data-filter-group="rx-table" role="group" aria-label="Filter prescriptions by status">
      <button type="button" class="chip-btn" data-filter-value="all" aria-pressed="true">All</button>
      <button type="button" class="chip-btn" data-filter-value="pending" aria-pressed="false">Pending</button>
      <button type="button" class="chip-btn" data-filter-value="verified" aria-pressed="false">Verified</button>
      <button type="button" class="chip-btn" data-filter-value="dispensed" aria-pressed="false">Dispensed</button>
      <button type="button" class="chip-btn" data-filter-value="rejected" aria-pressed="false">Rejected</button>
    </div>
    <div class="toolbar-meta">
      <span data-row-count="rx-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="rx-table" data-export-name="prescriptions.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="rx-caption">
    <table class="data-table" id="rx-table" data-sortable>
      <caption id="rx-caption" class="visually-hidden">Digital prescriptions</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="rx-table" command="--sort" aria-description="Sortable"><span>Rx #</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="rx-table" command="--sort" aria-description="Sortable"><span>Patient</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="rx-table" command="--sort" aria-description="Sortable"><span>Doctor &amp; Notes</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="rx-table" command="--sort" aria-description="Sortable"><span>Rx Date</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="rx-table" command="--sort" aria-description="Sortable"><span>Status</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="6" class="empty-state">No prescriptions uploaded yet.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $r):
            $st = $r['status'];
            $badge = $st === 'Dispensed' ? 'badge-success' : ($st === 'Verified' ? 'badge-info' : ($st === 'Rejected' ? 'badge-danger' : 'badge-warning'));
          ?>
            <tr data-status="<?= e(strtolower($st)) ?>">
              <td class="num" data-value="<?= (int)$r['rx_id'] ?>"><strong>Rx #<?= (int)$r['rx_id'] ?></strong></td>
              <td>
                <strong><?= e($r['customer_name'] ?: ('Customer #' . $r['c_id'])) ?></strong>
                <div class="field-hint num"><?= e($r['c_phno'] ?? '') ?></div>
              </td>
              <td>
                <strong><?= e($r['doctor_name']) ?></strong>
                <?php if (!empty($r['doctor_reg_no'])): ?>
                  <span class="badge badge-neutral">Reg: <?= e($r['doctor_reg_no']) ?></span>
                <?php endif; ?>
                <?php if (!empty($r['notes'])): ?>
                  <div class="field-hint"><?= e($r['notes']) ?></div>
                <?php endif; ?>
                <?php if (!empty($r['file_path'])): ?>
                  <div class="field-hint"><a href="prescription-file.php?id=<?= (int)$r['rx_id'] ?>" target="_blank" rel="noopener">View Attachment</a></div>
                <?php endif; ?>
              </td>
              <td class="num"><?= e($r['rx_date']) ?></td>
              <td>
                <span class="badge <?= $badge ?>"><?= e($st) ?></span>
                <?php if (!empty($r['verified_by'])): ?>
                  <div class="field-hint">By <?= e($r['verified_by']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <div class="table-actions">
                  <?php if ($st === 'Pending'): ?>
                    <form method="post" action="prescriptions.php" style="display:inline;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="rx_id" value="<?= (int)$r['rx_id'] ?>">
                      <button type="submit" name="rx_action" value="Verified" class="btn btn-sm btn-success-soft"><?= icon('check', 14) ?><span>Verify</span></button>
                    </form>
                    <form method="post" action="prescriptions.php" style="display:inline;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="rx_id" value="<?= (int)$r['rx_id'] ?>">
                      <button type="submit" name="rx_action" value="Rejected" class="btn btn-sm btn-danger-soft">Reject</button>
                    </form>
                  <?php elseif ($st === 'Verified'): ?>
                    <a href="<?= e($posTarget) ?>?rx_id=<?= (int)$r['rx_id'] ?>&cid=<?= (int)$r['c_id'] ?>" class="btn btn-sm btn-primary">
                      <?= icon('cart', 14) ?><span>Dispense in POS</span>
                    </a>
                  <?php elseif ($st === 'Dispensed' && !empty($r['sale_id'])): ?>
                    <a href="<?= $isAdmin ? 'pos2.php' : 'pharm-pos2.php' ?>?sid=<?= (int)$r['sale_id'] ?>" class="btn btn-sm btn-secondary">Sale #<?= (int)$r['sale_id'] ?></a>
                  <?php else: ?>
                    <span class="field-hint">—</span>
                  <?php endif; ?>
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
?>
<script>
  (function () {
    const filterEl = document.getElementById('rx-doc-filter');
    const selectEl = document.getElementById('rx-doc-id');
    const nameEl = document.getElementById('rx-doc');
    const regEl = document.getElementById('rx-doc-reg');
    if (!selectEl) return;

    const docOpts = [...selectEl.options].slice(1);
    if (filterEl) {
      filterEl.addEventListener('input', () => {
        const term = filterEl.value.trim().toLowerCase();
        docOpts.forEach((opt) => {
          opt.hidden = term !== '' && !(opt.dataset.search || '').includes(term);
        });
      });
    }

    selectEl.addEventListener('change', () => {
      const opt = selectEl.options[selectEl.selectedIndex];
      if (!opt || !opt.value) return;
      if (nameEl) nameEl.value = opt.dataset.name || '';
      if (regEl) regEl.value = opt.dataset.reg || '';
    });
  })();
</script>
<?php
require_once __DIR__ . '/includes/footer.php';
?>
