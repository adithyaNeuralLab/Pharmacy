<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';

require_admin();

$rows = [];
$sql = 'SELECT e.e_id, e.e_fname, e.e_lname, e.bdate, e.e_age, e.e_sex, e.e_type, e.e_jdate, e.e_sal, e.e_phno, e.e_mail, e.e_add, l.e_username
        FROM employee e
        LEFT JOIN emplogin l ON l.e_id = e.e_id
        WHERE e.e_id <> 1
        ORDER BY e.e_id ASC';
$res = $conn->query($sql);
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$headerBtn = '<a href="employee-add.php" class="btn btn-primary btn-sm">' . icon('plus', 16) . '<span>Add Employee</span></a>';
render_page_start('Employees', 'admin', (string)$_SESSION['user'], 'Manage pharmacy staff, roles, compensation, and portal logins', $headerBtn);
?>

<section class="card">
  <div class="table-toolbar">
    <search class="search-box">
      <span class="search-icon"><?= icon('search', 16) ?></span>
      <input type="search" id="employee-search" placeholder="Filter by name, role, phone, or email..." aria-label="Filter employees" data-table-filter="employee-table">
      <kbd class="search-kbd" aria-hidden="true">/</kbd>
    </search>
    <div class="toolbar-meta">
      <span data-row-count="employee-table"><?= count($rows) ?> record<?= count($rows) === 1 ? '' : 's' ?></span>
      <button type="button" class="btn btn-secondary btn-sm" data-export-csv="employee-table" data-export-name="employees.csv" data-export-skip-last>
        <?= icon('download', 15) ?><span>Export CSV</span>
      </button>
    </div>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="employee-caption">
    <table class="data-table" id="employee-table" data-sortable>
      <caption id="employee-caption" class="visually-hidden">Employee directory</caption>
      <thead>
        <tr>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="employee-table" command="--sort" aria-description="Sortable"><span>ID</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="employee-table" command="--sort" aria-description="Sortable"><span>Name</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="employee-table" command="--sort" aria-description="Sortable"><span>Role</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="employee-table" command="--sort" aria-description="Sortable"><span>Age / Sex</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="employee-table" command="--sort" aria-description="Sortable"><span>Joined</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="number"><button type="button" class="sort-btn" commandfor="employee-table" command="--sort" aria-description="Sortable"><span>Salary</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col" data-type="text"><button type="button" class="sort-btn" commandfor="employee-table" command="--sort" aria-description="Sortable"><span>Contact</span><span class="sort-indicator"><?= icon('sort', 14) ?></span></button></th>
          <th scope="col">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr data-empty-row><td colspan="8" class="empty-state">No employees found. <a href="employee-add.php">Add an employee</a>.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td class="num" data-value="<?= (int)$row['e_id'] ?>">#<?= (int)$row['e_id'] ?></td>
              <td>
                <strong><?= e($row['e_fname'] . ' ' . $row['e_lname']) ?></strong>
                <?php if (!empty($row['e_username'])): ?>
                  <div class="field-hint">Login: <code><?= e($row['e_username']) ?></code></div>
                <?php endif; ?>
              </td>
              <td><span class="badge <?= $row['e_type'] === 'Manager' ? 'badge-info' : 'badge-success' ?>"><?= e($row['e_type']) ?></span></td>
              <td class="num" data-value="<?= (int)$row['e_age'] ?>"><?= (int)$row['e_age'] ?> &bull; <?= e($row['e_sex']) ?></td>
              <td class="num"><?= e($row['e_jdate']) ?></td>
              <td class="num" data-value="<?= (float)$row['e_sal'] ?>"><?= e(format_currency($row['e_sal'])) ?></td>
              <td>
                <div class="num"><?= e($row['e_phno']) ?></div>
                <div class="field-hint"><?= e($row['e_mail']) ?></div>
              </td>
              <td>
                <div class="table-actions">
                  <a class="btn btn-sm btn-success-soft" href="employee-update.php?id=<?= (int)$row['e_id'] ?>" aria-label="Edit <?= e($row['e_fname'] . ' ' . $row['e_lname']) ?>">
                    <?= icon('edit', 14) ?><span>Edit</span>
                  </a>
                  <button type="button"
                          class="btn btn-sm btn-danger-soft"
                          data-delete-action="employee-delete.php"
                          data-delete-label="<?= e($row['e_fname'] . ' ' . $row['e_lname']) ?>"
                          data-delete-params="<?= e(json_encode(['id' => (int)$row['e_id']])) ?>"
                          aria-label="Delete <?= e($row['e_fname'] . ' ' . $row['e_lname']) ?>">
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
