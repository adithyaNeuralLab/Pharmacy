<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_pharmacist();
ensure_pharmacy_upgrade_schema($conn);
$ename = get_pharmacist_name($conn);

$searchTerm = trim($_POST['valuetosearch'] ?? $_GET['q'] ?? '');
$rows = [];

if ($searchTerm !== '') {
    $like = '%' . $searchTerm . '%';
    $stmt = $conn->prepare(
        "SELECT c.c_id, c.c_fname, c.c_lname, c.c_phno, c.blood_group, c.known_allergies,
                (SELECT COUNT(*) FROM customer_allergies ca WHERE ca.c_id = c.c_id) AS allergy_count
         FROM customer c
         WHERE CONCAT_WS(' ', c.c_id, c.c_fname, c.c_lname, c.c_phno, COALESCE(c.blood_group, ''), COALESCE(c.known_allergies, '')) LIKE ?
         ORDER BY c.c_id ASC"
    );
    $stmt->bind_param('s', $like);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
    $stmt->close();
} else {
    $res = $conn->query(
        'SELECT c.c_id, c.c_fname, c.c_lname, c.c_phno, c.blood_group, c.known_allergies,
                (SELECT COUNT(*) FROM customer_allergies ca WHERE ca.c_id = c.c_id) AS allergy_count
         FROM customer c ORDER BY c.c_id ASC'
    );
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }
}

$headerBtn = '<a href="pharm-customer.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Customer</span></a>';
render_page_start('Customer Directory', 'pharmacist', $ename, 'Look up registered customers for quick POS checkout', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search style="flex: 1 1 320px; max-inline-size: 560px;">
      <form method="post" action="pharm-customer-view.php" style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
        <div class="search-box" style="flex: 1 1 220px;">
          <span class="search-icon"><?= icon('search', 16) ?></span>
          <input type="search" id="pharm-cust-search" name="valuetosearch" value="<?= e($searchTerm) ?>" placeholder="Search by ID, name, or phone..." aria-label="Search customers" data-table-filter="pharm-cust-table">
          <kbd class="search-kbd" aria-hidden="true">/</kbd>
        </div>
        <button type="submit" name="search" value="1" class="btn btn-primary">Search</button>
        <?php if ($searchTerm !== ''): ?>
          <a href="pharm-customer-view.php" class="btn btn-secondary">Reset</a>
        <?php endif; ?>
      </form>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="pharm-cust-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="pharm-cust-caption">
    <table class="data-table" id="pharm-cust-table" data-sortable>
      <caption id="pharm-cust-caption" class="visually-hidden">Pharmacist customer directory</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="pharm-cust-table" command="--sort" aria-description="Sortable"><span>Customer ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-cust-table" command="--sort" aria-description="Sortable"><span>First Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-cust-table" command="--sort" aria-description="Sortable"><span>Last Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="pharm-cust-table" command="--sort" aria-description="Sortable"><span>Phone Number</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Clinical Profile</th>
          <th scope="col">History</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="6" class="empty-state">No matching customers found.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $alCount = (int)($row['allergy_count'] ?? 0);
          ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['c_id'] ?>">#<?= (int)$row['c_id'] ?></td>
              <td><strong><?= e($row['c_fname']) ?></strong></td>
              <td><?= e($row['c_lname']) ?></td>
              <td class="num"><?= e($row['c_phno']) ?></td>
              <td>
                <?php if (!empty($row['blood_group'])): ?>
                  <span class="badge badge-danger"><?= e($row['blood_group']) ?></span>
                <?php endif; ?>
                <?php if ($alCount > 0 || !empty($row['known_allergies'])): ?>
                  <span class="badge badge-warning"><?= $alCount > 0 ? ($alCount . ' Allerg' . ($alCount === 1 ? 'y' : 'ies')) : 'Allergy' ?></span>
                <?php else: ?>
                  <span class="field-hint">No allergies</span>
                <?php endif; ?>
              </td>
              <td>
                <a class="btn btn-sm btn-secondary" href="patient-history.php?cid=<?= (int)$row['c_id'] ?>">
                  <?= icon('history', 14) ?><span>History</span>
                </a>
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
