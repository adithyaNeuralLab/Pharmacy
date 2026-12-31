<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/customer_helpers.php';

require_admin();
ensure_pharmacy_upgrade_schema($conn);
$settings = get_pharmacy_settings($conn);
$pharmName = (string)($settings['pharmacy_name'] ?? 'Pharmacia');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        redirect_with_flash('promotions.php', 'error', 'Security check failed. Please try again.');
    }

    if (isset($_POST['create_promo'])) {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim((string)($_POST['code'] ?? ''))) ?? '');
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
        $promoType = trim((string)($_POST['promo_type'] ?? 'percent'));
        $discVal = max(0.0, round((float)($_POST['discount_value'] ?? 0), 2));
        $minCart = max(0.0, round((float)($_POST['min_cart_value'] ?? 0), 2));
        $scopeType = trim((string)($_POST['scope_type'] ?? 'all'));
        $scopeVal = mb_substr(trim((string)($_POST['scope_value'] ?? '')), 0, 100);
        $freeMedId = (int)($_POST['free_med_id'] ?? 0);
        $freeQty = max(1, (int)($_POST['free_qty'] ?? 1));
        $validFrom = trim((string)($_POST['valid_from'] ?? date('Y-m-d')));
        $validTo = trim((string)($_POST['valid_to'] ?? date('Y-m-d', strtotime('+30 days'))));
        $maxUsesRaw = trim((string)($_POST['max_uses'] ?? ''));
        $maxUses = ($maxUsesRaw !== '' && ctype_digit($maxUsesRaw) && (int)$maxUsesRaw > 0) ? (int)$maxUsesRaw : null;
        $perCust = max(1, (int)($_POST['per_customer_limit'] ?? 1));

        if (strlen($code) < 3 || $name === '') {
            redirect_with_flash('promotions.php', 'error', 'Coupon code (min 3 alphanumeric chars) and promotion name are required.');
        }
        if (!in_array($promoType, allowed_promo_types(), true) || !in_array($scopeType, allowed_promo_scopes(), true)) {
            redirect_with_flash('promotions.php', 'error', 'Invalid promotion type or scope.');
        }
        if (!valid_iso_date($validFrom) || !valid_iso_date($validTo) || $validTo < $validFrom) {
            redirect_with_flash('promotions.php', 'error', 'Valid date range is required (valid_to >= valid_from).');
        }
        if ($promoType === 'percent' && ($discVal <= 0 || $discVal > 100)) {
            redirect_with_flash('promotions.php', 'error', 'Percentage discount must be between 0.01% and 100%.');
        }
        if ($promoType === 'flat' && $discVal <= 0) {
            redirect_with_flash('promotions.php', 'error', 'Flat discount must be greater than zero.');
        }
        if ($promoType === 'free_item' && $freeMedId <= 0) {
            redirect_with_flash('promotions.php', 'error', 'Please select a free item medicine for a Free Item promotion.');
        }
        if ($scopeType !== 'all' && $scopeVal === '') {
            redirect_with_flash('promotions.php', 'error', 'Please enter a category name or medicine ID for scoped promotions.');
        }
        if ($scopeType === 'all') {
            $scopeVal = '';
        }

        $freeMedParam = ($promoType === 'free_item' && $freeMedId > 0) ? $freeMedId : null;
        $adminUser = (string)$_SESSION['user'];
        $stmt = $conn->prepare(
            "INSERT INTO promotions
             (code, name, promo_type, discount_value, min_cart_value, scope_type, scope_value, free_med_id, free_qty, valid_from, valid_to, max_uses, per_customer_limit, used_count, is_active, target_customer_id, occasion_type, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 1, NULL, 'general', ?)"
        );
        $stmt->bind_param(
            'sssddssiissiis',
            $code, $name, $promoType, $discVal, $minCart, $scopeType, $scopeVal,
            $freeMedParam, $freeQty, $validFrom, $validTo, $maxUses, $perCust, $adminUser
        );
        if ($stmt->execute()) {
            $pid = (int)$conn->insert_id;
            $stmt->close();
            audit_log('promotion_create', 'promotion', (string)$pid, null, [
                'code' => $code, 'type' => $promoType, 'value' => $discVal, 'scope' => $scopeType . ':' . $scopeVal,
            ], $conn);
            redirect_with_flash('promotions.php', 'success', 'Promotion coupon "' . $code . '" created.');
        } else {
            $stmt->close();
            redirect_with_flash('promotions.php', 'error', 'Could not create promotion. Coupon code "' . $code . '" may already exist.');
        }
    } elseif (isset($_POST['toggle_promo_id'])) {
        $pid = (int)$_POST['toggle_promo_id'];
        $upd = $conn->prepare('UPDATE promotions SET is_active = IF(is_active = 1, 0, 1) WHERE promo_id = ?');
        $upd->bind_param('i', $pid);
        $upd->execute();
        $upd->close();
        redirect_with_flash('promotions.php', 'success', 'Promotion #' . $pid . ' status toggled.');
    }
}

