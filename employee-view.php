<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

// Admin one-time temporary password reset flow (forces change on next login)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_temp_password'])) {
    if (!verify_csrf()) {
        redirect_with_flash('employee-view.php', 'error', 'Security check failed. Please try again.');
    }
    $targetId = (int)($_POST['emp_id'] ?? 0);
    if ($targetId <= 1) {
        redirect_with_flash('employee-view.php', 'error', 'Invalid employee selected for password reset.');
    }

    $stmtCheck = $conn->prepare(
        'SELECT e.e_fname, e.e_lname, l.e_username
         FROM employee e
         INNER JOIN emplogin l ON l.e_id = e.e_id
         WHERE e.e_id = ? LIMIT 1'
    );
    $stmtCheck->bind_param('i', $targetId);
    $stmtCheck->execute();
    $empInfo = $stmtCheck->get_result()->fetch_assoc();
    $stmtCheck->close();

    if (!$empInfo) {
        $conn->close();
        redirect_with_flash('employee-view.php', 'error', 'Employee #' . $targetId . ' does not have a portal login account.');
    }

    $tempPwd = generate_temp_password(12);
    $tempHash = password_hash($tempPwd, PASSWORD_DEFAULT);
    $stmtUpd = $conn->prepare('UPDATE emplogin SET e_pass = ?, must_change_password = 1, session_token = NULL WHERE e_id = ?');
    $stmtUpd->bind_param('si', $tempHash, $targetId);
    if ($stmtUpd->execute()) {
        $stmtUpd->close();
        audit_log(
            'password_reset_issued',
            'employee',
            (string)$targetId,
            null,
            ['username' => $empInfo['e_username'], 'must_change_password' => 1],
            $conn
        );
        $_SESSION['one_time_temp_password'] = [
            'employee' => trim($empInfo['e_fname'] . ' ' . $empInfo['e_lname']),
            'username' => $empInfo['e_username'],
            'temp_password' => $tempPwd,
        ];
        $conn->close();
        header('Location: employee-view.php');
        exit();
    }
    $stmtUpd->close();
    $conn->close();
    redirect_with_flash('employee-view.php', 'error', 'Could not reset password for employee #' . $targetId . '.');
}

$oneTimeReset = null;
if (!empty($_SESSION['one_time_temp_password'])) {
    $oneTimeReset = $_SESSION['one_time_temp_password'];
    unset($_SESSION['one_time_temp_password']);
}

$rows = [];
$sql = 'SELECT e.e_id, e.e_fname, e.e_lname, e.bdate, e.e_age, e.e_sex, e.e_type, e.e_jdate, e.e_sal, e.e_phno, e.e_mail, e.e_add, l.e_username, l.must_change_password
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

<?php if ($oneTimeReset): ?>
  <div class="alert alert-warning" role="status" style="margin-block-end: 1.25rem;">
    <span>
      <strong>One-Time Temporary Password Issued</strong> for <?= e($oneTimeReset['employee']) ?> (<code><?= e($oneTimeReset['username']) ?></code>):
      <code style="font-size: 1rem; padding: 0.15rem 0.45rem; background: var(--bg-surface); border-radius: 4px;"><?= e($oneTimeReset['temp_password']) ?></code>
      &mdash; Shown once only. The user will be forced to change it on next sign-in.
    </span>
  </div>
<?php endif; ?>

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
                  <div class="field-hint">
                    Login: <code><?= e($row['e_username']) ?></code>
                    <?php if (!empty($row['must_change_password'])): ?>
                      <span class="badge badge-warning">Reset Pending</span>
                    <?php endif; ?>
                  </div>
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
                  <?php if (!empty($row['e_username'])): ?>
                    <form method="post" action="employee-view.php" style="display:inline;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="emp_id" value="<?= (int)$row['e_id'] ?>">
                      <button type="submit" name="reset_temp_password" value="1" class="btn btn-sm btn-secondary" title="Generate one-time temporary password (forces change on next login)">
                        <?= icon('lock', 14) ?><span>Reset Pwd</span>
                      </button>
                    </form>
                  <?php endif; ?>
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
