<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$rows = [];
$res = $conn->query(
    'SELECT c.c_id, c.c_fname, c.c_lname, c.c_age, c.c_sex, c.blood_group, c.known_allergies, c.chronic_conditions,
            c.c_phno, c.c_mail, c.loyalty_points, c.credit_limit, c.family_id, fg.family_name,
            (SELECT COUNT(*) FROM customer_allergies ca WHERE ca.c_id = c.c_id) AS allergy_count
     FROM customer c
     LEFT JOIN family_groups fg ON fg.family_id = c.family_id
     ORDER BY c.c_id ASC'
);
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$headerBtn = '<a href="customer-khata.php" class="btn btn-secondary btn-sm">' . icon('receipt', 15) . '<span>Credit Khata</span></a> '
    . '<a href="refills.php" class="btn btn-secondary btn-sm">' . icon('repeat', 15) . '<span>Refills Due</span></a> '
    . '<a href="customer-add.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Customer</span></a>';
render_page_start('Customers', 'admin', (string)$_SESSION['user'], 'Manage registered pharmacy customers and contact details', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="customer-search" placeholder="Filter customers by ID, name, phone, or email..." aria-label="Filter customers" data-table-filter="customer-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="customer-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="customer-table" data-export-name="customers.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="customer-caption">
    <table class="data-table" id="customer-table" data-sortable>
      <caption id="customer-caption" class="visually-hidden">Customer list</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="customer-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="customer-table" command="--sort" aria-description="Sortable"><span>Customer Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="customer-table" command="--sort" aria-description="Sortable"><span>Age / Blood</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="customer-table" command="--sort" aria-description="Sortable"><span>Clinical Alerts</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="customer-table" command="--sort" aria-description="Sortable"><span>Phone &amp; Email</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="customer-table" command="--sort" aria-description="Sortable"><span>Loyalty</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="7" class="empty-state">No customers registered yet. <a href="customer-add.php">Add a customer</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $pts = (int)($row['loyalty_points'] ?? 0);
            $tier = loyalty_tier($pts);
            $alCount = (int)($row['allergy_count'] ?? 0);
          ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['c_id'] ?>">#<?= (int)$row['c_id'] ?></td>
              <td>
                <strong><?= e($row['c_fname'] . ' ' . $row['c_lname']) ?></strong>
                <?php if (!empty($row['family_name'])): ?>
                  <span class="badge badge-info"><?= e($row['family_name']) ?></span>
                <?php endif; ?>
                <div class="field-hint"><?= e($row['c_sex']) ?><?= (float)($row['credit_limit'] ?? 0) > 0 ? (' &bull; Khata Limit: ' . e(format_currency((float)$row['credit_limit']))) : '' ?></div>
              </td>
              <td class="num" data-value="<?= (int)$row['c_age'] ?>">
                <?= (int)$row['c_age'] ?> yrs
                <?php if (!empty($row['blood_group'])): ?>
                  <span class="badge badge-danger"><?= e($row['blood_group']) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($alCount > 0 || !empty($row['known_allergies'])): ?>
                  <span class="badge badge-danger"><?= $alCount > 0 ? ($alCount . ' Allerg' . ($alCount === 1 ? 'y' : 'ies')) : 'Allergy Alert' ?></span>
                <?php else: ?>
                  <span class="badge badge-neutral">No Known Allergies</span>
                <?php endif; ?>
                <?php if (!empty($row['chronic_conditions'])): ?>
                  <div class="field-hint"><?= e($row['chronic_conditions']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <div class="num"><?= e($row['c_phno']) ?></div>
                <div class="field-hint"><?= e($row['c_mail']) ?></div>
              </td>
              <td class="num" data-value="<?= $pts ?>"><a href="loyalty.php" class="badge <?= e($tier['class']) ?>" style="text-decoration:none;"><?= e($tier['label']) ?> &bull; <?= $pts ?> pts</a></td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-secondary" href="customer-khata.php?cid=<?= (int)$row['c_id'] ?>" title="Customer Credit Khata Ledger">
                    <?= icon('receipt', 14) ?><span>Khata</span>
                  </a>
                  <a class="btn btn-sm btn-secondary" href="patient-history.php?cid=<?= (int)$row['c_id'] ?>" title="Medication History & Repeat Order">
                    <?= icon('history', 14) ?><span>History</span>
                  </a>
                  <a class="btn btn-sm btn-success-soft" href="customer-update.php?id=<?= (int)$row['c_id'] ?>" aria-label="Edit <?= e($row['c_fname'] . ' ' . $row['c_lname']) ?>">
                    <?= icon('edit', 14) ?><span>Edit</span>
                  </a>
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="customer-delete.php"
                          data-delete-label="<?= e($row['c_fname'] . ' ' . $row['c_lname']) ?>"
                          data-delete-params="<?= e(json_encode(['id' => (int)$row['c_id']])) ?>"
                          aria-label="Delete <?= e($row['c_fname'] . ' ' . $row['c_lname']) ?>">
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
