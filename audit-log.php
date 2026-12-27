<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/analytics_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);

$filterUser = trim((string)($_GET['user'] ?? ''));
$filterAction = trim((string)($_GET['action'] ?? ''));
$filterEntity = trim((string)($_GET['entity'] ?? ''));
$startDate = trim((string)($_GET['start'] ?? ''));
$endDate = trim((string)($_GET['end'] ?? ''));
$searchQ = trim((string)($_GET['q'] ?? ''));
$exportMode = trim((string)($_GET['export'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

$error = '';
if ($startDate !== '' && !valid_iso_date($startDate)) {
    $error = 'Invalid start date format (expected YYYY-MM-DD).';
    $startDate = '';
}
if ($endDate !== '' && !valid_iso_date($endDate)) {
    $error = 'Invalid end date format (expected YYYY-MM-DD).';
    $endDate = '';
}
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    $error = 'Start date cannot be later than end date.';
}

// Build dynamic WHERE clause safely using prepared statement parameters
$where = [];
$types = '';
$params = [];

if ($filterUser === 'guest') {
    $where[] = 'a.user_id IS NULL';
} elseif ($filterUser !== '' && ctype_digit($filterUser)) {
    $where[] = 'a.user_id = ?';
    $types .= 'i';
    $params[] = (int)$filterUser;
}

if ($filterAction !== '') {
    $where[] = 'a.action = ?';
    $types .= 's';
    $params[] = $filterAction;
}

if ($filterEntity !== '') {
    $where[] = 'a.entity_type = ?';
    $types .= 's';
    $params[] = $filterEntity;
}

if ($startDate !== '' && $error === '') {
    $where[] = 'a.created_at >= ?';
    $types .= 's';
    $params[] = $startDate . ' 00:00:00';
}

if ($endDate !== '' && $error === '') {
    $where[] = 'a.created_at <= ?';
    $types .= 's';
    $params[] = $endDate . ' 23:59:59';
}

if ($searchQ !== '') {
    $like = '%' . $searchQ . '%';
    $where[] = '(a.action LIKE ? OR a.entity_type LIKE ? OR COALESCE(a.entity_id, \'\') LIKE ? OR a.ip LIKE ? OR COALESCE(a.user_agent, \'\') LIKE ?)';
    $types .= 'sssss';
    array_push($params, $like, $like, $like, $like, $like);
}

$whereSql = empty($where) ? '' : ('WHERE ' . implode(' AND ', $where));

// Server-side CSV export (formula-injection safe)
if ($exportMode === 'csv' && $error === '') {
    $csvSql = "SELECT a.id, a.created_at, a.user_id, CONCAT(e.e_fname, ' ', e.e_lname) AS user_name,
                      a.role, a.action, a.entity_type, a.entity_id, a.old_value, a.new_value, a.ip, a.user_agent
               FROM audit_log a
               LEFT JOIN employee e ON e.e_id = a.user_id
               $whereSql
               ORDER BY a.id DESC
               LIMIT 5000";
    $stmtCsv = $conn->prepare($csvSql);
    if ($stmtCsv) {
        if ($types !== '') {
            $stmtCsv->bind_param($types, ...$params);
        }
        $stmtCsv->execute();
        $resCsv = $stmtCsv->get_result();

        header('Content-Type: text/csv; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="audit-log-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'wb');
        if ($out !== false) {
            fputcsv($out, ['ID', 'Timestamp', 'User ID', 'User Name', 'Role', 'Action', 'Entity Type', 'Entity ID', 'Old Value (JSON)', 'New Value (JSON)', 'IP Address', 'User Agent']);
            while ($r = $resCsv->fetch_assoc()) {
                $row = [
                    $r['id'],
                    $r['created_at'],
                    $r['user_id'] !== null ? (string)$r['user_id'] : 'Guest',
                    $r['user_name'] ?: ($r['role'] === 'guest' ? 'Guest' : ('User #' . $r['user_id'])),
                    $r['role'],
                    $r['action'],
                    $r['entity_type'],
                    $r['entity_id'] ?? '',
                    $r['old_value'] ?? '',
                    $r['new_value'] ?? '',
                    $r['ip'],
                    $r['user_agent'],
                ];
                fputcsv($out, array_map('csv_safe_cell', $row));
            }
            fclose($out);
        }
        $stmtCsv->close();
    }
    $conn->close();
    exit();
}

// Total count for pagination
$totalRows = 0;
$stmtCnt = $conn->prepare("SELECT COUNT(*) AS c FROM audit_log a $whereSql");
if ($stmtCnt) {
    if ($types !== '') {
        $stmtCnt->bind_param($types, ...$params);
    }
    $stmtCnt->execute();
    $totalRows = (int)($stmtCnt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmtCnt->close();
}

$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// Fetch paginated audit rows
$rows = [];
$dataSql = "SELECT a.id, a.user_id, CONCAT(e.e_fname, ' ', e.e_lname) AS user_name,
                   a.role, a.action, a.entity_type, a.entity_id, a.old_value, a.new_value,
                   a.ip, a.user_agent, a.created_at
            FROM audit_log a
            LEFT JOIN employee e ON e.e_id = a.user_id
            $whereSql
            ORDER BY a.id DESC
            LIMIT ? OFFSET ?";
$stmtData = $conn->prepare($dataSql);
if ($stmtData) {
    $pageTypes = $types . 'ii';
    $pageParams = array_merge($params, [$perPage, $offset]);
    $stmtData->bind_param($pageTypes, ...$pageParams);
    $stmtData->execute();
    $resData = $stmtData->get_result();
    while ($r = $resData->fetch_assoc()) {
        $rows[] = $r;
    }
    $stmtData->close();
}

// Filter dropdown options
$usersList = [];
if ($uRes = $conn->query('SELECT e_id, e_fname, e_lname, e_type FROM employee ORDER BY e_id ASC')) {
    while ($u = $uRes->fetch_assoc()) {
        $usersList[] = $u;
    }
}
$actionsList = [];
if ($aRes = $conn->query('SELECT DISTINCT action FROM audit_log ORDER BY action ASC')) {
    while ($a = $aRes->fetch_assoc()) {
        $actionsList[] = $a['action'];
    }
}
$entitiesList = [];
if ($eRes = $conn->query('SELECT DISTINCT entity_type FROM audit_log ORDER BY entity_type ASC')) {
    while ($eRow = $eRes->fetch_assoc()) {
        $entitiesList[] = $eRow['entity_type'];
    }
}

function build_audit_query(array $overrides = []): string
{
    $base = [
        'user' => $_GET['user'] ?? '',
        'action' => $_GET['action'] ?? '',
        'entity' => $_GET['entity'] ?? '',
        'start' => $_GET['start'] ?? '',
        'end' => $_GET['end'] ?? '',
        'q' => $_GET['q'] ?? '',
        'page' => $_GET['page'] ?? '',
    ];
    $merged = array_merge($base, $overrides);
    $filtered = array_filter($merged, fn ($v) => $v !== '' && $v !== null);
    return 'audit-log.php' . (empty($filtered) ? '' : ('?' . http_build_query($filtered)));
}

function format_diff_val($val): string
{
    if ($val === null) {
        return 'null';
    }
    if (is_bool($val)) {
        return $val ? 'true' : 'false';
    }
    if (is_array($val)) {
        return (string)json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return (string)$val;
}

$csvHref = build_audit_query(['export' => 'csv', 'page' => '']);
$headerBtn = '<a href="' . e($csvHref) . '" class="btn btn-primary btn-sm">' . icon('download', 15) . '<span>Export CSV</span></a>';
render_page_start('Audit Trail', 'admin', (string)$_SESSION['user'], 'Immutable log of logins, inventory/price changes, POS bills, returns, POs, prescriptions, and security events', $headerBtn);
?>

<?php if ($error !== ''): ?>
  <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
<?php endif; ?>

<section class="card" style="margin-block-end: 1.25rem;">
  <form method="get" action="audit-log.php" class="form-grid" style="align-items: end;">
    <div class="form-field">
      <label for="f-user">User</label>
      <select id="f-user" name="user">
        <option value="">All Users</option>
        <option value="guest"<?= $filterUser === 'guest' ? ' selected' : '' ?>>Guest / Unauthenticated</option>
        <?php foreach ($usersList as $u): ?>
          <option value="<?= (int)$u['e_id'] ?>"<?= $filterUser === (string)$u['e_id'] ? ' selected' : '' ?>>
            #<?= (int)$u['e_id'] ?> &bull; <?= e($u['e_fname'] . ' ' . $u['e_lname']) ?> (<?= e($u['e_type']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-field">
      <label for="f-action">Action</label>
      <select id="f-action" name="action">
        <option value="">All Actions</option>
        <?php foreach ($actionsList as $act): ?>
          <option value="<?= e($act) ?>"<?= $filterAction === $act ? ' selected' : '' ?>><?= e($act) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-field">
      <label for="f-entity">Entity</label>
      <select id="f-entity" name="entity">
        <option value="">All Entities</option>
        <?php foreach ($entitiesList as $ent): ?>
          <option value="<?= e($ent) ?>"<?= $filterEntity === $ent ? ' selected' : '' ?>><?= e($ent) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-field">
      <label for="f-start">From Date</label>
      <input type="date" id="f-start" name="start" value="<?= e($startDate) ?>">
    </div>

    <div class="form-field">
      <label for="f-end">To Date</label>
      <input type="date" id="f-end" name="end" value="<?= e($endDate) ?>">
    </div>

    <div class="form-field">
      <label for="f-q">Keyword / Entity ID / IP</label>
      <input type="search" id="f-q" name="q" value="<?= e($searchQ) ?>" placeholder="Search action, ID, IP...">
    </div>

    <div class="form-field span-full" style="flex-direction: row; gap: 0.55rem; flex-wrap: wrap; align-items: center;">
      <button type="submit" class="btn btn-primary btn-sm"><?= icon('search', 15) ?><span>Apply Filters</span></button>
      <a href="audit-log.php" class="btn btn-secondary btn-sm">Reset</a>
      <?= render_date_range_presets('audit-log.php', array_filter(['user' => $filterUser, 'action' => $filterAction, 'entity' => $filterEntity, 'q' => $searchQ], fn ($v) => $v !== ''), $startDate, $endDate) ?>
    </div>
  </form>
</section>

<section class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Audit Events (<?= number_format($totalRows) ?>)</h2>
      <p class="page-subtitle">Page <?= $page ?> of <?= $totalPages ?> &bull; Showing <?= count($rows) ?> event<?= count($rows) === 1 ? '' : 's' ?></p>
    </div>
    <span class="badge badge-info">Admin Only</span>
  </div>

  <div class="table-wrapper" tabindex="0" role="region" aria-label="Audit trail table">
    <table class="data-table" id="audit-log-table">
      <thead>
        <tr>
          <th scope="col">ID</th>
          <th scope="col">Timestamp</th>
          <th scope="col">Actor</th>
          <th scope="col">Action</th>
          <th scope="col">Entity</th>
          <th scope="col">IP Address</th>
          <th scope="col">Diff</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr><td colspan="7" class="empty-state">No audit events matched your filters.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row):
            $act = (string)$row['action'];
            $badge = 'badge-neutral';
            if (strpos($act, 'fail') !== false || strpos($act, 'delete') !== false || strpos($act, 'reject') !== false || strpos($act, 'revoked') !== false) {
                $badge = 'badge-danger';
            } elseif (strpos($act, 'create') !== false || strpos($act, 'success') !== false || strpos($act, 'finalize') !== false || strpos($act, 'verify') !== false || strpos($act, 'enabled') !== false) {
                $badge = 'badge-success';
            } elseif (strpos($act, 'update') !== false || strpos($act, 'change') !== false || strpos($act, 'adjust') !== false || strpos($act, 'reset') !== false || strpos($act, 'timeout') !== false) {
                $badge = 'badge-warning';
            }
            $oldDecoded = $row['old_value'] !== null ? json_decode((string)$row['old_value'], true) : null;
            $newDecoded = $row['new_value'] !== null ? json_decode((string)$row['new_value'], true) : null;
            $hasDiff = ($row['old_value'] !== null || $row['new_value'] !== null);
            $diffRowId = 'audit-diff-' . (int)$row['id'];
          ?>
            <tr>
              <td class="num">#<?= (int)$row['id'] ?></td>
              <td class="num"><?= e($row['created_at']) ?></td>
              <td>
                <strong><?= e($row['user_name'] ?: ($row['user_id'] !== null ? ('User #' . $row['user_id']) : 'Guest')) ?></strong>
                <div class="field-hint"><?= e(ucfirst((string)$row['role'])) ?></div>
              </td>
              <td><span class="badge <?= $badge ?>"><?= e($act) ?></span></td>
              <td>
                <code><?= e($row['entity_type']) ?></code>
                <?php if ($row['entity_id'] !== null && $row['entity_id'] !== ''): ?>
                  <span class="field-hint">#<?= e($row['entity_id']) ?></span>
                <?php endif; ?>
              </td>
              <td class="num">
                <code><?= e($row['ip'] ?: '—') ?></code>
              </td>
              <td>
                <?php if ($hasDiff): ?>
                  <button type="button"
                          class="btn btn-sm btn-secondary"
                          data-audit-toggle="<?= e($diffRowId) ?>"
                          aria-expanded="false"
                          aria-controls="<?= e($diffRowId) ?>">
                    <span>View Diff</span>
                  </button>
                <?php else: ?>
                  <span class="field-hint">—</span>
                <?php endif; ?>
              </td>
            </tr>
            <?php if ($hasDiff): ?>
              <tr id="<?= e($diffRowId) ?>" class="audit-diff-row" hidden>
                <td colspan="7">
                  <div class="audit-diff-panel">
                    <?php if (is_array($oldDecoded) || is_array($newDecoded)):
                      $oldArr = is_array($oldDecoded) ? $oldDecoded : [];
                      $newArr = is_array($newDecoded) ? $newDecoded : [];
                      $allKeys = array_values(array_unique(array_merge(array_keys($oldArr), array_keys($newArr))));
                    ?>
                      <div class="table-wrapper" style="margin-block-end: 0.75rem;">
                        <table class="data-table compact-table">
                          <thead>
                            <tr>
                              <th scope="col">Field</th>
                              <th scope="col">Old Value</th>
                              <th scope="col">New Value</th>
                            </tr>
                          </thead>
                          <tbody>
                            <?php foreach ($allKeys as $k):
                              $ov = array_key_exists($k, $oldArr) ? format_diff_val($oldArr[$k]) : '—';
                              $nv = array_key_exists($k, $newArr) ? format_diff_val($newArr[$k]) : '—';
                              $changed = $ov !== $nv;
                            ?>
                              <tr<?= $changed ? ' class="audit-diff-changed"' : '' ?>>
                                <td><code><?= e((string)$k) ?></code></td>
                                <td class="audit-diff-old"><?= e($ov) ?></td>
                                <td class="audit-diff-new"><?= e($nv) ?></td>
                              </tr>
                            <?php endforeach; ?>
                          </tbody>
                        </table>
                      </div>
                    <?php endif; ?>

                    <div class="audit-json-grid">
                      <div>
                        <small class="field-hint">Old JSON</small>
                        <pre class="audit-json-pre"><?= e($row['old_value'] !== null ? (json_encode($oldDecoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: (string)$row['old_value']) : 'null') ?></pre>
                      </div>
                      <div>
                        <small class="field-hint">New JSON</small>
                        <pre class="audit-json-pre"><?= e($row['new_value'] !== null ? (json_encode($newDecoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: (string)$row['new_value']) : 'null') ?></pre>
                      </div>
                    </div>
                    <?php if (!empty($row['user_agent'])): ?>
                      <div class="field-hint" style="margin-block-start: 0.5rem;">User-Agent: <?= e($row['user_agent']) ?></div>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endif; ?>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($totalPages > 1): ?>
    <nav class="pagination-bar" aria-label="Audit log pagination">
      <a class="btn btn-sm btn-secondary<?= $page <= 1 ? ' is-disabled' : '' ?>"
         href="<?= $page > 1 ? e(build_audit_query(['page' => $page - 1])) : '#' ?>"
         <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>&larr; Previous</a>
      <span class="field-hint">Page <?= $page ?> of <?= $totalPages ?></span>
      <a class="btn btn-sm btn-secondary<?= $page >= $totalPages ? ' is-disabled' : '' ?>"
         href="<?= $page < $totalPages ? e(build_audit_query(['page' => $page + 1])) : '#' ?>"
         <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Next &rarr;</a>
    </nav>
  <?php endif; ?>
</section>

<script>
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-audit-toggle]');
    if (!btn) return;
    const targetId = btn.getAttribute('data-audit-toggle');
    const row = targetId ? document.getElementById(targetId) : null;
    if (!row) return;
    const isHidden = row.hidden;
    row.hidden = !isHidden;
    btn.setAttribute('aria-expanded', isHidden ? 'true' : 'false');
    const span = btn.querySelector('span');
    if (span) span.textContent = isHidden ? 'Hide Diff' : 'View Diff';
  });
</script>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