$celebrationOffers = ensure_celebration_coupons($conn, 14);

$promos = [];
if ($resP = $conn->query(
    "SELECT p.*, m.med_name AS free_med_name, CONCAT(c.c_fname, ' ', c.c_lname) AS target_cust_name
     FROM promotions p
     LEFT JOIN meds m ON m.med_id = p.free_med_id
     LEFT JOIN customer c ON c.c_id = p.target_customer_id
     ORDER BY p.is_active DESC, p.promo_id DESC"
)) {
    while ($r = $resP->fetch_assoc()) {
        $promos[] = $r;
    }
    $resP->free();
}

$categories = [];
if ($resCat = $conn->query('SELECT DISTINCT category FROM meds WHERE category <> "" ORDER BY category ASC')) {
    while ($r = $resCat->fetch_assoc()) {
        $categories[] = (string)$r['category'];
    }
    $resCat->free();
}
$meds = [];
if ($resM = $conn->query('SELECT med_id, med_name, category FROM meds ORDER BY med_name ASC')) {
    while ($r = $resM->fetch_assoc()) {
        $meds[] = $r;
    }
    $resM->free();
}

render_page_start('Coupons & Promotions', 'admin', (string)$_SESSION['user'], 'Manage discount coupons (Percent, Flat, BOGO, Free Item) and Birthday/Anniversary personal offers');
?>

