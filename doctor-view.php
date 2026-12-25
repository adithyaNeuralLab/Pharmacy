<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$rows = [];
$sql = 'SELECT d.*,
               (SELECT COUNT(*) FROM prescriptions p WHERE p.doctor_id = d.doctor_id) AS rx_count
        FROM doctors d
        ORDER BY d.name ASC';
if ($res = $conn->query($sql)) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$headerBtn = '<div style="display:flex;gap:0.5rem;flex-wrap:wrap;">'
    . '<a href="doctor-report.php" class="btn btn-secondary btn-sm">' . icon('chart', 15) . '<span>Doctor Sales Report</span></a>'
    . '<a href="doctor-add.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Doctor</span></a>'
    . '</div>';
render_page_start('Doctors Directory', 'admin', (string)$_SESSION['user'], 'Manage prescribing doctors, registration numbers, clinics, and optional referral commissions', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="doctor-search" placeholder="Filter by name, specialization, reg. no., phone, or clinic..." aria-label="Filter doctors" data-table-filter="doctor-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="doctor-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="doctor-table" data-export-name="doctors.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="doctor-caption">
    <table class="data-table" id="doctor-table" data-sortable>
      <caption id="doctor-caption" class="visually-hidden">Prescribing doctors directory</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="doctor-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="doctor-table" command="--sort" aria-description="Sortable"><span>Doctor &amp; Specialization</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="doctor-table" command="--sort" aria-description="Sortable"><span>Reg. No.</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="doctor-table" command="--sort" aria-description="Sortable"><span>Clinic &amp; Phone</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="doctor-table" command="--sort" aria-description="Sortable"><span>Commission %</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="doctor-table" command="--sort" aria-description="Sortable"><span>Linked Rx</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="7" class="empty-state">No doctors registered yet. <a href="doctor-add.php">Add your first doctor</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['doctor_id'] ?>">#<?= (int)$row['doctor_id'] ?></td>
              <td>
                <strong><?= e($row['name']) ?></strong>
                <?php if (!empty($row['specialization'])): ?>
                  <div class="field-hint"><?= e($row['specialization']) ?></div>
                <?php endif; ?>
              </td>
              <td><code><?= e($row['registration_no']) ?></code></td>
              <td>
                <div><?= e($row['clinic'] ?: '—') ?></div>
                <?php if (!empty($row['phone'])): ?>
                  <div class="field-hint num"><?= e($row['phone']) ?></div>
                <?php endif; ?>
              </td>
              <td class="num" data-value="<?= (float)$row['commission_percent'] ?>"><?= e(number_format((float)$row['commission_percent'], 2)) ?>%</td>
              <td class="num" data-value="<?= (int)$row['rx_count'] ?>"><span class="badge badge-info"><?= (int)$row['rx_count'] ?></span></td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-success-soft" href="doctor-update.php?id=<?= (int)$row['doctor_id'] ?>">
                    <?= icon('edit', 14) ?><span>Edit</span>
                  </a>
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="doctor-delete.php"
                          data-delete-label="<?= e($row['name']) ?>"
                          data-delete-params="<?= e(json_encode(['id' => (int)$row['doctor_id']])) ?>">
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
