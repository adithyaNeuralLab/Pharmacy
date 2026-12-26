<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';

$actor = require_authenticated($conn);
$role = (string)$actor['role'];
$userId = (int)$actor['user_id'];
$isAdmin = (bool)$actor['is_admin'];

ensure_pharmacy_upgrade_schema($conn);
$catalog = notification_alert_types($role);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Security check failed. Please try again.';
    } elseif (isset($_POST['save_preferences'])) {
        $oldPrefs = get_user_notification_preferences($conn, $role, $userId);
        $inAppPosted = is_array($_POST['in_app'] ?? null) ? $_POST['in_app'] : [];
        $emailPosted = is_array($_POST['email'] ?? null) ? $_POST['email'] : [];

        $newPrefs = [];
        foreach ($catalog as $type => $_meta) {
            $newPrefs[$type] = [
                'in_app' => isset($inAppPosted[$type]),
                'email' => isset($emailPosted[$type]),
            ];
        }

        try {
            save_user_notification_preferences($conn, $role, $userId, $newPrefs);
            audit_log('notification_prefs_update', 'notification_preferences', $role . ':' . $userId, $oldPrefs, $newPrefs, $conn);
            $conn->close();
            redirect_with_flash('notification-preferences.php', 'success', 'Notification preferences saved.');
        } catch (Throwable $e) {
            $error = 'Unable to save notification preferences. Please try again.';
        }
    } elseif (isset($_POST['mark_all_read'])) {
        $marked = mark_all_notifications_read($conn, $role, $userId);
        $conn->close();
        redirect_with_flash('notification-preferences.php', 'success', 'Marked ' . $marked . ' notification' . ($marked === 1 ? '' : 's') . ' as read.');
    } elseif (isset($_POST['mark_read'])) {
        $nid = (int)($_POST['notif_id'] ?? 0);
        mark_notification_read($conn, $nid, $role, $userId);
        $conn->close();
        redirect_with_flash('notification-preferences.php', 'success', 'Notification marked as read.');
    }
}

$prefs = get_user_notification_preferences($conn, $role, $userId);
$filterStatus = trim((string)($_GET['status'] ?? 'all'));
$filterType = trim((string)($_GET['type'] ?? ''));
$unreadOnly = ($filterStatus === 'unread');
$notifications = fetch_user_notifications($conn, $role, $userId, 50, $unreadOnly, $filterType);
$unreadCount = count_unread_notifications($conn, $role, $userId);

$headerActions = '';
if ($isAdmin) {
    $headerActions = '<a href="settings.php" class="btn btn-secondary btn-sm">' . icon('mail', 15) . '<span>Email &amp; SMTP Settings</span></a>';
}

render_page_start(
    'Notifications & Preferences',
    $role,
    $actor['label'],
    'Choose which alerts appear in-app or in daily digest emails, and review all recent notifications',
    $headerActions
);
?>

