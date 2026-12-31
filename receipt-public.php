<?php
/**
 * Public Read-Only Shareable Tax Receipt (Tokenised, Expiring, 32-char CSPRNG Token).
 * No authentication required — strictly guarded by random 32-char hex token & expires_at.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pharmacy_helpers.php';
require_once __DIR__ . '/includes/customer_helpers.php';

ensure_pharmacy_upgrade_schema($conn);
send_no_cache_headers();

$rawToken = (string)($_GET['token'] ?? '');
$lookup = lookup_public_receipt_token($conn, $rawToken);
$settings = get_pharmacy_settings($conn);
$pharmName = (string)($settings['pharmacy_name'] ?? 'Pharmacia Pharmacy');

if ($lookup['status'] !== 'valid') {
    $isExpired = ($lookup['status'] === 'expired');
    http_response_code($isExpired ? 410 : 404);
    $conn->close();
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title><?= $isExpired ? 'Receipt Link Expired' : 'Receipt Not Found' ?> | <?= e($pharmName) ?></title>
  <link rel="stylesheet" href="assets/css/app.css">
</head>
<body style="padding:2rem 1rem;max-width:560px;margin:0 auto;">
  <section class="card" style="text-align:center;padding:2rem 1.5rem;">
    <h1 style="margin:0 0 0.5rem 0;font-size:1.4rem;"><?= $isExpired ? 'Receipt Link Expired' : 'Receipt Link Not Found' ?></h1>
    <p class="page-subtitle" style="margin-bottom:1rem;">
      <?= $isExpired
        ? 'This shareable invoice link has expired for privacy protection. Please contact the pharmacy to request a fresh receipt link.'
        : 'The receipt token is invalid or does not exist.' ?>
    </p>
    <p class="field-hint"><?= e($pharmName) ?><?= !empty($settings['pharmacy_phone']) ? (' &bull; ' . e($settings['pharmacy_phone'])) : '' ?></p>
  </section>
</body>
</html>
    <?php
    exit;
}

$tokRow = $lookup['row'];
$saleId = (int)$tokRow['sale_id'];
$tokenId = (int)$tokRow['token_id'];

// Increment view counter
$updV = $conn->prepare('UPDATE invoice_share_tokens SET view_count = view_count + 1 WHERE token_id = ?');
if ($updV) {
    $updV->bind_param('i', $tokenId);
    $updV->execute();
    $updV->close();
}

$stmt = $conn->prepare(
    "SELECT s.sale_id, s.c_id, s.status, s.s_date, s.s_time,
            CONCAT(c.c_fname, ' ', c.c_lname) AS customer_name, c.c_phno,
            s.subtotal_amt, s.bill_discount_type, s.bill_discount_value, s.bill_discount_amt,
            s.promo_code, s.promo_discount_amt, s.promo_summary, s.credit_due_date,
            s.taxable_amt, s.cgst_amt, s.sgst_amt, s.round_off,
            s.total_amt, s.discount_amt, s.points_redeemed, s.points_earned
     FROM sales s
     LEFT JOIN customer c ON c.c_id = s.c_id
     WHERE s.sale_id = ? AND s.status = 'Finalized'
     LIMIT 1"
);
$stmt->bind_param('i', $saleId);
$stmt->execute();
$saleInfo = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$saleInfo) {
    http_response_code(404);
    $conn->close();
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Receipt Unavailable</title></head><body><h1>Receipt Unavailable</h1></body></html>';
    exit;
}

$items = [];
$stmtI = $conn->prepare(
    "SELECT si.med_id, m.med_name, COALESCE(NULLIF(si.hsn_code, ''), m.hsn_code, '') AS hsn_code,
            COALESCE(NULLIF(si.mrp, 0), NULLIF(m.mrp, 0), m.med_price) AS mrp,
            COALESCE(NULLIF(si.unit_price, 0), m.med_price) AS unit_price,
            si.gst_percent, si.taxable_amt, si.cgst_amt, si.sgst_amt, si.sale_qty, si.tot_price, si.batch_no
     FROM sales_items si
     LEFT JOIN meds m ON m.med_id = si.med_id
     WHERE si.sale_id = ?"
);
$stmtI->bind_param('i', $saleId);
$stmtI->execute();
$resI = $stmtI->get_result();
while ($r = $resI->fetch_assoc()) {
    $items[] = $r;
}
$stmtI->close();

$payments = fetch_sale_payments($conn, $saleId);
$calc = calculate_invoice_totals(
    $items,
    (string)($saleInfo['bill_discount_type'] ?? 'none'),
    (float)($saleInfo['bill_discount_value'] ?? 0),
    (float)($saleInfo['discount_amt'] ?? 0),
    (float)($saleInfo['promo_discount_amt'] ?? 0)
);
$currencySymbol = (string)($settings['currency_symbol'] ?? get_currency_symbol());
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <meta name="color-scheme" content="light dark">
  <title>Tax Invoice #<?= $saleId ?> | <?= e($pharmName) ?></title>
  <link rel="stylesheet" href="assets/css/app.css">
</head>
<body style="padding:1.25rem 1rem;max-width:860px;margin:0 auto;">
  <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;gap:0.75rem;flex-wrap:wrap;margin-bottom:0.85rem;">
    <span class="badge badge-info">Read-Only Digital Receipt &bull; Valid until <?= e($tokRow['expires_at']) ?></span>
    <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">Print / Save PDF</button>
  </div>

  <section class="card invoice-sheet">
    <div class="invoice-brand-header">
      <div class="invoice-brand-info">
        <div class="invoice-title-row">
          <h1 class="invoice-brand-name" style="font-size:1.35rem;"><?= e($pharmName) ?></h1>
          <span class="badge badge-success">TAX INVOICE #<?= $saleId ?></span>
        </div>
        <?php if (!empty($settings['pharmacy_address'])): ?>
          <div class="invoice-brand-address"><?= e($settings['pharmacy_address']) ?></div>
        <?php endif; ?>
        <div class="invoice-brand-meta">
          <?php if (!empty($settings['pharmacy_phone'])): ?><span>Phone: <strong><?= e($settings['pharmacy_phone']) ?></strong></span><?php endif; ?>
          <?php if (!empty($settings['gstin'])): ?><span>GSTIN: <strong><?= e($settings['gstin']) ?></strong></span><?php endif; ?>
          <?php if (!empty($settings['dl_no_20'])): ?><span>DL 20: <strong><?= e($settings['dl_no_20']) ?></strong></span><?php endif; ?>
          <?php if (!empty($settings['dl_no_21'])): ?><span>DL 21: <strong><?= e($settings['dl_no_21']) ?></strong></span><?php endif; ?>
        </div>
      </div>
    </div>

    <div class="invoice-meta">
      <div class="invoice-meta-item">
        <small>Customer</small>
        <strong><?= e($saleInfo['customer_name'] ?: ('Customer #' . $saleInfo['c_id'])) ?></strong>
      </div>
      <div class="invoice-meta-item">
        <small>Date &amp; Time</small>
        <strong class="num"><?= e($saleInfo['s_date']) ?> <?= e($saleInfo['s_time']) ?></strong>
      </div>
      <div class="invoice-meta-item">
        <small>Status</small>
        <strong>Finalized Tax Receipt</strong>
      </div>
    </div>

    <div class="table-wrapper" tabindex="0">
      <table class="data-table invoice-items-table">
        <thead>
          <tr>
            <th>#</th>
            <th>Medicine &amp; Batch</th>
            <th>HSN</th>
            <th class="num">Qty</th>
            <th class="num">Rate</th>
            <th class="num">GST%</th>
            <th class="num">Amount</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($items as $idx => $it): ?>
            <tr>
              <td class="num"><?= $idx + 1 ?></td>
              <td>
                <strong><?= e($it['med_name'] ?: ('Medicine #' . $it['med_id'])) ?></strong>
                <div class="field-hint">Batch: <code><?= e($it['batch_no'] ?: 'General') ?></code></div>
              </td>
              <td><code><?= e($it['hsn_code'] ?: '—') ?></code></td>
              <td class="num"><?= (int)$it['sale_qty'] ?></td>
              <td class="num"><?= e(format_currency((float)$it['unit_price'])) ?></td>
              <td class="num"><?= e(rtrim(rtrim(number_format((float)$it['gst_percent'], 2), '0'), '.')) ?>%</td>
              <td class="num"><strong><?= e(format_currency((float)$it['tot_price'])) ?></strong></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="invoice-summary-grid" style="margin-top:1rem;">
      <div>
        <h2 class="invoice-sub-heading">GST Summary (Intra-State)</h2>
        <div class="table-wrapper">
          <table class="data-table compact-table">
            <thead>
              <tr><th>GST Slab</th><th class="num">Taxable</th><th class="num">CGST</th><th class="num">SGST</th></tr>
            </thead>
            <tbody>
              <?php foreach ($calc['rate_summary'] as $rs): ?>
                <tr>
                  <td><strong><?= e(rtrim(rtrim(number_format((float)$rs['gst_percent'], 2), '0'), '.')) ?>%</strong></td>
                  <td class="num"><?= e(format_currency((float)$rs['taxable'])) ?></td>
                  <td class="num"><?= e(format_currency((float)$rs['cgst'])) ?></td>
                  <td class="num"><?= e(format_currency((float)$rs['sgst'])) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php if (!empty($payments)): ?>
          <h2 class="invoice-sub-heading" style="margin-top:0.85rem;">Payment Mode(s)</h2>
          <ul style="margin:0;padding-left:1.15rem;font-size:0.9rem;">
            <?php foreach ($payments as $p): ?>
              <li><strong><?= e($p['payment_mode']) ?></strong>: <?= e(format_currency((float)$p['amount'])) ?><?= !empty($p['reference_no']) ? (' (' . e($p['reference_no']) . ')') : '' ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <div class="invoice-totals-box">
        <dl class="invoice-totals-list">
          <div class="totals-row"><dt>Gross Subtotal</dt><dd class="num"><?= e(format_currency((float)$saleInfo['subtotal_amt'])) ?></dd></div>
          <?php if ((float)$saleInfo['bill_discount_amt'] > 0): ?>
            <div class="totals-row"><dt>Bill Discount</dt><dd class="num">&minus;<?= e(format_currency((float)$saleInfo['bill_discount_amt'])) ?></dd></div>
          <?php endif; ?>
          <?php if (!empty($saleInfo['promo_code']) || (float)$saleInfo['promo_discount_amt'] > 0): ?>
            <div class="totals-row">
              <dt>Offer (<?= e($saleInfo['promo_code'] ?: 'Promo') ?>)</dt>
              <dd class="num">&minus;<?= e(format_currency((float)$saleInfo['promo_discount_amt'])) ?></dd>
            </div>
          <?php endif; ?>
          <?php if ((float)$saleInfo['discount_amt'] > 0): ?>
            <div class="totals-row"><dt>Loyalty Redeemed (<?= (int)$saleInfo['points_redeemed'] ?> pts)</dt><dd class="num">&minus;<?= e(format_currency((float)$saleInfo['discount_amt'])) ?></dd></div>
          <?php endif; ?>
          <div class="totals-row"><dt>Round-Off</dt><dd class="num"><?= ((float)$saleInfo['round_off'] >= 0 ? '+' : '') . e(format_currency((float)$saleInfo['round_off'])) ?></dd></div>
          <div class="totals-row is-grand"><dt>Grand Total</dt><dd class="num"><?= e(format_currency((float)$saleInfo['total_amt'])) ?></dd></div>
        </dl>
        <?php if (!empty($saleInfo['promo_summary'])): ?>
          <div class="field-hint" style="margin-top:0.4rem;"><strong>Applied Offer:</strong> <?= e($saleInfo['promo_summary']) ?></div>
        <?php endif; ?>
        <div class="invoice-amount-words" style="margin-top:0.5rem;">
          <strong>Amount in Words:</strong> <?= e(amount_in_words((float)$saleInfo['total_amt'], $currencySymbol)) ?>
        </div>
        <?php if ((int)$saleInfo['points_earned'] > 0): ?>
          <div class="field-hint" style="margin-top:0.35rem;">Loyalty Points Earned: <strong>+<?= (int)$saleInfo['points_earned'] ?> pts</strong> (valid 12 months)</div>
        <?php endif; ?>
      </div>
    </div>

    <?php if (!empty($settings['invoice_footer'])): ?>
      <div class="invoice-footer-note"><?= e($settings['invoice_footer']) ?></div>
    <?php endif; ?>
  </section>
</body>
</html>