<?php if (!empty($celebrationOffers)): ?>
<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <div>
      <h2 class="card-title"><?= icon('sparkles', 18) ?> Auto-Generated Birthday &amp; Anniversary Offers (Next 14 Days)</h2>
      <p class="page-subtitle">Personal one-time coupons automatically issued to celebrating customers.</p>
    </div>
  </div>
  <div class="table-wrapper">
    <table class="data-table compact-table">
      <thead>
        <tr>
          <th>Customer</th>
          <th>Occasion</th>
          <th>One-Time Coupon</th>
          <th>Discount</th>
          <th>Valid Until</th>
          <th>Status &amp; Share</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($celebrationOffers as $co):
          $wish = 'Happy ' . $co['occasion'] . ', ' . $co['customer_name'] . '! Enjoy ' . (int)$co['discount_pct'] . '% OFF on your next visit to ' . $pharmName . ' with your personal one-time coupon: ' . $co['code'] . ' (valid until ' . $co['valid_to'] . ').';
        ?>
          <tr>
            <td><strong><?= e($co['customer_name']) ?></strong></td>
            <td><span class="badge <?= $co['occasion_type'] === 'birthday' ? 'badge-info' : 'badge-warning' ?>"><?= e($co['occasion']) ?> (<?= e($co['occasion_date']) ?>)</span></td>
            <td><code><strong><?= e($co['code']) ?></strong></code></td>
            <td><?= (int)$co['discount_pct'] ?>% Off</td>
            <td><?= e($co['valid_to']) ?></td>
            <td>
              <div class="table-actions">
                <span class="badge <?= $co['is_used'] ? 'badge-neutral' : 'badge-success' ?>"><?= $co['is_used'] ? 'Redeemed' : 'Active' ?></span>
                <?php if (!$co['is_used']): ?>
                  <a class="btn btn-sm btn-success-soft" href="<?= e(build_whatsapp_url($co['c_phno'], $wish)) ?>" target="_blank" rel="noopener noreferrer">WhatsApp</a>
                  <a class="btn btn-sm btn-secondary" href="<?= e(build_sms_url($co['c_phno'], $wish)) ?>">SMS</a>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<section class="card" style="margin-block-end: 1.25rem;">
  <div class="card-header">
    <h2 class="card-title">Create Promotion / Coupon</h2>
  </div>
  <form method="post" action="promotions.php" data-validate>
    <?= csrf_field() ?>
    <div class="form-grid">
      <div class="form-field">
        <label for="pr-code">Coupon Code *</label>
        <input type="text" id="pr-code" name="code" maxlength="40" placeholder="e.g., HEALTH15" required style="text-transform:uppercase;">
      </div>
      <div class="form-field">
        <label for="pr-name">Promotion Name *</label>
        <input type="text" id="pr-name" name="name" maxlength="120" placeholder="e.g., 15% Off Syrup Festival" required>
      </div>
      <div class="form-field">
        <label for="pr-type">Offer Type *</label>
        <select id="pr-type" name="promo_type" required>
          <option value="percent">Percentage Discount (%)</option>
          <option value="flat">Flat Amount Discount (<?= e(get_currency_symbol()) ?>)</option>
          <option value="bogo">Buy 1 Get 1 Free (BOGO)</option>
          <option value="free_item">Free Complimentary Item</option>
        </select>
      </div>
      <div class="form-field">
        <label for="pr-val">Discount Value (% or <?= e(get_currency_symbol()) ?>)</label>
        <input type="number" id="pr-val" name="discount_value" step="0.01" min="0" value="10.00">
      </div>
      <div class="form-field">
        <label for="pr-min">Minimum Cart Value (<?= e(get_currency_symbol()) ?>)</label>
        <input type="number" id="pr-min" name="min_cart_value" step="0.01" min="0" value="0.00">
      </div>
      <div class="form-field">
        <label for="pr-scope">Eligibility Scope *</label>
        <select id="pr-scope" name="scope_type" required>
          <option value="all">Entire Cart (All Medicines)</option>
          <option value="category">Specific Category</option>
          <option value="medicine">Specific Medicine ID</option>
        </select>
      </div>
      <div class="form-field">
        <label for="pr-scope-val">Scope Value (Category or Med ID)</label>
        <input type="text" id="pr-scope-val" name="scope_value" list="promo-scope-hints" placeholder="e.g., Tablet or 101">
        <datalist id="promo-scope-hints">
          <?php foreach ($categories as $cat): ?>
            <option value="<?= e($cat) ?>">Category: <?= e($cat) ?></option>
          <?php endforeach; ?>
          <?php foreach ($meds as $m): ?>
            <option value="<?= (int)$m['med_id'] ?>"><?= e($m['med_name']) ?></option>
          <?php endforeach; ?>
        </datalist>
      </div>
      <div class="form-field">
        <label for="pr-free-med">Free Item Medicine (for Free Item type)</label>
        <select id="pr-free-med" name="free_med_id">
          <option value="0">None</option>
          <?php foreach ($meds as $m): ?>
            <option value="<?= (int)$m['med_id'] ?>"><?= e($m['med_name']) ?> (#<?= (int)$m['med_id'] ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="pr-free-qty">Free Item Qty</label>
        <input type="number" id="pr-free-qty" name="free_qty" min="1" value="1">
      </div>
      <div class="form-field">
        <label for="pr-from">Valid From *</label>
        <input type="date" id="pr-from" name="valid_from" value="<?= e(date('Y-m-d')) ?>" required>
      </div>
      <div class="form-field">
        <label for="pr-to">Valid To *</label>
        <input type="date" id="pr-to" name="valid_to" value="<?= e(date('Y-m-d', strtotime('+60 days'))) ?>" required>
      </div>
      <div class="form-field">
        <label for="pr-max">Global Usage Limit (blank = unlimited)</label>
        <input type="number" id="pr-max" name="max_uses" min="1" placeholder="e.g., 100">
      </div>
      <div class="form-field">
        <label for="pr-pcust">Per-Customer Limit *</label>
        <input type="number" id="pr-pcust" name="per_customer_limit" min="1" value="1" required>
      </div>
    </div>
    <div class="form-actions" style="margin-block-start:1rem;">
      <button type="submit" name="create_promo" value="1" class="btn btn-primary"><?= icon('plus', 15) ?><span>Create Coupon</span></button>
    </div>
  </form>
</section>

<section class="card">
  <div class="card-header">
    <h2 class="card-title">All Promotions &amp; Coupons (<?= count($promos) ?>)</h2>
  </div>
  <div class="table-wrapper" tabindex="0" role="region" aria-label="Promotions list">
    <table class="data-table" id="promos-table" data-sortable>
      <thead>
        <tr>
          <th>Code</th>
          <th>Name &amp; Offer</th>
          <th>Scope &amp; Min Cart</th>
          <th>Validity</th>
          <th class="num">Uses</th>
          <th>Status</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($promos)): ?>
          <tr><td colspan="7" class="empty-state">No promotions configured yet.</td></tr>
        <?php else: ?>
          <?php foreach ($promos as $p):
            $offerTxt = match ($p['promo_type']) {
                'percent' => rtrim(rtrim(number_format((float)$p['discount_value'], 2), '0'), '.') . '% Off',
                'flat' => 'Flat ' . format_currency((float)$p['discount_value']) . ' Off',
                'bogo' => 'Buy 1 Get 1 Free',
                'free_item' => 'Free: ' . ($p['free_med_name'] ?: ('Med #' . $p['free_med_id'])) . ' x' . (int)$p['free_qty'],
                default => $p['promo_type'],
            };
          ?>
            <tr>
              <td>
                <code><strong><?= e($p['code']) ?></strong></code>
                <?php if ($p['occasion_type'] !== 'general'): ?>
                  <div><span class="badge badge-info"><?= e(ucfirst($p['occasion_type'])) ?></span></div>
                <?php endif; ?>
              </td>
              <td>
                <strong><?= e($p['name']) ?></strong>
                <div class="field-hint"><?= e($offerTxt) ?><?= !empty($p['target_cust_name']) ? (' &bull; For: ' . e($p['target_cust_name'])) : '' ?></div>
              </td>
              <td>
                <?= e(ucfirst($p['scope_type'])) ?><?= $p['scope_value'] !== '' ? (': ' . e($p['scope_value'])) : '' ?>
                <div class="field-hint">Min cart: <?= e(format_currency((float)$p['min_cart_value'])) ?></div>
              </td>
              <td><?= e($p['valid_from']) ?> &rarr; <?= e($p['valid_to']) ?></td>
              <td class="num">
                <?= (int)$p['used_count'] ?> / <?= $p['max_uses'] !== null ? (int)$p['max_uses'] : '&infin;' ?>
                <div class="field-hint">Max <?= (int)$p['per_customer_limit'] ?>/cust</div>
              </td>
              <td>
                <span class="badge <?= (int)$p['is_active'] === 1 ? 'badge-success' : 'badge-neutral' ?>">
                  <?= (int)$p['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                </span>
              </td>
              <td>
                <form method="post" action="promotions.php" style="display:inline;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="toggle_promo_id" value="<?= (int)$p['promo_id'] ?>">
                  <button type="submit" class="btn btn-sm btn-secondary"><?= (int)$p['is_active'] === 1 ? 'Disable' : 'Enable' ?></button>
                </form>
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
