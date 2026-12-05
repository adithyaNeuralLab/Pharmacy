<?php
/**
 * Shared Pharmacy Domain Helpers:
 * - FEFO (First Expiry, First Out) batch allocation & restoration
 * - Drug interaction & contraindication lookups
 * - Loyalty tier calculation
 * - Safe prescription file upload helper
 */

/**
 * Allocate stock across non-expired batches ordered by earliest expiry date (FEFO).
 * Returns the primary batch number allocated (or comma-separated list if split).
 */
function fefo_allocate_stock(mysqli $conn, int $medId, int $qtyNeeded): ?string
{
    if ($qtyNeeded <= 0) {
        return null;
    }

    $stmt = $conn->prepare(
        'SELECT batch_id, batch_no, batch_qty, exp_date
         FROM med_batches
         WHERE med_id = ? AND batch_qty > 0 AND exp_date > CURDATE()
         ORDER BY exp_date ASC, batch_id ASC'
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $medId);
    $stmt->execute();
    $res = $stmt->get_result();

    $remaining = $qtyNeeded;
    $usedBatches = [];

    while ($remaining > 0 && ($row = $res->fetch_assoc())) {
        $take = min($remaining, (int)$row['batch_qty']);
        if ($take <= 0) {
            continue;
        }
        $batchId = (int)$row['batch_id'];
        $upd = $conn->prepare('UPDATE med_batches SET batch_qty = GREATEST(0, batch_qty - ?) WHERE batch_id = ?');
        if ($upd) {
            $upd->bind_param('ii', $take, $batchId);
            $upd->execute();
            $upd->close();
        }
        $usedBatches[] = $row['batch_no'];
        $remaining -= $take;
    }
    $stmt->close();

    return empty($usedBatches) ? null : implode(', ', array_unique($usedBatches));
}

/**
 * Restore stock back to a specific batch (or earliest non-expired batch) on item removal / return.
 */
function fefo_restore_stock(mysqli $conn, int $medId, int $qtyToRestore, ?string $batchHint = null): void
{
    if ($qtyToRestore <= 0) {
        return;
    }

    $primaryBatch = null;
    if ($batchHint !== null && trim($batchHint) !== '') {
        $parts = array_map('trim', explode(',', $batchHint));
        $primaryBatch = $parts[0] ?? null;
    }

    if ($primaryBatch !== null && $primaryBatch !== '') {
        $stmt = $conn->prepare('UPDATE med_batches SET batch_qty = batch_qty + ? WHERE med_id = ? AND batch_no = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('iis', $qtyToRestore, $medId, $primaryBatch);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected > 0) {
                return;
            }
        }
    }

    $stmtFallback = $conn->prepare(
        'SELECT batch_id FROM med_batches WHERE med_id = ? ORDER BY exp_date ASC, batch_id ASC LIMIT 1'
    );
    if ($stmtFallback) {
        $stmtFallback->bind_param('i', $medId);
        $stmtFallback->execute();
        $row = $stmtFallback->get_result()->fetch_assoc();
        $stmtFallback->close();
        if ($row) {
            $bid = (int)$row['batch_id'];
            $upd = $conn->prepare('UPDATE med_batches SET batch_qty = batch_qty + ? WHERE batch_id = ?');
            if ($upd) {
                $upd->bind_param('ii', $qtyToRestore, $bid);
                $upd->execute();
                $upd->close();
            }
        }
    }
}

/**
 * Fetch the next FEFO batch info (batch_no + exp_date) for each medicine ID.
 */
function fefo_next_batches_map(mysqli $conn): array
{
    $map = [];
    $res = $conn->query(
        'SELECT med_id, batch_no, exp_date, batch_qty
         FROM med_batches
         WHERE batch_qty > 0 AND exp_date > CURDATE()
         ORDER BY exp_date ASC, batch_id ASC'
    );
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $mid = (int)$row['med_id'];
            if (!isset($map[$mid])) {
                $map[$mid] = $row;
            }
        }
    }
    return $map;
}

/**
 * Find recorded drug interactions among a list of medicine IDs.
 */
function check_drug_interactions(mysqli $conn, array $medIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $medIds), fn ($id) => $id > 0)));
    if (count($ids) < 2) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids) * 2);
    $sql = "SELECT di.interaction_id, di.severity, di.description,
                   m1.med_id AS med1_id, m1.med_name AS med1_name,
                   m2.med_id AS med2_id, m2.med_name AS med2_name
            FROM drug_interactions di
            INNER JOIN meds m1 ON m1.med_id = di.med_id_1
            INNER JOIN meds m2 ON m2.med_id = di.med_id_2
            WHERE di.med_id_1 IN ($placeholders) AND di.med_id_2 IN ($placeholders)
            ORDER BY FIELD(di.severity, 'Severe', 'Moderate', 'Mild'), di.interaction_id ASC";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }
    $params = array_merge($ids, $ids);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    $interactions = [];
    while ($row = $res->fetch_assoc()) {
        $interactions[] = $row;
    }
    $stmt->close();
    return $interactions;
}

/**
 * Loyalty tier badge helper.
 */
function loyalty_tier(int $points): array
{
    if ($points >= 500) {
        return ['label' => 'Gold', 'class' => 'badge-warning'];
    }
    if ($points >= 150) {
        return ['label' => 'Silver', 'class' => 'badge-info'];
    }
    return ['label' => 'Bronze', 'class' => 'badge-neutral'];
}

/**
 * Safely store an uploaded prescription file (JPG, PNG, WEBP, PDF up to 5 MB).
 * Returns relative file path on success, null if no file was uploaded, or throws RuntimeException on error.
 */
function save_prescription_upload(array $file): ?string
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Prescription file upload failed (error code ' . (int)$file['error'] . ').');
    }
    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RuntimeException('Prescription file must be 5 MB or smaller.');
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
    if (!in_array($ext, $allowedExt, true)) {
        throw new RuntimeException('Allowed prescription file types: JPG, PNG, WEBP, or PDF.');
    }

    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'prescriptions';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        throw new RuntimeException('Could not initialize prescription uploads directory.');
    }

    $filename = 'rx_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $destPath = $uploadDir . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        throw new RuntimeException('Could not save uploaded prescription file.');
    }

    return 'uploads/prescriptions/' . $filename;
}
