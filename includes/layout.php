<?php
/**
 * Shared application shell: head, skip-link, responsive sidebar/drawer, topbar, and flash banner.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/icons.php';

function nav_groups_for_role(string $role): array
{
    if ($role === 'admin') {
        return [
            [
                'type' => 'link',
                'label' => 'Dashboard',
                'href' => 'adminmainpage.php',
                'icon' => 'dashboard',
                'matches' => ['adminmainpage.php'],
            ],
            [
                'type' => 'group',
                'id' => 'nav-inventory',
                'label' => 'Inventory',
                'icon' => 'pill',
                'items' => [
                    ['label' => 'Manage Inventory', 'href' => 'inventory-view.php', 'matches' => ['inventory-view.php', 'inventory-update.php']],
                    ['label' => 'Add New Medicine', 'href' => 'inventory-add.php', 'matches' => ['inventory-add.php']],
                ],
            ],
            [
                'type' => 'group',
                'id' => 'nav-suppliers',
                'label' => 'Suppliers',
                'icon' => 'truck',
                'items' => [
                    ['label' => 'Manage Suppliers', 'href' => 'supplier-view.php', 'matches' => ['supplier-view.php', 'supplier-update.php']],
                    ['label' => 'Add New Supplier', 'href' => 'supplier-add.php', 'matches' => ['supplier-add.php']],
                ],
            ],
            [
                'type' => 'group',
                'id' => 'nav-purchases',
                'label' => 'Stock Purchases',
                'icon' => 'package',
                'items' => [
                    ['label' => 'Manage Purchases', 'href' => 'purchase-view.php', 'matches' => ['purchase-view.php', 'purchase-update.php']],
                    ['label' => 'Add New Purchase', 'href' => 'purchase-add.php', 'matches' => ['purchase-add.php']],
                ],
            ],
            [
                'type' => 'group',
                'id' => 'nav-employees',
                'label' => 'Employees',
                'icon' => 'users',
                'items' => [
                    ['label' => 'Manage Employees', 'href' => 'employee-view.php', 'matches' => ['employee-view.php', 'employee-update.php']],
                    ['label' => 'Add New Employee', 'href' => 'employee-add.php', 'matches' => ['employee-add.php']],
                ],
            ],
            [
                'type' => 'group',
                'id' => 'nav-customers',
                'label' => 'Customers',
                'icon' => 'user-check',
                'items' => [
                    ['label' => 'Manage Customers', 'href' => 'customer-view.php', 'matches' => ['customer-view.php', 'customer-update.php']],
                    ['label' => 'Add New Customer', 'href' => 'customer-add.php', 'matches' => ['customer-add.php']],
                ],
            ],
            [
                'type' => 'group',
                'id' => 'nav-sales',
                'label' => 'Sales & POS',
                'icon' => 'cart',
                'items' => [
                    ['label' => 'Point of Sale (New Sale)', 'href' => 'pos1.php', 'matches' => ['pos1.php', 'pos2.php']],
                    ['label' => 'Sales Invoices', 'href' => 'sales-view.php', 'matches' => ['sales-view.php']],
                    ['label' => 'Sold Items History', 'href' => 'salesitems-view.php', 'matches' => ['salesitems-view.php']],
                ],
            ],
            [
                'type' => 'group',
                'id' => 'nav-reports',
                'label' => 'Reports',
                'icon' => 'chart',
                'items' => [
                    ['label' => 'Low Stock Alerts', 'href' => 'stockreport.php', 'matches' => ['stockreport.php']],
                    ['label' => 'Expiring Soon', 'href' => 'expiryreport.php', 'matches' => ['expiryreport.php']],
                    ['label' => 'Transactions Report', 'href' => 'salesreport.php', 'matches' => ['salesreport.php']],
                ],
            ],
        ];
    }

    return [
        [
            'type' => 'link',
            'label' => 'Dashboard',
            'href' => 'pharmmainpage.php',
            'icon' => 'dashboard',
            'matches' => ['pharmmainpage.php'],
        ],
        [
            'type' => 'link',
            'label' => 'View Inventory',
            'href' => 'pharm-inventory.php',
            'icon' => 'pill',
            'matches' => ['pharm-inventory.php'],
        ],
        [
            'type' => 'link',
            'label' => 'Point of Sale',
            'href' => 'pharm-pos1.php',
            'icon' => 'cart',
            'matches' => ['pharm-pos1.php', 'pharm-pos2.php'],
        ],
        [
            'type' => 'group',
            'id' => 'nav-pharm-customers',
            'label' => 'Customers',
            'icon' => 'user-check',
            'items' => [
                ['label' => 'View Customers', 'href' => 'pharm-customer-view.php', 'matches' => ['pharm-customer-view.php']],
                ['label' => 'Add New Customer', 'href' => 'pharm-customer.php', 'matches' => ['pharm-customer.php']],
            ],
        ],
    ];
}

function render_page_start(string $title, string $role, string $userLabel, string $subtitle = '', string $headerActions = ''): void
{
    $activePage = basename($_SERVER['PHP_SELF']);
    $navGroups = nav_groups_for_role($role);
    $logoutHref = $role === 'admin' ? 'logout.php' : 'logout1.php';
    $homeHref = $role === 'admin' ? 'adminmainpage.php' : 'pharmmainpage.php';
    $roleBadge = $role === 'admin' ? 'Administrator' : 'Pharmacist';
    $flash = get_flash();
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($title) ?> | Pharmacia DBMS</title>
  <script>
    (function () {
      try {
        var saved = localStorage.getItem('pharmacia-theme');
        var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
        if (saved === 'dark' || (!saved && prefersDark)) {
          document.documentElement.setAttribute('data-theme', 'dark');
        }
      } catch (e) {}
    })();
  </script>
  <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="app-shell">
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
        <ul class="nav-list" role="list">
          <?php foreach ($navGroups as $entry): ?>
            <?php if ($entry['type'] === 'link'):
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
            <?php else:
              $groupActive = false;
              foreach ($entry['items'] as $sub) {
                  if (in_array($activePage, $sub['matches'], true)) {
                      $groupActive = true;
                      break;
                  }
              }
            ?>
              <li class="nav-group">
                <button type="button"
                        class="nav-group-btn<?= $groupActive ? ' is-open' : '' ?>"
                        aria-expanded="<?= $groupActive ? 'true' : 'false' ?>"
                        aria-controls="<?= e($entry['id']) ?>">
                  <span class="nav-group-label">
                    <?= icon($entry['icon'], 18) ?>
                    <span><?= e($entry['label']) ?></span>
                  </span>
                  <span class="nav-chevron"><?= icon('chevron', 16) ?></span>
                </button>
                <ul id="<?= e($entry['id']) ?>" class="nav-sublist" role="list"<?= $groupActive ? '' : ' hidden' ?>>
                  <?php foreach ($entry['items'] as $sub):
                    $subActive = in_array($activePage, $sub['matches'], true);
                  ?>
                    <li>
                      <a class="nav-sublink<?= $subActive ? ' is-active' : '' ?>"
                         href="<?= e($sub['href']) ?>"
                         <?= $subActive ? 'aria-current="page"' : '' ?>>
                        <span><?= e($sub['label']) ?></span>
                      </a>
                    </li>
                  <?php endforeach; ?>
                </ul>
              </li>
            <?php endif; ?>
          <?php endforeach; ?>
        </ul>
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
          <button type="button" class="icon-btn" id="theme-toggle" aria-label="Toggle color theme" title="Toggle light/dark theme">
            <span class="theme-icon-sun"><?= icon('sun', 18) ?></span>
            <span class="theme-icon-moon"><?= icon('moon', 18) ?></span>
          </button>
          <a href="<?= e($logoutHref) ?>" class="btn btn-ghost btn-sm logout-btn">
            <?= icon('logout', 16) ?>
            <span>Logout</span>
          </a>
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