<div class="stack-lg">
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
  <?php endif; ?>

  <!-- Alert Preferences Matrix -->
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Notification Delivery Preferences</h2>
        <p class="card-subtitle">Control which scheduled alert categories appear in your topbar bell / dashboard and daily email digest.</p>
      </div>
      <span class="badge badge-info"><?= e(ucfirst($role)) ?></span>
    </div>

    <form method="post" action="notification-preferences.php">
      <?= csrf_field() ?>
      <div class="table-wrapper" tabindex="0" role="region" aria-label="Notification preferences table">
        <table class="data-table" style="min-inline-size: 560px;">
          <thead>
            <tr>
              <th scope="col">Alert Category</th>
              <th scope="col">Description</th>
              <th scope="col" style="text-align:center;">In-App Alerts</th>
              <th scope="col" style="text-align:center;">Email Digest</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($catalog as $type => $meta):
              $cur = $prefs[$type] ?? ['in_app' => true, 'email' => true];
            ?>
              <tr>
                <td>
                  <span class="badge <?= e($meta['badge']) ?>"><?= e(notification_type_label($type)) ?></span>
                  <div style="margin-block-start:0.2rem;"><strong><?= e($meta['label']) ?></strong></div>
                </td>
                <td class="field-hint" style="font-size:0.86rem;"><?= e($meta['description']) ?></td>
                <td style="text-align:center;">
                  <label class="checkbox-inline" style="justify-content:center;min-block-size:32px;">
                    <input type="checkbox" name="in_app[<?= e($type) ?>]" value="1"<?= !empty($cur['in_app']) ? ' checked' : '' ?> aria-label="In-app <?= e($meta['label']) ?>">
                  </label>
                </td>
                <td style="text-align:center;">
                  <label class="checkbox-inline" style="justify-content:center;min-block-size:32px;">
                    <input type="checkbox" name="email[<?= e($type) ?>]" value="1"<?= !empty($cur['email']) ? ' checked' : '' ?> aria-label="Email <?= e($meta['label']) ?>">
                  </label>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="form-actions">
        <button type="submit" name="save_preferences" value="1" class="btn btn-primary">
          <?= icon('check', 16) ?><span>Save Preferences</span>
        </button>
      </div>
    </form>
  </section>

  <!-- Notification Center Inbox -->
  <section class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Notification Inbox (<?= $unreadCount ?> unread)</h2>
        <p class="card-subtitle">Recent alerts visible to your account based on your active In-App preferences.</p>
      </div>
      <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
        <form method="get" action="notification-preferences.php" style="display:flex;gap:0.4rem;flex-wrap:wrap;align-items:center;">
          <select name="status" aria-label="Filter by read status" style="min-block-size:36px;padding:0.25rem 0.6rem;inline-size:auto;">
            <option value="all"<?= $filterStatus === 'all' ? ' selected' : '' ?>>All Alerts</option>
            <option value="unread"<?= $filterStatus === 'unread' ? ' selected' : '' ?>>Unread Only</option>
          </select>
          <select name="type" aria-label="Filter by alert type" style="min-block-size:36px;padding:0.25rem 0.6rem;inline-size:auto;">
            <option value="">All Categories</option>
            <?php foreach ($catalog as $tKey => $tMeta): ?>
              <option value="<?= e($tKey) ?>"<?= $filterType === $tKey ? ' selected' : '' ?>><?= e(notification_type_label($tKey)) ?></option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
        </form>
        <?php if ($unreadCount > 0): ?>
          <form method="post" action="notification-preferences.php" style="display:inline;">
            <?= csrf_field() ?>
            <button type="submit" name="mark_all_read" value="1" class="btn btn-primary btn-sm">
              <?= icon('check', 14) ?><span>Mark All Read</span>
            </button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <?php if (empty($notifications)): ?>
      <p class="empty-state">No notifications match the current filter.</p>
    <?php else: ?>
      <div class="alerts-widget-list">
        <?php foreach ($notifications as $n):
          $isUnread = ((int)$n['is_read'] === 0);
        ?>
          <article class="alerts-widget-item<?= $isUnread ? ' is-unread' : '' ?>">
            <div style="min-inline-size:0;flex:1;">
              <div style="display:flex;align-items:center;gap:0.45rem;flex-wrap:wrap;margin-block-end:0.25rem;">
                <span class="badge <?= e(notification_type_badge_class((string)$n['type'])) ?>"><?= e(notification_type_label((string)$n['type'])) ?></span>
                <?php if ($isUnread): ?><span class="badge badge-info">Unread</span><?php endif; ?>
                <span class="field-hint"><?= e(substr((string)$n['created_at'], 0, 16)) ?></span>
              </div>
              <strong style="display:block;"><?= e($n['title']) ?></strong>
              <p class="field-hint" style="margin:0.2rem 0 0;font-size:0.86rem;"><?= e($n['message']) ?></p>
            </div>
            <div style="display:flex;align-items:center;gap:0.45rem;flex-shrink:0;flex-wrap:wrap;">
              <?php if (!empty($n['link'])): ?>
                <a href="<?= e($n['link']) ?>" class="btn btn-sm btn-secondary">Open</a>
              <?php endif; ?>
              <?php if ($isUnread): ?>
                <form method="post" action="notification-preferences.php" style="display:inline;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="notif_id" value="<?= (int)$n['id'] ?>">
                  <button type="submit" name="mark_read" value="1" class="btn btn-sm btn-ghost">Mark Read</button>
                </form>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <?php if ($isAdmin): ?>
    <section class="card">
      <div class="card-header">
        <h2 class="card-title">Scheduled Daily Alerts Setup (CLI Only)</h2>
        <span class="badge badge-neutral">cron/daily_alerts.php</span>
      </div>
      <p class="field-hint" style="margin-block-start:0;">
        Schedule <code>cron/daily_alerts.php</code> to run once per day (web access is blocked with HTTP 403). Alerts are automatically deduplicated per day.
      </p>
      <div class="form-grid">
        <div class="invoice-meta-item">
          <small>Linux Crontab (Daily at 08:00 AM)</small>
          <code style="display:block;margin-block-start:0.35rem;word-break:break-all;">0 8 * * * /usr/bin/php <?= e(__DIR__ . '/cron/daily_alerts.php') ?></code>
        </div>
        <div class="invoice-meta-item">
          <small>Windows Task Scheduler Action</small>
          <code style="display:block;margin-block-start:0.35rem;word-break:break-all;">php.exe "<?= e(__DIR__ . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'daily_alerts.php') ?>"</code>
        </div>
      </div>
    </section>
  <?php endif; ?>
</div>

<?php
$conn->close();
require_once __DIR__ . '/includes/footer.php';
?>
