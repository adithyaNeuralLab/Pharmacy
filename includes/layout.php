<?php
/**
 * Shared application shell: head, skip-link, clean sectioned sidebar/drawer, topbar, and flash banner.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/pharmacy_helpers.php';

function nav_sections_for_role(string $role): array
{
    if ($role === 'admin') {
        return [
            [
                'heading' => 'Workspace',
                'items' => [
                    [
                        'label' => 'Dashboard',
                        'href' => 'adminmainpage.php',
                        'icon' => 'dashboard',
                        'matches' => ['adminmainpage.php'],
                    ],
                    [
                        'label' => 'Point of Sale',
                        'href' => 'pos1.php',
                        'icon' => 'cart',
                        'matches' => ['pos1.php', 'pos2.php'],
                    ],
                ],
            ],
            [
                'heading' => 'Inventory & Supply',
                'items' => [
                    [
                        'label' => 'Medicines',
                        'href' => 'inventory-view.php',
                        'icon' => 'pill',
                        'matches' => ['inventory-view.php', 'inventory-add.php', 'inventory-update.php'],
                    ],
                    [
                        'label' => 'Batches & FEFO',
                        'href' => 'batches.php',
                        'icon' => 'layers',
                        'matches' => ['batches.php'],
                    ],
                    [
                        'label' => 'Stock Adjustments',
                        'href' => 'stock-adjust.php',
                        'icon' => 'edit',
                        'matches' => ['stock-adjust.php'],
                    ],
                    [
                        'label' => 'Stocktake / Count',
                        'href' => 'stocktake.php',
                        'icon' => 'clipboard-check',
                        'matches' => ['stocktake.php'],
                    ],
                    [
                        'label' => 'Stock Ledger',
                        'href' => 'stock-ledger.php',
                        'icon' => 'history',
                        'matches' => ['stock-ledger.php'],
                    ],
                    [
                        'label' => 'Location Transfers',
                        'href' => 'stock-transfers.php',
                        'icon' => 'repeat',
                        'matches' => ['stock-transfers.php'],
                    ],
                    [
                        'label' => 'Barcode Labels',
                        'href' => 'barcode-labels.php',
                        'icon' => 'scan',
                        'matches' => ['barcode-labels.php'],
                    ],
                    [
                        'label' => 'Purchase Orders',
                        'href' => 'purchase-orders.php',
                        'icon' => 'clipboard-check',
                        'matches' => ['purchase-orders.php', 'po-view.php'],
                    ],
                    [
                        'label' => 'GRN & Purchase Bills',
                        'href' => 'grn.php',
                        'icon' => 'package',
                        'matches' => ['grn.php'],
                    ],
                    [
                        'label' => 'Supplier Payments',
                        'href' => 'supplier-payments.php',
                        'icon' => 'receipt',
                        'matches' => ['supplier-payments.php'],
                    ],
                    [
                        'label' => 'Supplier Ledger',
                        'href' => 'supplier-ledger.php',
                        'icon' => 'history',
                        'matches' => ['supplier-ledger.php'],
                    ],
                    [
                        'label' => 'Purchase Price Intel',
                        'href' => 'purchase-price-history.php',
                        'icon' => 'chart',
                        'matches' => ['purchase-price-history.php'],
                    ],
                    [
                        'label' => 'Stock Purchases',
                        'href' => 'purchase-view.php',
                        'icon' => 'package',
                        'matches' => ['purchase-view.php', 'purchase-add.php', 'purchase-update.php'],
                    ],
                    [
                        'label' => 'Suppliers',
                        'href' => 'supplier-view.php',
                        'icon' => 'truck',
                        'matches' => ['supplier-view.php', 'supplier-add.php', 'supplier-update.php'],
                    ],
                ],
            ],
            [
                'heading' => 'Clinical & Sales',
                'items' => [
                    [
                        'label' => 'Prescriptions',
                        'href' => 'prescriptions.php',
                        'icon' => 'file-text',
                        'matches' => ['prescriptions.php'],
                    ],
                    [
                        'label' => 'Schedule H1 Register',
                        'href' => 'h1-register.php',
                        'icon' => 'lock',
                        'matches' => ['h1-register.php'],
                    ],
                    [
                        'label' => 'Controlled Recon.',
                        'href' => 'controlled-reconciliation.php',
                        'icon' => 'clipboard-check',
                        'matches' => ['controlled-reconciliation.php'],
                    ],
                    [
                        'label' => 'Interaction Checker',
                        'href' => 'drug-interactions.php',
                        'icon' => 'shield-alert',
                        'matches' => ['drug-interactions.php'],
                    ],
                    [
                        'label' => 'Returns & Refunds',
                        'href' => 'returns.php',
                        'icon' => 'repeat',
                        'matches' => ['returns.php'],
                    ],
                    [
                        'label' => 'Sales Invoices',
                        'href' => 'sales-view.php',
                        'icon' => 'receipt',
                        'matches' => ['sales-view.php'],
                    ],
                    [
                        'label' => 'Sold Items',
                        'href' => 'salesitems-view.php',
                        'icon' => 'history',
                        'matches' => ['salesitems-view.php'],
                    ],
                    [
                        'label' => 'Customers',
                        'href' => 'customer-view.php',
                        'icon' => 'user-check',
                        'matches' => ['customer-view.php', 'customer-add.php', 'customer-update.php'],
                    ],
                    [
                        'label' => 'Customer Khata',
                        'href' => 'customer-khata.php',
                        'icon' => 'receipt',
                        'matches' => ['customer-khata.php'],
                    ],
                    [
                        'label' => 'Chronic Refills',
                        'href' => 'refills.php',
                        'icon' => 'repeat',
                        'matches' => ['refills.php'],
                    ],
                    [
                        'label' => 'Coupons & Promos',
                        'href' => 'promotions.php',
                        'icon' => 'percent',
                        'matches' => ['promotions.php'],
                    ],
                    [
                        'label' => 'Patient History',
                        'href' => 'patient-history.php',
                        'icon' => 'history',
                        'matches' => ['patient-history.php'],
                    ],
                    [
                        'label' => 'Doctors',
                        'href' => 'doctor-view.php',
                        'icon' => 'users',
                        'matches' => ['doctor-view.php', 'doctor-add.php', 'doctor-update.php'],
                    ],
                    [
                        'label' => 'Loyalty Program',
                        'href' => 'loyalty.php',
                        'icon' => 'award',
                        'matches' => ['loyalty.php'],
                    ],
                    [
                        'label' => 'Employees',
                        'href' => 'employee-view.php',
                        'icon' => 'users',
                        'matches' => ['employee-view.php', 'employee-add.php', 'employee-update.php'],
                    ],
                ],
            ],
            [
                'heading' => 'Analytics & Alerts',
                'items' => [
                    [
                        'label' => 'Insights & P&L',
                        'href' => 'insights.php',
                        'icon' => 'chart',
                        'matches' => ['insights.php'],
                    ],
                    [
                        'label' => 'Reorder Suggestions',
                        'href' => 'reorder-suggestions.php',
                        'icon' => 'sparkles',
                        'matches' => ['reorder-suggestions.php'],
                    ],
                    [
                        'label' => 'Low Stock Alerts',
                        'href' => 'stockreport.php',
                        'icon' => 'alert',
                        'matches' => ['stockreport.php'],
                    ],
                    [
                        'label' => 'Expiring Soon',
                        'href' => 'expiryreport.php',
                        'icon' => 'clock',
                        'matches' => ['expiryreport.php'],
                    ],
                    [
                        'label' => 'Profit & Cashflow',
                        'href' => 'salesreport.php',
                        'icon' => 'chart',
                        'matches' => ['salesreport.php'],
                    ],
                    [
                        'label' => 'GST Summary Report',
                        'href' => 'gstreport.php',
                        'icon' => 'percent',
                        'matches' => ['gstreport.php'],
                    ],
                    [
                        'label' => 'Doctor Sales Report',
                        'href' => 'doctor-report.php',
                        'icon' => 'activity',
                        'matches' => ['doctor-report.php'],
                    ],
                ],
            ],
            [
                'heading' => 'Configuration',
                'items' => [
                    [
                        'label' => 'Pharmacy Settings',
                        'href' => 'settings.php',
                        'icon' => 'settings',
                        'matches' => ['settings.php'],
                    ],
                    [
                        'label' => 'Notification Prefs',
                        'href' => 'notification-preferences.php',
                        'icon' => 'bell',
                        'matches' => ['notification-preferences.php'],
                    ],
                    [
                        'label' => 'Audit Trail',
                        'href' => 'audit-log.php',
                        'icon' => 'activity',
                        'matches' => ['audit-log.php'],
                    ],
                    [
                        'label' => 'Account Security',
                        'href' => 'change-password.php',
                        'icon' => 'lock',
                        'matches' => ['change-password.php', 'security-2fa.php'],
                    ],
                ],
            ],
        ];
    }

    return [
        [
            'heading' => 'Counter Workspace',
            'items' => [
                [
                    'label' => 'Dashboard',
                    'href' => 'pharmmainpage.php',
                    'icon' => 'dashboard',
                    'matches' => ['pharmmainpage.php'],
                ],
                [
                    'label' => 'Point of Sale',
                    'href' => 'pharm-pos1.php',
                    'icon' => 'cart',
                    'matches' => ['pharm-pos1.php', 'pharm-pos2.php'],
                ],
                [
                    'label' => 'Inventory Lookup',
                    'href' => 'pharm-inventory.php',
                    'icon' => 'pill',
                    'matches' => ['pharm-inventory.php'],
                ],
                [
                    'label' => 'Batches & FEFO',
                    'href' => 'batches.php',
                    'icon' => 'layers',
                    'matches' => ['batches.php'],
                ],
                [
                    'label' => 'Stock Adjustments',
                    'href' => 'stock-adjust.php',
                    'icon' => 'edit',
                    'matches' => ['stock-adjust.php'],
                ],
                [
                    'label' => 'Stock Ledger',
                    'href' => 'stock-ledger.php',
                    'icon' => 'history',
                    'matches' => ['stock-ledger.php'],
                ],
                [
                    'label' => 'Location Transfers',
                    'href' => 'stock-transfers.php',
                    'icon' => 'repeat',
                    'matches' => ['stock-transfers.php'],
                ],
                [
                    'label' => 'Barcode Labels',
                    'href' => 'barcode-labels.php',
                    'icon' => 'scan',
                    'matches' => ['barcode-labels.php'],
                ],
            ],
        ],
        [
            'heading' => 'Clinical & Records',
            'items' => [
                [
                    'label' => 'Prescriptions',
                    'href' => 'prescriptions.php',
                    'icon' => 'file-text',
                    'matches' => ['prescriptions.php'],
                ],
                [
                    'label' => 'Schedule H1 Register',
                    'href' => 'h1-register.php',
                    'icon' => 'lock',
                    'matches' => ['h1-register.php'],
                ],
                [
                    'label' => 'Controlled Recon.',
                    'href' => 'controlled-reconciliation.php',
                    'icon' => 'clipboard-check',
                    'matches' => ['controlled-reconciliation.php'],
                ],
                [
                    'label' => 'Interaction Checker',
                    'href' => 'drug-interactions.php',
                    'icon' => 'shield-alert',
                    'matches' => ['drug-interactions.php'],
                ],
                [
                    'label' => 'Returns & Refunds',
                    'href' => 'returns.php',
                    'icon' => 'repeat',
                    'matches' => ['returns.php'],
                ],
                [
                    'label' => 'Customers',
                    'href' => 'pharm-customer-view.php',
                    'icon' => 'user-check',
                    'matches' => ['pharm-customer-view.php', 'pharm-customer.php'],
                ],
                [
                    'label' => 'Customer Khata',
                    'href' => 'customer-khata.php',
                    'icon' => 'receipt',
                    'matches' => ['customer-khata.php'],
                ],
                [
                    'label' => 'Chronic Refills',
                    'href' => 'refills.php',
                    'icon' => 'repeat',
                    'matches' => ['refills.php'],
                ],
                [
                    'label' => 'Patient History',
                    'href' => 'patient-history.php',
                    'icon' => 'history',
                    'matches' => ['patient-history.php'],
                ],
                [
                    'label' => 'Loyalty Program',
                    'href' => 'loyalty.php',
                    'icon' => 'award',
                    'matches' => ['loyalty.php'],
                ],
                [
                    'label' => 'My Sales History',
                    'href' => 'pharm-sales.php',
                    'icon' => 'receipt',
                    'matches' => ['pharm-sales.php'],
                ],
                [
                    'label' => 'My Performance',
                    'href' => 'pharm-performance.php',
                    'icon' => 'chart',
                    'matches' => ['pharm-performance.php'],
                ],
            ],
        ],
        [
            'heading' => 'Account',
            'items' => [
                [
                    'label' => 'Notification Prefs',
                    'href' => 'notification-preferences.php',
                    'icon' => 'bell',
                    'matches' => ['notification-preferences.php'],
                ],
                [
                    'label' => 'Change Password',
                    'href' => 'change-password.php',
                    'icon' => 'lock',
                    'matches' => ['change-password.php'],
                ],
            ],
        ],
    ];
}

function render_page_start(string $title, string $role, string $userLabel, string $subtitle = '', string $headerActions = ''): void
{
    if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli && function_exists('get_pharmacy_settings')) {
        get_pharmacy_settings($GLOBALS['conn']);
    }
    $activePage = basename($_SERVER['PHP_SELF']);
    $navSections = nav_sections_for_role($role);
    $logoutHref = $role === 'admin' ? 'logout.php' : 'logout1.php';
    $homeHref = $role === 'admin' ? 'adminmainpage.php' : 'pharmmainpage.php';
    $roleBadge = $role === 'admin' ? 'Administrator' : 'Pharmacist';
    $sessionTimeoutSec = get_session_timeout_seconds($GLOBALS['conn'] ?? null);
    $GLOBALS['PHARMACIA_LOGOUT_HREF'] = $logoutHref;
    $flash = get_flash();
    $initialUnreadNotifs = 0;
    if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli && function_exists('count_unread_notifications')) {
        $notifUserId = $role === 'admin' ? (int)($_SESSION['admin_id'] ?? 1) : (int)($_SESSION['user'] ?? 0);
        try {
            $initialUnreadNotifs = count_unread_notifications($GLOBALS['conn'], $role, $notifUserId);
        } catch (Throwable $e) {
            $initialUnreadNotifs = 0;
        }
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="light dark">
  <title><?= e($title) ?> | Pharmacia DBMS</title>
  <script>
    (function () {
      try {
        var saved = localStorage.getItem('pharmacia-theme');
        if (saved === 'dark' || saved === 'light') {
          document.documentElement.setAttribute('data-theme', saved);
        } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
          document.documentElement.setAttribute('data-theme', 'dark');
        }
      } catch (e) {}
    })();
  </script>
  <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="app-shell"
      data-session-timeout="<?= (int)$sessionTimeoutSec ?>"
      data-logout-url="<?= e($logoutHref) ?>"
      data-csrf-token="<?= e(csrf_token()) ?>">
  <a href="#main-content" class="skip-link">Skip to main content</a>

  <div class="shell-layout">
    <aside class="sidebar" id="app-sidebar">
      <div class="sidebar-brand">
        <a href="<?= e($homeHref) ?>" class="brand-link">
          <span class="brand-mark"><?= icon('cross', 20) ?></span>
          <span class="brand-text">
            <strong>Pharmacia</strong>
            <small>Pharmacy DBMS</small>
          </span>
        </a>
        <button type="button" class="icon-btn sidebar-close" data-sidebar-close aria-label="Close navigation">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>

      <nav class="sidebar-nav" aria-label="Primary">
        <?php foreach ($navSections as $section): ?>
          <div class="nav-section">
            <div class="nav-section-title"><?= e($section['heading']) ?></div>
            <ul class="nav-list" role="list">
              <?php foreach ($section['items'] as $entry):
                $isCurrent = in_array($activePage, $entry['matches'], true);
              ?>
                <li>
                  <a class="nav-link<?= $isCurrent ? ' is-active' : '' ?>"
                     href="<?= e($entry['href']) ?>"
                     <?= $isCurrent ? 'aria-current="page"' : '' ?>>
                    <?= icon($entry['icon'], 18) ?>
                    <span><?= e($entry['label']) ?></span>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </nav>

      <div class="sidebar-footer">
        <div class="user-card">
          <div class="user-avatar" aria-hidden="true"><?= e(strtoupper(substr($userLabel, 0, 1))) ?></div>
          <div class="user-meta">
            <span class="user-name"><?= e($userLabel) ?></span>
            <span class="user-role"><?= e($roleBadge) ?></span>
          </div>
        </div>
      </div>
    </aside>

    <div class="sidebar-backdrop" data-sidebar-backdrop hidden></div>

    <div class="shell-main">
      <header class="topbar">
        <div class="topbar-left">
          <button type="button" class="icon-btn mobile-menu-btn" data-sidebar-toggle aria-controls="app-sidebar" aria-expanded="false" aria-label="Open navigation menu">
            <?= icon('menu', 20) ?>
          </button>
          <div class="topbar-title-group">
            <h1 id="page-title" tabindex="-1"><?= e($title) ?></h1>
            <?php if ($subtitle !== ''): ?>
              <p class="page-subtitle"><?= e($subtitle) ?></p>
            <?php endif; ?>
          </div>
        </div>

        <div class="topbar-actions">
          <?php if ($headerActions !== ''): ?>
            <div class="page-header-actions"><?= $headerActions ?></div>
          <?php endif; ?>
          <button type="button"
                  class="btn btn-ghost btn-sm cmd-palette-trigger"
                  id="cmd-palette-trigger"
                  aria-label="Global quick search (Ctrl+K)"
                  title="Quick Search (Ctrl+K)">
            <?= icon('search', 15) ?>
            <span class="cmd-trigger-text">Quick Search</span>
            <kbd class="cmd-kbd">Ctrl+K</kbd>
          </button>
          <div class="notif-center" id="notif-center">
            <button type="button"
                    class="icon-btn notif-bell-btn"
                    id="notif-bell-btn"
                    aria-label="Notifications"
                    aria-haspopup="true"
                    aria-expanded="false"
                    aria-controls="notif-dropdown"
                    title="Notification Center">
              <?= icon('bell', 18) ?>
              <span class="notif-unread-badge" id="notif-unread-badge"<?= $initialUnreadNotifs <= 0 ? ' hidden' : '' ?>><?= $initialUnreadNotifs > 99 ? '99+' : (int)$initialUnreadNotifs ?></span>
            </button>
            <div class="notif-dropdown" id="notif-dropdown" role="region" aria-label="Notifications" hidden>
              <div class="notif-dropdown-header">
                <strong>Notifications</strong>
                <button type="button" class="btn btn-ghost btn-sm" id="notif-mark-all-btn">Mark all read</button>
              </div>
              <div class="notif-dropdown-list" id="notif-dropdown-list" role="list">
                <div class="notif-empty">Loading notifications...</div>
              </div>
              <div class="notif-dropdown-footer">
                <a href="notification-preferences.php" class="btn btn-ghost btn-sm">Preferences &amp; All Alerts</a>
              </div>
            </div>
          </div>
          <button type="button" class="icon-btn" id="theme-toggle" aria-label="Toggle color theme" title="Toggle light/dark theme">
            <span class="theme-icon-sun"><?= icon('sun', 18) ?></span>
            <span class="theme-icon-moon"><?= icon('moon', 18) ?></span>
          </button>
          <form method="post" action="<?= e($logoutHref) ?>" style="display:inline;">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-ghost btn-sm logout-btn">
              <?= icon('logout', 16) ?>
              <span>Logout</span>
            </button>
          </form>
        </div>
      </header>

      <main id="main-content" class="content-area">
        <?php if ($flash): ?>
          <div class="alert alert-<?= e($flash['type']) ?>" role="status">
            <span><?= e($flash['message']) ?></span>
            <button type="button" class="alert-close" data-dismiss-alert aria-label="Dismiss message">&times;</button>
          </div>
        <?php endif; ?>
    <?php
}
