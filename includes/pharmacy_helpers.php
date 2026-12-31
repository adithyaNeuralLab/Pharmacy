<?php
/**
 * Shared Pharmacy Domain Helpers:
 * - Idempotent schema upgrades (settings, meds HSN/GST/MRP, sales GST & round-off, sales_payments)
 * - Pharmacy settings loader & saver
 * - GST calculations (tax-inclusive MRP, CGST/SGST split, bill discounts, round-off, amount in words)
 * - Split payment validation & persistence
 * - FEFO (First Expiry, First Out) batch allocation & restoration
 * - Drug interaction & contraindication lookups
 * - Loyalty tier calculation
 * - Safe prescription & pharmacy logo upload helpers (with MIME & magic-byte validation)
 */

/**
 * Default pharmacy configuration values used on first boot or missing keys.
 */
function default_pharmacy_settings(): array
{
    return [
        'pharmacy_name' => 'Pharmacia Pharmacy & Drug Store',
        'pharmacy_address' => 'Main Pharmacy Block, Puttur, Karnataka - 574201',
        'pharmacy_phone' => '+91 98765 00001',
        'gstin' => '29AABCP1234F1Z5',
        'dl_no_20' => 'KA-DK-20-104821',
        'dl_no_21' => 'KA-DK-21-104822',
        'logo_path' => '',
        'invoice_footer' => 'Thank you for choosing Pharmacia. Medicines once sold will not be taken back without original invoice. Get well soon!',
        'currency_symbol' => '₹',
        'low_stock_threshold' => '50',
        'expiry_alert_days' => '180',
        'session_timeout_minutes' => '20',
        'single_active_session' => '0',
        'mail_enabled' => '0',
        'mail_transport' => 'mail',
        'mail_from_email' => 'noreply@pharmacia.local',
        'mail_from_name' => 'Pharmacia Alerts',
        'admin_alert_email' => 'admin@pharmacia.local',
        'smtp_host' => '',
        'smtp_port' => '587',
        'smtp_encryption' => 'tls',
        'smtp_username' => '',
        'smtp_password' => '',
        'refill_due_days' => '30',
    ];
}

/**
 * Ensure `settings` table exists and contains default keys (safe idempotent upgrade).
 */
function ensure_settings_table(mysqli $conn): void
{
    if (!empty($_SESSION['schema_settings_ok'])) {
        return;
    }
    try {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS `settings` (
              `setting_key` VARCHAR(64) NOT NULL,
              `setting_value` TEXT NOT NULL,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $defaults = default_pharmacy_settings();
        $stmt = $conn->prepare('INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES (?, ?)');
        if ($stmt) {
            foreach ($defaults as $k => $v) {
                $stmt->bind_param('ss', $k, $v);
                $stmt->execute();
            }
            $stmt->close();
        }
        $_SESSION['schema_settings_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL; fallback defaults remain usable.
    }
}

/**
 * Ensure `meds` has `hsn_code`, `gst_percent`, and `mrp` columns (safe idempotent upgrade).
 */
function ensure_meds_gst_columns(mysqli $conn): void
{
    if (!empty($_SESSION['schema_meds_gst_ok'])) {
        return;
    }
    try {
        $columns = [];
        $res = $conn->query('SHOW COLUMNS FROM `meds`');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $columns[$row['Field']] = true;
            }
            $res->free();
        }
        $addedMrp = false;
        if (!isset($columns['mrp'])) {
            $conn->query('ALTER TABLE `meds` ADD COLUMN `mrp` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `med_price`');
            $addedMrp = true;
        }
        if (!isset($columns['hsn_code'])) {
            $conn->query("ALTER TABLE `meds` ADD COLUMN `hsn_code` VARCHAR(20) NOT NULL DEFAULT '' AFTER `mrp`");
        }
        if (!isset($columns['gst_percent'])) {
            $conn->query('ALTER TABLE `meds` ADD COLUMN `gst_percent` DECIMAL(5,2) NOT NULL DEFAULT 12.00 AFTER `hsn_code`');
        }
        if ($addedMrp) {
            $conn->query('UPDATE `meds` SET `mrp` = `med_price` WHERE `mrp` = 0.00 AND `med_price` > 0.00');
        }
        $_SESSION['schema_meds_gst_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit ALTER.
    }
}

/**
 * Ensure `sales.status` column exists for Draft vs Finalized POS tracking
 * even when running against an older imported database.
 */
function ensure_sales_status_column(mysqli $conn): void
{
    if (!empty($_SESSION['schema_sales_status_ok'])) {
        return;
    }
    try {
        $res = $conn->query("SHOW COLUMNS FROM `sales` LIKE 'status'");
        if ($res && $res->num_rows === 0) {
            $conn->query("ALTER TABLE `sales` ADD COLUMN `status` ENUM('Draft', 'Finalized') NOT NULL DEFAULT 'Finalized' AFTER `rx_id`");
        }
        if ($res) {
            $res->free();
        }
        $_SESSION['schema_sales_status_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit ALTER; callers should still handle safely.
    }
}

/**
 * Ensure GST columns on `sales`/`sales_items`, `sales_payments` table, and upgraded `TOTAL_AMT` routine exist.
 */
function ensure_sales_gst_and_payments_schema(mysqli $conn): void
{
    ensure_sales_status_column($conn);
    if (!empty($_SESSION['schema_sales_gst_ok'])) {
        return;
    }
    try {
        $salesCols = [];
        $resS = $conn->query('SHOW COLUMNS FROM `sales`');
        if ($resS) {
            while ($row = $resS->fetch_assoc()) {
                $salesCols[$row['Field']] = true;
            }
            $resS->free();
        }
        $salesAlters = [
            'subtotal_amt' => "ADD COLUMN `subtotal_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `s_time`",
            'bill_discount_type' => "ADD COLUMN `bill_discount_type` ENUM('none', 'percent', 'amount') NOT NULL DEFAULT 'none' AFTER `subtotal_amt`",
            'bill_discount_value' => "ADD COLUMN `bill_discount_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `bill_discount_type`",
            'bill_discount_amt' => "ADD COLUMN `bill_discount_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `bill_discount_value`",
            'taxable_amt' => "ADD COLUMN `taxable_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `bill_discount_amt`",
            'cgst_amt' => "ADD COLUMN `cgst_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `taxable_amt`",
            'sgst_amt' => "ADD COLUMN `sgst_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `cgst_amt`",
            'round_off' => "ADD COLUMN `round_off` DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER `sgst_amt`",
        ];
        foreach ($salesAlters as $col => $clause) {
            if (!isset($salesCols[$col])) {
                $conn->query('ALTER TABLE `sales` ' . $clause);
            }
        }

        $itemCols = [];
        $resI = $conn->query('SHOW COLUMNS FROM `sales_items`');
        if ($resI) {
            while ($row = $resI->fetch_assoc()) {
                $itemCols[$row['Field']] = true;
            }
            $resI->free();
        }
        $itemAlters = [
            'hsn_code' => "ADD COLUMN `hsn_code` VARCHAR(20) NOT NULL DEFAULT '' AFTER `sale_qty`",
            'mrp' => "ADD COLUMN `mrp` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `hsn_code`",
            'unit_price' => "ADD COLUMN `unit_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `mrp`",
            'gst_percent' => "ADD COLUMN `gst_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER `unit_price`",
            'taxable_amt' => "ADD COLUMN `taxable_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `gst_percent`",
            'cgst_amt' => "ADD COLUMN `cgst_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `taxable_amt`",
            'sgst_amt' => "ADD COLUMN `sgst_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `cgst_amt`",
        ];
        foreach ($itemAlters as $col => $clause) {
            if (!isset($itemCols[$col])) {
                $conn->query('ALTER TABLE `sales_items` ' . $clause);
            }
        }

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `sales_payments` (
              `payment_id` INT NOT NULL AUTO_INCREMENT,
              `sale_id` INT NOT NULL,
              `payment_mode` ENUM('Cash', 'UPI', 'Card', 'Credit') NOT NULL DEFAULT 'Cash',
              `amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `reference_no` VARCHAR(100) DEFAULT NULL,
              `paid_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`payment_id`),
              KEY `idx_sp_sale` (`sale_id`),
              KEY `idx_sp_mode` (`payment_mode`),
              CONSTRAINT `fk_sp_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
                ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Upgrade TOTAL_AMT stored procedure if running on an older database dump
        $needsSpUpgrade = true;
        $resProc = $conn->query('SHOW CREATE PROCEDURE `TOTAL_AMT`');
        if ($resProc) {
            $procRow = $resProc->fetch_assoc();
            $resProc->free();
            $createSql = (string)($procRow['Create Procedure'] ?? '');
            if (strpos($createSql, 'round_off') !== false && strpos($createSql, 'bill_discount_amt') !== false) {
                $needsSpUpgrade = false;
            }
        }
        if ($needsSpUpgrade) {
            $conn->query('DROP PROCEDURE IF EXISTS `TOTAL_AMT`');
            $conn->query(
                "CREATE PROCEDURE `TOTAL_AMT`(IN `sid` INT, OUT `total` DECIMAL(10,2))
                BEGIN
                  DECLARE `v_status` VARCHAR(20) DEFAULT 'Draft';
                  DECLARE `v_existing_total` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_subtotal` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_disc_type` VARCHAR(16) DEFAULT 'none';
                  DECLARE `v_disc_val` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_bill_disc` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_loyalty_disc` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_ratio` DECIMAL(14,8) DEFAULT 1.00000000;
                  DECLARE `v_taxable` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_cgst` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_sgst` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_net_before_round` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_rounded` DECIMAL(10,2) DEFAULT 0.00;
                  DECLARE `v_round_off` DECIMAL(6,2) DEFAULT 0.00;

                  SELECT COALESCE(`status`, 'Draft'),
                         COALESCE(`total_amt`, 0.00),
                         COALESCE(`bill_discount_type`, 'none'),
                         COALESCE(`bill_discount_value`, 0.00),
                         COALESCE(`discount_amt`, 0.00)
                  INTO `v_status`, `v_existing_total`, `v_disc_type`, `v_disc_val`, `v_loyalty_disc`
                  FROM `sales`
                  WHERE `sale_id` = `sid`
                  LIMIT 1;

                  IF `v_status` = 'Finalized' THEN
                    SET `total` = `v_existing_total`;
                  ELSE
                    SELECT COALESCE(SUM(`tot_price`), 0.00) INTO `v_subtotal`
                    FROM `sales_items`
                    WHERE `sale_id` = `sid`;

                    IF `v_disc_type` = 'percent' THEN
                      SET `v_bill_disc` = LEAST(`v_subtotal`, ROUND(`v_subtotal` * LEAST(100.00, GREATEST(0.00, `v_disc_val`)) / 100.00, 2));
                    ELSEIF `v_disc_type` = 'amount' THEN
                      SET `v_bill_disc` = LEAST(`v_subtotal`, GREATEST(0.00, `v_disc_val`));
                    ELSE
                      SET `v_bill_disc` = 0.00;
                    END IF;

                    IF `v_subtotal` > 0 THEN
                      SET `v_ratio` = (`v_subtotal` - `v_bill_disc`) / `v_subtotal`;
                    ELSE
                      SET `v_ratio` = 1.00000000;
                    END IF;

                    UPDATE `sales_items`
                    SET `taxable_amt` = ROUND(ROUND(`tot_price` * `v_ratio`, 2) / (1 + (`gst_percent` / 100.0)), 2),
                        `cgst_amt` = ROUND((ROUND(`tot_price` * `v_ratio`, 2) - ROUND(ROUND(`tot_price` * `v_ratio`, 2) / (1 + (`gst_percent` / 100.0)), 2)) / 2.0, 2),
                        `sgst_amt` = ROUND((ROUND(`tot_price` * `v_ratio`, 2) - ROUND(ROUND(`tot_price` * `v_ratio`, 2) / (1 + (`gst_percent` / 100.0)), 2)) - ROUND((ROUND(`tot_price` * `v_ratio`, 2) - ROUND(ROUND(`tot_price` * `v_ratio`, 2) / (1 + (`gst_percent` / 100.0)), 2)) / 2.0, 2), 2)
                    WHERE `sale_id` = `sid`;

                    SELECT COALESCE(SUM(`taxable_amt`), 0.00),
                           COALESCE(SUM(`cgst_amt`), 0.00),
                           COALESCE(SUM(`sgst_amt`), 0.00)
                    INTO `v_taxable`, `v_cgst`, `v_sgst`
                    FROM `sales_items`
                    WHERE `sale_id` = `sid`;

                    SET `v_loyalty_disc` = LEAST(GREATEST(0.00, `v_loyalty_disc`), GREATEST(0.00, `v_subtotal` - `v_bill_disc`));
                    SET `v_net_before_round` = GREATEST(0.00, ROUND(`v_subtotal` - `v_bill_disc` - `v_loyalty_disc`, 2));
                    SET `v_rounded` = ROUND(`v_net_before_round`, 0);
                    SET `v_round_off` = ROUND(`v_rounded` - `v_net_before_round`, 2);
                    SET `total` = `v_rounded`;

                    UPDATE `sales`
                    SET `subtotal_amt` = `v_subtotal`,
                        `bill_discount_amt` = `v_bill_disc`,
                        `discount_amt` = `v_loyalty_disc`,
                        `taxable_amt` = `v_taxable`,
                        `cgst_amt` = `v_cgst`,
                        `sgst_amt` = `v_sgst`,
                        `round_off` = `v_round_off`,
                        `total_amt` = `total`
                    WHERE `sale_id` = `sid` AND `status` <> 'Finalized';
                  END IF;
                END"
            );
        }

        $_SESSION['schema_sales_gst_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Ensure `audit_log` table and extra security columns on `admin`/`emplogin` exist (safe idempotent upgrade).
 */
function ensure_audit_and_security_schema(mysqli $conn): void
{
    if (!empty($_SESSION['schema_audit_security_ok'])) {
        return;
    }
    try {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS `audit_log` (
              `id` BIGINT NOT NULL AUTO_INCREMENT,
              `user_id` INT DEFAULT NULL,
              `role` VARCHAR(20) NOT NULL DEFAULT 'guest',
              `action` VARCHAR(64) NOT NULL,
              `entity_type` VARCHAR(50) NOT NULL,
              `entity_id` VARCHAR(64) DEFAULT NULL,
              `old_value` JSON DEFAULT NULL,
              `new_value` JSON DEFAULT NULL,
              `ip` VARCHAR(45) NOT NULL DEFAULT '',
              `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_audit_created` (`created_at`),
              KEY `idx_audit_user` (`user_id`, `role`),
              KEY `idx_audit_action` (`action`),
              KEY `idx_audit_entity` (`entity_type`, `entity_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $adminCols = [];
        $resA = $conn->query('SHOW COLUMNS FROM `admin`');
        if ($resA) {
            while ($row = $resA->fetch_assoc()) {
                $adminCols[$row['Field']] = true;
            }
            $resA->free();
        }
        $adminAlters = [
            'must_change_password' => 'ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0 AFTER `a_password`',
            'session_token' => 'ADD COLUMN `session_token` VARCHAR(64) DEFAULT NULL AFTER `must_change_password`',
            'totp_secret' => 'ADD COLUMN `totp_secret` VARCHAR(64) DEFAULT NULL AFTER `session_token`',
            'totp_enabled' => 'ADD COLUMN `totp_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `totp_secret`',
            'totp_backup_codes' => 'ADD COLUMN `totp_backup_codes` TEXT DEFAULT NULL AFTER `totp_enabled`',
        ];
        foreach ($adminAlters as $col => $clause) {
            if (!isset($adminCols[$col])) {
                $conn->query('ALTER TABLE `admin` ' . $clause);
            }
        }

        $empCols = [];
        $resE = $conn->query('SHOW COLUMNS FROM `emplogin`');
        if ($resE) {
            while ($row = $resE->fetch_assoc()) {
                $empCols[$row['Field']] = true;
            }
            $resE->free();
        }
        $empAlters = [
            'must_change_password' => 'ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0 AFTER `e_pass`',
            'session_token' => 'ADD COLUMN `session_token` VARCHAR(64) DEFAULT NULL AFTER `must_change_password`',
        ];
        foreach ($empAlters as $col => $clause) {
            if (!isset($empCols[$col])) {
                $conn->query('ALTER TABLE `emplogin` ' . $clause);
            }
        }

        // Seed new security settings keys idempotently on existing installs
        $stmtSet = $conn->prepare('INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES (?, ?)');
        if ($stmtSet) {
            foreach (['session_timeout_minutes' => '20', 'single_active_session' => '0'] as $k => $v) {
                $stmtSet->bind_param('ss', $k, $v);
                $stmtSet->execute();
            }
            $stmtSet->close();
        }

        $_SESSION['schema_audit_security_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Ensure `meds.drug_schedule`, `prescriptions.doctor_reg_no`, and `controlled_register` table exist.
 */
function ensure_controlled_drug_schema(mysqli $conn): void
{
    if (!empty($_SESSION['schema_controlled_ok'])) {
        return;
    }
    try {
        $resMed = $conn->query("SHOW COLUMNS FROM `meds` LIKE 'drug_schedule'");
        if ($resMed && $resMed->num_rows === 0) {
            $conn->query("ALTER TABLE `meds` ADD COLUMN `drug_schedule` ENUM('OTC','G','H','H1','X','NDPS') NOT NULL DEFAULT 'OTC' AFTER `contraindications`");
            $conn->query("UPDATE `meds` SET `drug_schedule` = 'H' WHERE `requires_rx` = 1 AND `drug_schedule` = 'OTC'");
        }
        if ($resMed) {
            $resMed->free();
        }

        $resRx = $conn->query("SHOW COLUMNS FROM `prescriptions` LIKE 'doctor_reg_no'");
        if ($resRx && $resRx->num_rows === 0) {
            $conn->query("ALTER TABLE `prescriptions` ADD COLUMN `doctor_reg_no` VARCHAR(60) DEFAULT NULL AFTER `doctor_name`");
        }
        if ($resRx) {
            $resRx->free();
        }

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `controlled_register` (
              `reg_id` INT NOT NULL AUTO_INCREMENT,
              `entry_date` DATE NOT NULL,
              `sale_id` INT NOT NULL,
              `med_id` INT NOT NULL,
              `drug_schedule` ENUM('H1','X','NDPS') NOT NULL DEFAULT 'H1',
              `batch_no` VARCHAR(60) NOT NULL DEFAULT '',
              `qty_dispensed` INT NOT NULL,
              `patient_name` VARCHAR(120) NOT NULL,
              `patient_age` INT NOT NULL,
              `patient_address` VARCHAR(255) NOT NULL,
              `doctor_name` VARCHAR(120) NOT NULL,
              `doctor_reg_no` VARCHAR(60) NOT NULL,
              `pharmacist_id` INT NOT NULL,
              `balance_after` INT NOT NULL DEFAULT 0,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`reg_id`),
              KEY `idx_cr_date` (`entry_date`),
              KEY `idx_cr_sale` (`sale_id`),
              KEY `idx_cr_med` (`med_id`, `entry_date`),
              CONSTRAINT `fk_cr_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_cr_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_cr_pharmacist` FOREIGN KEY (`pharmacist_id`) REFERENCES `employee` (`e_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $_SESSION['schema_controlled_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Ensure `doctors`, `customer_allergies`, `prescriptions.doctor_id`, and extended `customer` clinical columns exist.
 */
function ensure_clinical_profiles_schema(mysqli $conn): void
{
    if (!empty($_SESSION['schema_clinical_ok'])) {
        return;
    }
    try {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS `doctors` (
              `doctor_id` INT NOT NULL AUTO_INCREMENT,
              `name` VARCHAR(120) NOT NULL,
              `specialization` VARCHAR(100) NOT NULL DEFAULT '',
              `registration_no` VARCHAR(60) NOT NULL,
              `phone` VARCHAR(25) NOT NULL DEFAULT '',
              `clinic` VARCHAR(160) NOT NULL DEFAULT '',
              `commission_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`doctor_id`),
              UNIQUE KEY `uq_doctor_reg_no` (`registration_no`),
              KEY `idx_doctor_name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $custCols = [];
        $resC = $conn->query('SHOW COLUMNS FROM `customer`');
        if ($resC) {
            while ($row = $resC->fetch_assoc()) {
                $custCols[$row['Field']] = true;
            }
            $resC->free();
        }
        $custAlters = [
            'date_of_birth' => 'ADD COLUMN `date_of_birth` DATE DEFAULT NULL AFTER `c_sex`',
            'gender' => "ADD COLUMN `gender` VARCHAR(20) NOT NULL DEFAULT '' AFTER `date_of_birth`",
            'blood_group' => "ADD COLUMN `blood_group` VARCHAR(10) NOT NULL DEFAULT '' AFTER `gender`",
            'known_allergies' => 'ADD COLUMN `known_allergies` TEXT DEFAULT NULL AFTER `blood_group`',
            'chronic_conditions' => 'ADD COLUMN `chronic_conditions` TEXT DEFAULT NULL AFTER `known_allergies`',
            'emergency_contact' => "ADD COLUMN `emergency_contact` VARCHAR(120) NOT NULL DEFAULT '' AFTER `chronic_conditions`",
        ];
        $addedGender = false;
        foreach ($custAlters as $col => $clause) {
            if (!isset($custCols[$col])) {
                $conn->query('ALTER TABLE `customer` ' . $clause);
                if ($col === 'gender') {
                    $addedGender = true;
                }
            }
        }
        if ($addedGender) {
            $conn->query("UPDATE `customer` SET `gender` = `c_sex` WHERE `gender` = '' AND `c_sex` <> ''");
        }

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `customer_allergies` (
              `allergy_id` INT NOT NULL AUTO_INCREMENT,
              `c_id` INT NOT NULL,
              `ingredient` VARCHAR(120) NOT NULL,
              `severity` ENUM('Mild', 'Moderate', 'Severe') NOT NULL DEFAULT 'Moderate',
              `reaction_notes` VARCHAR(255) DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`allergy_id`),
              UNIQUE KEY `uq_cust_ingredient` (`c_id`, `ingredient`),
              KEY `idx_ca_customer` (`c_id`),
              CONSTRAINT `fk_ca_customer` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
                ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $resRxDoc = $conn->query("SHOW COLUMNS FROM `prescriptions` LIKE 'doctor_id'");
        if ($resRxDoc && $resRxDoc->num_rows === 0) {
            $conn->query('ALTER TABLE `prescriptions` ADD COLUMN `doctor_id` INT DEFAULT NULL AFTER `c_id`, ADD KEY `idx_rx_doctor` (`doctor_id`)');
        }
        if ($resRxDoc) {
            $resRxDoc->free();
        }

        $_SESSION['schema_clinical_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Ensure `notifications` and `notification_preferences` tables exist (safe idempotent upgrade).
 */
function ensure_notifications_schema(mysqli $conn): void
{
    if (!empty($_SESSION['schema_notifications_ok'])) {
        return;
    }
    try {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS `notifications` (
              `id` BIGINT NOT NULL AUTO_INCREMENT,
              `user_role` ENUM('admin', 'pharmacist', 'all') NOT NULL DEFAULT 'admin',
              `user_id` INT DEFAULT NULL,
              `type` VARCHAR(40) NOT NULL,
              `title` VARCHAR(160) NOT NULL,
              `message` TEXT NOT NULL,
              `link` VARCHAR(255) DEFAULT NULL,
              `dedupe_key` VARCHAR(120) DEFAULT NULL,
              `alert_date` DATE DEFAULT NULL,
              `is_read` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_notif_role_read` (`user_role`, `user_id`, `is_read`, `created_at`),
              KEY `idx_notif_dedupe` (`alert_date`, `dedupe_key`, `user_role`),
              KEY `idx_notif_type` (`type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `notification_preferences` (
              `pref_id` INT NOT NULL AUTO_INCREMENT,
              `user_role` ENUM('admin', 'pharmacist') NOT NULL,
              `user_id` INT NOT NULL,
              `alert_type` VARCHAR(40) NOT NULL,
              `in_app_enabled` TINYINT(1) NOT NULL DEFAULT 1,
              `email_enabled` TINYINT(1) NOT NULL DEFAULT 1,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`pref_id`),
              UNIQUE KEY `uq_notif_pref` (`user_role`, `user_id`, `alert_type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $_SESSION['schema_notifications_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Ensure `salts`, `med_salts`, clinical medicine info columns, storage categories,
 * and FULLTEXT search indexes exist (safe idempotent upgrade).
 */
function ensure_substitutes_and_clinical_meds_schema(mysqli $conn): void
{
    if (!empty($_SESSION['schema_substitutes_ok'])) {
        return;
    }
    try {
        $medCols = [];
        if ($resM = $conn->query('SHOW COLUMNS FROM `meds`')) {
            while ($row = $resM->fetch_assoc()) {
                $medCols[$row['Field']] = true;
            }
            $resM->free();
        }
        $medAlters = [
            'dosage_form' => "ADD COLUMN `dosage_form` VARCHAR(60) NOT NULL DEFAULT '' AFTER `contraindications`",
            'pack_size' => "ADD COLUMN `pack_size` VARCHAR(60) NOT NULL DEFAULT '' AFTER `dosage_form`",
            'manufacturer' => "ADD COLUMN `manufacturer` VARCHAR(120) NOT NULL DEFAULT '' AFTER `pack_size`",
            'uses' => 'ADD COLUMN `uses` TEXT DEFAULT NULL AFTER `manufacturer`',
            'side_effects' => 'ADD COLUMN `side_effects` TEXT DEFAULT NULL AFTER `uses`',
            'storage_conditions' => "ADD COLUMN `storage_conditions` VARCHAR(200) NOT NULL DEFAULT 'Store below 25°C in a dry place' AFTER `side_effects`",
            'storage_category' => "ADD COLUMN `storage_category` ENUM('Room Temp', 'Cold Chain') NOT NULL DEFAULT 'Room Temp' AFTER `storage_conditions`",
            'pregnancy_lactation_notes' => 'ADD COLUMN `pregnancy_lactation_notes` TEXT DEFAULT NULL AFTER `storage_category`',
        ];
        foreach ($medAlters as $col => $clause) {
            if (!isset($medCols[$col])) {
                $conn->query('ALTER TABLE `meds` ' . $clause);
            }
        }

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `salts` (
              `salt_id` INT NOT NULL AUTO_INCREMENT,
              `salt_name` VARCHAR(120) NOT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`salt_id`),
              UNIQUE KEY `uq_salt_name` (`salt_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `med_salts` (
              `med_id` INT NOT NULL,
              `salt_id` INT NOT NULL,
              `strength` VARCHAR(40) NOT NULL DEFAULT '',
              PRIMARY KEY (`med_id`, `salt_id`),
              KEY `idx_ms_salt_strength` (`salt_id`, `strength`),
              CONSTRAINT `fk_ms_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
                ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_ms_salt` FOREIGN KEY (`salt_id`) REFERENCES `salts` (`salt_id`)
                ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Add FULLTEXT indexes idempotently for fast global Ctrl+K search
        $ftChecks = [
            ['meds', 'ft_meds_search', 'ALTER TABLE `meds` ADD FULLTEXT KEY `ft_meds_search` (`med_name`, `composition`, `category`, `manufacturer`)'],
            ['customer', 'ft_customer_search', 'ALTER TABLE `customer` ADD FULLTEXT KEY `ft_customer_search` (`c_fname`, `c_lname`, `c_phno`, `c_mail`)'],
            ['suppliers', 'ft_suppliers_search', 'ALTER TABLE `suppliers` ADD FULLTEXT KEY `ft_suppliers_search` (`sup_name`, `sup_add`, `sup_mail`)'],
        ];
        foreach ($ftChecks as [$tbl, $idxName, $alterSql]) {
            $resIdx = $conn->query("SHOW INDEX FROM `$tbl` WHERE Key_name = '$idxName'");
            if ($resIdx && $resIdx->num_rows === 0) {
                @$conn->query($alterSql);
            }
            if ($resIdx) {
                $resIdx->free();
            }
        }

        // Backfill med_salts from existing meds.composition when upgrading older databases
        $resCnt = $conn->query('SELECT COUNT(*) AS c FROM `med_salts`');
        $msCount = $resCnt ? (int)($resCnt->fetch_assoc()['c'] ?? 0) : 0;
        if ($msCount === 0) {
            if ($resAll = $conn->query("SELECT med_id, composition FROM meds WHERE composition <> ''")) {
                while ($mr = $resAll->fetch_assoc()) {
                    sync_med_salts($conn, (int)$mr['med_id'], (string)$mr['composition']);
                }
                $resAll->free();
            }
        }

        $_SESSION['schema_substitutes_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Ensure stock control tables (`locations`, `batch_location_stock`, `stock_transfers`,
 * `stock_transfer_items`, `stocktake_sessions`, `stock_adjustments`, `stocktake_items`) exist.
 */
function ensure_stock_control_schema(mysqli $conn): void
{
    if (!empty($_SESSION['schema_stock_control_ok'])) {
        return;
    }
    try {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS `locations` (
              `location_id` INT NOT NULL AUTO_INCREMENT,
              `name` VARCHAR(80) NOT NULL,
              `code` VARCHAR(20) NOT NULL,
              `location_type` ENUM('Counter', 'BackStore', 'ColdStorage', 'Branch') NOT NULL DEFAULT 'Counter',
              `description` VARCHAR(200) DEFAULT NULL,
              `is_default` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`location_id`),
              UNIQUE KEY `uq_loc_name` (`name`),
              UNIQUE KEY `uq_loc_code` (`code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "INSERT IGNORE INTO `locations` (`location_id`, `name`, `code`, `location_type`, `description`, `is_default`) VALUES
             (1, 'Main Counter', 'MAIN', 'Counter', 'Primary front-counter dispensing shelves', 1),
             (2, 'Back Store', 'BACK', 'BackStore', 'Reserve carton and bulk backroom stock', 0),
             (3, 'Cold Storage', 'COLD', 'ColdStorage', '2°C–8°C medical refrigerator for cold-chain stock', 0),
             (4, 'Branch Store', 'BRANCH', 'Branch', 'Secondary dispensing branch location', 0)"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `batch_location_stock` (
              `batch_id` INT NOT NULL,
              `location_id` INT NOT NULL,
              `qty` INT NOT NULL DEFAULT 0,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`batch_id`, `location_id`),
              KEY `idx_bls_loc` (`location_id`),
              CONSTRAINT `fk_bls_batch` FOREIGN KEY (`batch_id`) REFERENCES `med_batches` (`batch_id`)
                ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_bls_loc` FOREIGN KEY (`location_id`) REFERENCES `locations` (`location_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `stock_transfers` (
              `transfer_id` INT NOT NULL AUTO_INCREMENT,
              `transfer_no` VARCHAR(40) NOT NULL,
              `from_location_id` INT NOT NULL,
              `to_location_id` INT NOT NULL,
              `notes` VARCHAR(255) DEFAULT NULL,
              `created_by_role` ENUM('admin', 'pharmacist') NOT NULL DEFAULT 'admin',
              `created_by_id` INT NOT NULL DEFAULT 1,
              `created_by_name` VARCHAR(100) NOT NULL DEFAULT '',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`transfer_id`),
              UNIQUE KEY `uq_transfer_no` (`transfer_no`),
              KEY `idx_st_from` (`from_location_id`),
              KEY `idx_st_to` (`to_location_id`),
              CONSTRAINT `fk_st_from` FOREIGN KEY (`from_location_id`) REFERENCES `locations` (`location_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_st_to` FOREIGN KEY (`to_location_id`) REFERENCES `locations` (`location_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `stock_transfer_items` (
              `item_id` INT NOT NULL AUTO_INCREMENT,
              `transfer_id` INT NOT NULL,
              `med_id` INT NOT NULL,
              `batch_id` INT DEFAULT NULL,
              `batch_no` VARCHAR(60) DEFAULT NULL,
              `qty` INT NOT NULL,
              PRIMARY KEY (`item_id`),
              KEY `idx_sti_med` (`med_id`),
              CONSTRAINT `fk_sti_transfer` FOREIGN KEY (`transfer_id`) REFERENCES `stock_transfers` (`transfer_id`)
                ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_sti_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_sti_batch` FOREIGN KEY (`batch_id`) REFERENCES `med_batches` (`batch_id`)
                ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `stocktake_sessions` (
              `session_id` INT NOT NULL AUTO_INCREMENT,
              `title` VARCHAR(140) NOT NULL,
              `rack_filter` VARCHAR(60) DEFAULT NULL,
              `status` ENUM('Open', 'Posted', 'Cancelled') NOT NULL DEFAULT 'Open',
              `created_by` VARCHAR(100) NOT NULL DEFAULT '',
              `posted_by` VARCHAR(100) DEFAULT NULL,
              `posted_at` DATETIME DEFAULT NULL,
              `notes` VARCHAR(255) DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`session_id`),
              KEY `idx_st_sess_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `stock_adjustments` (
              `adj_id` INT NOT NULL AUTO_INCREMENT,
              `med_id` INT NOT NULL,
              `batch_id` INT DEFAULT NULL,
              `batch_no` VARCHAR(60) DEFAULT NULL,
              `location_id` INT DEFAULT NULL,
              `reason_code` ENUM('damage', 'theft', 'expired_writeoff', 'sample', 'found_stock', 'stocktake_variance') NOT NULL,
              `qty_change` INT NOT NULL,
              `unit_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `value_impact` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `notes` VARCHAR(500) DEFAULT NULL,
              `status` ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
              `requested_by_role` ENUM('admin', 'pharmacist') NOT NULL DEFAULT 'admin',
              `requested_by_id` INT NOT NULL DEFAULT 1,
              `requested_by_name` VARCHAR(100) NOT NULL DEFAULT '',
              `approved_by` VARCHAR(100) DEFAULT NULL,
              `approved_at` DATETIME DEFAULT NULL,
              `session_id` INT DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`adj_id`),
              KEY `idx_sa_med_status` (`med_id`, `status`),
              KEY `idx_sa_created` (`created_at`),
              CONSTRAINT `fk_sa_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_sa_batch` FOREIGN KEY (`batch_id`) REFERENCES `med_batches` (`batch_id`)
                ON DELETE SET NULL ON UPDATE CASCADE,
              CONSTRAINT `fk_sa_loc` FOREIGN KEY (`location_id`) REFERENCES `locations` (`location_id`)
                ON DELETE SET NULL ON UPDATE CASCADE,
              CONSTRAINT `fk_sa_session` FOREIGN KEY (`session_id`) REFERENCES `stocktake_sessions` (`session_id`)
                ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `stocktake_items` (
              `item_id` INT NOT NULL AUTO_INCREMENT,
              `session_id` INT NOT NULL,
              `med_id` INT NOT NULL,
              `batch_id` INT DEFAULT NULL,
              `batch_no` VARCHAR(60) DEFAULT NULL,
              `location_rack` VARCHAR(60) NOT NULL DEFAULT '',
              `system_qty` INT NOT NULL DEFAULT 0,
              `counted_qty` INT DEFAULT NULL,
              `variance_qty` INT NOT NULL DEFAULT 0,
              `unit_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `value_impact` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `adj_id` INT DEFAULT NULL,
              PRIMARY KEY (`item_id`),
              KEY `idx_sti_sess_rack` (`session_id`, `location_rack`),
              CONSTRAINT `fk_stki_session` FOREIGN KEY (`session_id`) REFERENCES `stocktake_sessions` (`session_id`)
                ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_stki_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
                ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_stki_batch` FOREIGN KEY (`batch_id`) REFERENCES `med_batches` (`batch_id`)
                ON DELETE SET NULL ON UPDATE CASCADE,
              CONSTRAINT `fk_stki_adj` FOREIGN KEY (`adj_id`) REFERENCES `stock_adjustments` (`adj_id`)
                ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Backfill location stock for any batch with qty > 0 not yet assigned to a location
        $conn->query(
            "INSERT IGNORE INTO `batch_location_stock` (`batch_id`, `location_id`, `qty`)
             SELECT b.batch_id,
                    CASE WHEN m.storage_category = 'Cold Chain' THEN 3 ELSE 1 END,
                    b.batch_qty
             FROM `med_batches` b
             INNER JOIN `meds` m ON m.med_id = b.med_id
             LEFT JOIN `batch_location_stock` bls ON bls.batch_id = b.batch_id
             WHERE b.batch_qty > 0 AND bls.batch_id IS NULL"
        );

        $_SESSION['schema_stock_control_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Ensure supplier financial management tables (`grns`, `grn_items`, `purchase_invoices`,
 * `supplier_payments`, `supplier_payment_allocations`) and PO partial-receiving columns exist.
 */
function ensure_supplier_finance_schema(mysqli $conn): void
{
    if (!empty($_SESSION['schema_supplier_finance_ok'])) {
        return;
    }
    try {
        // Ensure PO supports 'Partially Received' status & purchase_order_items has received_qty
        $resPoCol = $conn->query("SHOW COLUMNS FROM `purchase_orders` LIKE 'status'");
        if ($resPoCol && ($row = $resPoCol->fetch_assoc())) {
            if (strpos((string)$row['Type'], 'Partially Received') === false) {
                $conn->query("ALTER TABLE `purchase_orders` MODIFY COLUMN `status` ENUM('Draft', 'Ordered', 'Partially Received', 'Received', 'Cancelled') NOT NULL DEFAULT 'Draft'");
            }
            $resPoCol->free();
        }
        $resPoiCol = $conn->query("SHOW COLUMNS FROM `purchase_order_items` LIKE 'received_qty'");
        if ($resPoiCol && $resPoiCol->num_rows === 0) {
            $conn->query('ALTER TABLE `purchase_order_items` ADD COLUMN `received_qty` INT NOT NULL DEFAULT 0 AFTER `ordered_qty`');
            $conn->query("UPDATE `purchase_order_items` poi INNER JOIN `purchase_orders` po ON po.po_id = poi.po_id SET poi.received_qty = poi.ordered_qty WHERE po.status = 'Received'");
        }
        if ($resPoiCol) {
            $resPoiCol->free();
        }

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `grns` (
              `grn_id` INT NOT NULL AUTO_INCREMENT,
              `grn_no` VARCHAR(40) NOT NULL,
              `po_id` INT DEFAULT NULL,
              `sup_id` INT NOT NULL,
              `grn_date` DATE NOT NULL,
              `notes` VARCHAR(255) DEFAULT NULL,
              `created_by` VARCHAR(100) NOT NULL DEFAULT '',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`grn_id`),
              UNIQUE KEY `uq_grn_no` (`grn_no`),
              KEY `idx_grn_sup` (`sup_id`, `grn_date`),
              KEY `idx_grn_po` (`po_id`),
              CONSTRAINT `fk_grn_sup` FOREIGN KEY (`sup_id`) REFERENCES `suppliers` (`sup_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_grn_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`po_id`)
                ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `grn_items` (
              `grn_item_id` INT NOT NULL AUTO_INCREMENT,
              `grn_id` INT NOT NULL,
              `po_item_id` INT DEFAULT NULL,
              `med_id` INT NOT NULL,
              `batch_no` VARCHAR(60) NOT NULL,
              `mfg_date` DATE NOT NULL,
              `exp_date` DATE NOT NULL,
              `accepted_qty` INT NOT NULL DEFAULT 0,
              `rejected_qty` INT NOT NULL DEFAULT 0,
              `free_qty` INT NOT NULL DEFAULT 0,
              `mrp` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `purchase_rate` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `gst_percent` DECIMAL(5,2) NOT NULL DEFAULT 12.00,
              `discount_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `line_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `effective_unit_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `margin_pct` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
              PRIMARY KEY (`grn_item_id`),
              KEY `idx_grni_med` (`med_id`),
              CONSTRAINT `fk_grni_grn` FOREIGN KEY (`grn_id`) REFERENCES `grns` (`grn_id`)
                ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_grni_poi` FOREIGN KEY (`po_item_id`) REFERENCES `purchase_order_items` (`po_item_id`)
                ON DELETE SET NULL ON UPDATE CASCADE,
              CONSTRAINT `fk_grni_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `purchase_invoices` (
              `invoice_id` INT NOT NULL AUTO_INCREMENT,
              `sup_id` INT NOT NULL,
              `po_id` INT DEFAULT NULL,
              `grn_id` INT DEFAULT NULL,
              `supplier_bill_no` VARCHAR(60) NOT NULL,
              `bill_date` DATE NOT NULL,
              `due_date` DATE NOT NULL,
              `subtotal_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `gst_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `discount_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `freight_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `total_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `paid_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `status` ENUM('Unpaid', 'Partial', 'Paid') NOT NULL DEFAULT 'Unpaid',
              `notes` VARCHAR(255) DEFAULT NULL,
              `created_by` VARCHAR(100) NOT NULL DEFAULT '',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`invoice_id`),
              UNIQUE KEY `uq_sup_bill_no` (`sup_id`, `supplier_bill_no`),
              KEY `idx_pinv_sup_due` (`sup_id`, `due_date`, `status`),
              CONSTRAINT `fk_pinv_sup` FOREIGN KEY (`sup_id`) REFERENCES `suppliers` (`sup_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_pinv_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`po_id`)
                ON DELETE SET NULL ON UPDATE CASCADE,
              CONSTRAINT `fk_pinv_grn` FOREIGN KEY (`grn_id`) REFERENCES `grns` (`grn_id`)
                ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `supplier_payments` (
              `payment_id` INT NOT NULL AUTO_INCREMENT,
              `sup_id` INT NOT NULL,
              `payment_date` DATE NOT NULL,
              `payment_mode` ENUM('Cash', 'Bank', 'UPI', 'Cheque') NOT NULL DEFAULT 'Bank',
              `reference_no` VARCHAR(80) DEFAULT NULL,
              `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `unallocated_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `is_advance` TINYINT(1) NOT NULL DEFAULT 0,
              `notes` VARCHAR(255) DEFAULT NULL,
              `created_by` VARCHAR(100) NOT NULL DEFAULT '',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`payment_id`),
              KEY `idx_spay_sup_date` (`sup_id`, `payment_date`),
              CONSTRAINT `fk_spay_sup` FOREIGN KEY (`sup_id`) REFERENCES `suppliers` (`sup_id`)
                ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `supplier_payment_allocations` (
              `alloc_id` INT NOT NULL AUTO_INCREMENT,
              `payment_id` INT NOT NULL,
              `invoice_id` INT NOT NULL,
              `allocated_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`alloc_id`),
              KEY `idx_spa_pay` (`payment_id`),
              KEY `idx_spa_inv` (`invoice_id`),
              CONSTRAINT `fk_spa_pay` FOREIGN KEY (`payment_id`) REFERENCES `supplier_payments` (`payment_id`)
                ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_spa_inv` FOREIGN KEY (`invoice_id`) REFERENCES `purchase_invoices` (`invoice_id`)
                ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $_SESSION['schema_supplier_finance_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Ensure Customer CRM v2.10 schema exists (idempotent migration for existing installs):
 * - family_groups table & customer.anniversary_date / credit_limit / credit_due_days / family_id
 * - sales promo & credit_due_date columns
 * - loyalty_transactions expiry & remaining_points columns + 'Expire' enum value
 * - customer_credit_entries (Khata), chronic_refills, promotions, promotion_redemptions, invoice_share_tokens
 */
function ensure_customer_crm_schema(mysqli $conn): void
{
    if (!empty($_SESSION['schema_customer_crm_ok'])) {
        return;
    }

    try {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS `family_groups` (
              `family_id` INT NOT NULL AUTO_INCREMENT,
              `family_name` VARCHAR(120) NOT NULL,
              `head_c_id` INT DEFAULT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`family_id`),
              KEY `idx_fg_head` (`head_c_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $custCols = [
            'anniversary_date' => 'ALTER TABLE `customer` ADD COLUMN `anniversary_date` DATE DEFAULT NULL AFTER `date_of_birth`',
            'credit_limit' => 'ALTER TABLE `customer` ADD COLUMN `credit_limit` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `loyalty_points`',
            'credit_due_days' => 'ALTER TABLE `customer` ADD COLUMN `credit_due_days` INT NOT NULL DEFAULT 30 AFTER `credit_limit`',
            'family_id' => 'ALTER TABLE `customer` ADD COLUMN `family_id` INT DEFAULT NULL AFTER `credit_due_days`',
        ];
        foreach ($custCols as $col => $ddl) {
            $chk = $conn->query("SHOW COLUMNS FROM `customer` LIKE '" . $conn->real_escape_string($col) . "'");
            if (!$chk || $chk->num_rows === 0) {
                $conn->query($ddl);
            }
        }

        $saleCols = [
            'promo_id' => 'ALTER TABLE `sales` ADD COLUMN `promo_id` INT DEFAULT NULL AFTER `bill_discount_amt`',
            'promo_code' => 'ALTER TABLE `sales` ADD COLUMN `promo_code` VARCHAR(40) DEFAULT NULL AFTER `promo_id`',
            'promo_discount_amt' => 'ALTER TABLE `sales` ADD COLUMN `promo_discount_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `promo_code`',
            'promo_summary' => 'ALTER TABLE `sales` ADD COLUMN `promo_summary` VARCHAR(255) DEFAULT NULL AFTER `promo_discount_amt`',
            'credit_due_date' => 'ALTER TABLE `sales` ADD COLUMN `credit_due_date` DATE DEFAULT NULL AFTER `promo_summary`',
        ];
        foreach ($saleCols as $col => $ddl) {
            $chk = $conn->query("SHOW COLUMNS FROM `sales` LIKE '" . $conn->real_escape_string($col) . "'");
            if (!$chk || $chk->num_rows === 0) {
                $conn->query($ddl);
            }
        }

        $loyType = $conn->query("SHOW COLUMNS FROM `loyalty_transactions` LIKE 'tx_type'");
        if ($loyType && $row = $loyType->fetch_assoc()) {
            if (strpos((string)($row['Type'] ?? ''), 'Expire') === false) {
                $conn->query("ALTER TABLE `loyalty_transactions` MODIFY COLUMN `tx_type` ENUM('Earn','Redeem','Adjust','Expire') NOT NULL");
            }
        }
        $loyCols = [
            'remaining_points' => 'ALTER TABLE `loyalty_transactions` ADD COLUMN `remaining_points` INT NOT NULL DEFAULT 0 AFTER `points`',
            'expires_at' => 'ALTER TABLE `loyalty_transactions` ADD COLUMN `expires_at` DATE DEFAULT NULL AFTER `remaining_points`',
            'is_expired' => 'ALTER TABLE `loyalty_transactions` ADD COLUMN `is_expired` TINYINT(1) NOT NULL DEFAULT 0 AFTER `expires_at`',
        ];
        $addedLoyExpiry = false;
        foreach ($loyCols as $col => $ddl) {
            $chk = $conn->query("SHOW COLUMNS FROM `loyalty_transactions` LIKE '" . $conn->real_escape_string($col) . "'");
            if (!$chk || $chk->num_rows === 0) {
                $conn->query($ddl);
                $addedLoyExpiry = true;
            }
        }
        if ($addedLoyExpiry) {
            $conn->query(
                "UPDATE `loyalty_transactions`
                 SET `remaining_points` = GREATEST(0, `points`),
                     `expires_at` = DATE_ADD(DATE(`created_at`), INTERVAL 12 MONTH)
                 WHERE `tx_type` IN ('Earn', 'Adjust') AND `points` > 0 AND `expires_at` IS NULL"
            );
        }

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `customer_credit_entries` (
              `entry_id` INT NOT NULL AUTO_INCREMENT,
              `c_id` INT NOT NULL,
              `sale_id` INT DEFAULT NULL,
              `entry_type` ENUM('Charge', 'Payment', 'Adjustment') NOT NULL DEFAULT 'Charge',
              `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `payment_mode` ENUM('Credit', 'Cash', 'UPI', 'Card', 'Bank', 'Cheque') NOT NULL DEFAULT 'Credit',
              `reference_no` VARCHAR(100) DEFAULT NULL,
              `due_date` DATE DEFAULT NULL,
              `paid_amt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `status` ENUM('Unpaid', 'Partial', 'Paid', 'Settled') NOT NULL DEFAULT 'Unpaid',
              `notes` VARCHAR(255) DEFAULT NULL,
              `created_by` VARCHAR(100) NOT NULL DEFAULT '',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`entry_id`),
              KEY `idx_cce_cust_date` (`c_id`, `created_at`),
              KEY `idx_cce_overdue` (`entry_type`, `status`, `due_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `chronic_refills` (
              `refill_id` INT NOT NULL AUTO_INCREMENT,
              `c_id` INT NOT NULL,
              `sale_id` INT DEFAULT NULL,
              `med_id` INT NOT NULL,
              `med_name` VARCHAR(120) NOT NULL,
              `qty` INT NOT NULL DEFAULT 1,
              `interval_days` INT NOT NULL DEFAULT 30,
              `last_filled_date` DATE NOT NULL,
              `next_due_date` DATE NOT NULL,
              `last_reminded_at` DATETIME DEFAULT NULL,
              `status` ENUM('Active', 'Paused', 'Completed') NOT NULL DEFAULT 'Active',
              `notes` VARCHAR(255) DEFAULT NULL,
              `created_by` VARCHAR(100) NOT NULL DEFAULT '',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`refill_id`),
              KEY `idx_cref_due` (`status`, `next_due_date`),
              KEY `idx_cref_cust` (`c_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `promotions` (
              `promo_id` INT NOT NULL AUTO_INCREMENT,
              `code` VARCHAR(40) NOT NULL,
              `name` VARCHAR(120) NOT NULL,
              `promo_type` ENUM('percent', 'flat', 'bogo', 'free_item') NOT NULL DEFAULT 'percent',
              `discount_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `min_cart_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `scope_type` ENUM('all', 'category', 'medicine') NOT NULL DEFAULT 'all',
              `scope_value` VARCHAR(100) NOT NULL DEFAULT '',
              `free_med_id` INT DEFAULT NULL,
              `free_qty` INT NOT NULL DEFAULT 1,
              `valid_from` DATE NOT NULL,
              `valid_to` DATE NOT NULL,
              `max_uses` INT DEFAULT NULL,
              `per_customer_limit` INT NOT NULL DEFAULT 1,
              `used_count` INT NOT NULL DEFAULT 0,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `target_customer_id` INT DEFAULT NULL,
              `occasion_type` ENUM('general', 'birthday', 'anniversary') NOT NULL DEFAULT 'general',
              `created_by` VARCHAR(100) NOT NULL DEFAULT 'admin',
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`promo_id`),
              UNIQUE KEY `uq_promo_code` (`code`),
              KEY `idx_promo_active_dates` (`is_active`, `valid_from`, `valid_to`),
              KEY `idx_promo_target_cust` (`target_customer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `promotion_redemptions` (
              `redemption_id` INT NOT NULL AUTO_INCREMENT,
              `promo_id` INT NOT NULL,
              `sale_id` INT NOT NULL,
              `c_id` INT NOT NULL,
              `discount_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `free_item_note` VARCHAR(255) DEFAULT NULL,
              `redeemed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`redemption_id`),
              KEY `idx_pr_promo_cust` (`promo_id`, `c_id`),
              KEY `idx_pr_sale` (`sale_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $conn->query(
            "CREATE TABLE IF NOT EXISTS `invoice_share_tokens` (
              `token_id` INT NOT NULL AUTO_INCREMENT,
              `sale_id` INT NOT NULL,
              `token` CHAR(32) NOT NULL,
              `expires_at` DATETIME NOT NULL,
              `created_by` VARCHAR(100) NOT NULL DEFAULT '',
              `view_count` INT NOT NULL DEFAULT 0,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`token_id`),
              UNIQUE KEY `uq_ist_token` (`token`),
              KEY `idx_ist_sale_exp` (`sale_id`, `expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $_SESSION['schema_customer_crm_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if permissions prohibit DDL.
    }
}

/**
 * Run all idempotent v2.1 - v2.10 schema checks in one call.
 */
function ensure_pharmacy_upgrade_schema(mysqli $conn): void
{
    ensure_settings_table($conn);
    ensure_meds_gst_columns($conn);
    ensure_sales_gst_and_payments_schema($conn);
    ensure_audit_and_security_schema($conn);
    ensure_controlled_drug_schema($conn);
    ensure_clinical_profiles_schema($conn);
    ensure_notifications_schema($conn);
    ensure_substitutes_and_clinical_meds_schema($conn);
    ensure_stock_control_schema($conn);
    ensure_supplier_finance_schema($conn);
    ensure_customer_crm_schema($conn);
}

/**
 * Storage category helpers (Room Temp vs Cold Chain).
 */
function allowed_storage_categories(): array
{
    return ['Room Temp', 'Cold Chain'];
}

function normalize_storage_category($val): string
{
    $v = trim((string)$val);
    return $v === 'Cold Chain' ? 'Cold Chain' : 'Room Temp';
}

function storage_category_badge_html(string $category, bool $showRoomTemp = false): string
{
    $norm = normalize_storage_category($category);
    if ($norm === 'Cold Chain') {
        return '<span class="badge badge-cold-chain" title="Cold Chain Storage Required (2°C–8°C)">&#10052; Cold Chain</span>';
    }
    if ($showRoomTemp) {
        return '<span class="badge badge-neutral" title="Room Temperature Storage">Room Temp</span>';
    }
    return '';
}

/**
 * Parse a composition string like "Paracetamol 500mg" or "Dextromethorphan 10mg + Chlorpheniramine 2mg / 5ml"
 * into normalized [['salt' => string, 'strength' => string], ...] pairs.
 */
function parse_composition_to_salts(string $composition): array
{
    $clean = trim($composition);
    if ($clean === '') {
        return [];
    }
    // Strip trailing dosage base like "/ 5ml" when part of a syrup composition
    $clean = preg_replace('/\s*\/\s*\d+\s*ml\b/i', '', $clean) ?? $clean;
    $parts = preg_split('/\s*\+\s*/', $clean) ?: [];
    $out = [];
    $seen = [];

    foreach ($parts as $rawPart) {
        $p = trim($rawPart);
        if ($p === '') {
            continue;
        }
        // Normalize "Acetaminophen (Paracetamol) 500mg" -> "Paracetamol 500mg"
        if (preg_match('/acetaminophen\s*\(\s*paracetamol\s*\)/i', $p)) {
            $p = preg_replace('/acetaminophen\s*\(\s*paracetamol\s*\)/i', 'Paracetamol', $p) ?? $p;
        } else {
            // Remove parenthetical notes like "(NSAID)", "(Vitamin D3)"
            $p = preg_replace('/\([^)]*\)/', '', $p) ?? $p;
        }
        $p = trim(preg_replace('/\s+/', ' ', $p) ?? $p);
        if ($p === '') {
            continue;
        }

        $saltName = $p;
        $strength = '';
        if (preg_match('/^(.+?)\s+(\d+(?:\.\d+)?\s*(?:mg|mcg|g|gm|ml|iu|%|u)(?:\s*\/\s*\d*\s*(?:ml|g))?)$/i', $p, $m)) {
            $saltName = trim($m[1]);
            $strength = preg_replace('/\s+/', '', strtolower(trim($m[2]))) ?? trim($m[2]);
            // Keep uppercase IU for readability while comparisons normalize case
            $strength = preg_replace('/iu/i', 'IU', $strength) ?? $strength;
        }

        // Strip common pharmaceutical salt-form suffixes so generic & brand match cleanly
        $saltName = trim(preg_replace('/\b(trihydrate|hydrochloride|dihydrate|magnesium|sodium|potassium|hcl)\b/i', '', $saltName) ?? $saltName);
        $saltName = trim(preg_replace('/\s+/', ' ', $saltName) ?? $saltName);
        if ($saltName === '') {
            continue;
        }
        $saltTitle = mb_convert_case($saltName, MB_CASE_TITLE, 'UTF-8');
        $key = strtolower($saltTitle);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = [
            'salt' => mb_substr($saltTitle, 0, 120),
            'strength' => mb_substr($strength, 0, 40),
        ];
    }
    return $out;
}

/**
 * Synchronize normalized `salts` and `med_salts` rows for a medicine from its composition string.
 */
function sync_med_salts(mysqli $conn, int $medId, string $composition): void
{
    if ($medId <= 0) {
        return;
    }
    $pairs = parse_composition_to_salts($composition);

    $stmtDel = $conn->prepare('DELETE FROM med_salts WHERE med_id = ?');
    if ($stmtDel) {
        $stmtDel->bind_param('i', $medId);
        $stmtDel->execute();
        $stmtDel->close();
    }
    if (empty($pairs)) {
        return;
    }

    $stmtFind = $conn->prepare('SELECT salt_id FROM salts WHERE LOWER(salt_name) = LOWER(?) LIMIT 1');
    $stmtNewSalt = $conn->prepare('INSERT INTO salts (salt_name) VALUES (?)');
    $stmtLink = $conn->prepare(
        'INSERT INTO med_salts (med_id, salt_id, strength) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE strength = VALUES(strength)'
    );

    foreach ($pairs as $pair) {
        $sName = $pair['salt'];
        $strength = $pair['strength'];
        $saltId = 0;

        if ($stmtFind) {
            $stmtFind->bind_param('s', $sName);
            $stmtFind->execute();
            $row = $stmtFind->get_result()->fetch_assoc();
            if ($row) {
                $saltId = (int)$row['salt_id'];
            }
        }
        if ($saltId <= 0 && $stmtNewSalt) {
            $stmtNewSalt->bind_param('s', $sName);
            if ($stmtNewSalt->execute()) {
                $saltId = (int)$conn->insert_id;
            }
        }
        if ($saltId > 0 && $stmtLink) {
            $stmtLink->bind_param('iis', $medId, $saltId, $strength);
            $stmtLink->execute();
        }
    }

    if ($stmtFind) $stmtFind->close();
    if ($stmtNewSalt) $stmtNewSalt->close();
    if ($stmtLink) $stmtLink->close();
}

/**
 * Fetch normalized salts & strengths for a medicine.
 */
function get_med_salts(mysqli $conn, int $medId): array
{
    if ($medId <= 0) {
        return [];
    }
    ensure_substitutes_and_clinical_meds_schema($conn);
    $out = [];
    $stmt = $conn->prepare(
        'SELECT ms.salt_id, s.salt_name, ms.strength
         FROM med_salts ms
         INNER JOIN salts s ON s.salt_id = ms.salt_id
         WHERE ms.med_id = ?
         ORDER BY s.salt_name ASC'
    );
    if ($stmt) {
        $stmt->bind_param('i', $medId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $out[] = $r;
        }
        $stmt->close();
    }
    return $out;
}

/**
 * Check if a medicine is out of stock OR only has expired batches left on shelf.
 */
function medicine_availability_status(mysqli $conn, int $medId): array
{
    $stmt = $conn->prepare(
        'SELECT m.med_qty,
                (SELECT COUNT(*) FROM med_batches b WHERE b.med_id = m.med_id) AS total_batches,
                (SELECT COALESCE(SUM(b.batch_qty), 0) FROM med_batches b WHERE b.med_id = m.med_id AND b.batch_qty > 0 AND b.exp_date > CURDATE()) AS valid_batch_qty
         FROM meds m
         WHERE m.med_id = ?
         LIMIT 1'
    );
    if (!$stmt) {
        return ['available' => true, 'reason' => 'ok'];
    }
    $stmt->bind_param('i', $medId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return ['available' => false, 'reason' => 'not_found'];
    }
    if ((int)$row['med_qty'] <= 0) {
        return ['available' => false, 'reason' => 'out_of_stock'];
    }
    if ((int)$row['total_batches'] > 0 && (int)$row['valid_batch_qty'] <= 0) {
        return ['available' => false, 'reason' => 'expired'];
    }
    return ['available' => true, 'reason' => 'ok'];
}

/**
 * Find exact-match generic/brand substitutes sharing identical normalized (salt_id, strength) set.
 * Sorted by selling price (cheapest first), with customer savings and pharmacy gross margin %.
 */
function find_medicine_substitutes(mysqli $conn, int $medId, bool $inStockOnly = true): array
{
    if ($medId <= 0) {
        return [];
    }
    ensure_substitutes_and_clinical_meds_schema($conn);

    // Fetch source medicine price + normalized salt signature
    $stmtSrc = $conn->prepare(
        "SELECT m.med_id, m.med_price,
                (SELECT GROUP_CONCAT(CONCAT(ms.salt_id, ':', LOWER(REPLACE(TRIM(ms.strength), ' ', ''))) ORDER BY ms.salt_id ASC SEPARATOR '|')
                 FROM med_salts ms WHERE ms.med_id = m.med_id) AS salt_sig
         FROM meds m
         WHERE m.med_id = ?
         LIMIT 1"
    );
    if (!$stmtSrc) {
        return [];
    }
    $stmtSrc->bind_param('i', $medId);
    $stmtSrc->execute();
    $src = $stmtSrc->get_result()->fetch_assoc();
    $stmtSrc->close();

    if (!$src || empty($src['salt_sig'])) {
        return [];
    }

    $sourcePrice = round((float)$src['med_price'], 2);
    $sig = (string)$src['salt_sig'];

    $sql = "SELECT m.med_id, m.med_name, m.category, m.med_qty, m.med_price, m.mrp,
                   m.hsn_code, m.gst_percent, m.location_rack, m.composition,
                   m.manufacturer, m.pack_size, m.dosage_form, m.storage_category,
                   COALESCE(m.drug_schedule, 'OTC') AS drug_schedule, m.requires_rx,
                   (SELECT COUNT(*) FROM med_batches b WHERE b.med_id = m.med_id) AS total_batches,
                   (SELECT COALESCE(SUM(b.batch_qty), 0) FROM med_batches b WHERE b.med_id = m.med_id AND b.batch_qty > 0 AND b.exp_date > CURDATE()) AS valid_batch_qty,
                   (SELECT b.batch_no FROM med_batches b WHERE b.med_id = m.med_id AND b.batch_qty > 0 AND b.exp_date > CURDATE() ORDER BY b.exp_date ASC LIMIT 1) AS next_batch,
                   (SELECT b.exp_date FROM med_batches b WHERE b.med_id = m.med_id AND b.batch_qty > 0 AND b.exp_date > CURDATE() ORDER BY b.exp_date ASC LIMIT 1) AS next_exp,
                   (SELECT ROUND(SUM(b.batch_qty * b.unit_cost) / NULLIF(SUM(b.batch_qty), 0), 2)
                    FROM med_batches b WHERE b.med_id = m.med_id AND b.batch_qty > 0 AND b.unit_cost > 0) AS active_unit_cost,
                   (SELECT ROUND(p.p_cost / NULLIF(p.p_qty, 0), 2)
                    FROM purchase p WHERE p.med_id = m.med_id AND p.p_qty > 0 ORDER BY p.pur_date DESC LIMIT 1) AS last_pur_cost
            FROM meds m
            INNER JOIN (
                SELECT med_id,
                       GROUP_CONCAT(CONCAT(salt_id, ':', LOWER(REPLACE(TRIM(strength), ' ', ''))) ORDER BY salt_id ASC SEPARATOR '|') AS sig
                FROM med_salts
                GROUP BY med_id
                HAVING sig = ?
            ) eq ON eq.med_id = m.med_id
            WHERE m.med_id <> ?";

    if ($inStockOnly) {
        $sql .= ' AND m.med_qty > 0';
    }
    $sql .= ' ORDER BY m.med_price ASC, m.med_qty DESC, m.med_name ASC';

    $subs = [];
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param('si', $sig, $medId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            // Exclude expired-only stock when inStockOnly is true
            if ($inStockOnly && (int)$r['total_batches'] > 0 && (int)$r['valid_batch_qty'] <= 0) {
                continue;
            }
            $altPrice = round((float)$r['med_price'], 2);
            $gstRate = (float)($r['gst_percent'] ?? 0);
            $netPrice = $gstRate > 0 ? round($altPrice / (1.0 + ($gstRate / 100.0)), 2) : $altPrice;
            $unitCost = ($r['active_unit_cost'] !== null && (float)$r['active_unit_cost'] > 0)
                ? (float)$r['active_unit_cost']
                : (($r['last_pur_cost'] !== null && (float)$r['last_pur_cost'] > 0) ? (float)$r['last_pur_cost'] : round($altPrice * 0.65, 2));
            $marginPct = $netPrice > 0 ? round((($netPrice - $unitCost) / $netPrice) * 100.0, 1) : 0.0;
            $savingsAmt = round($sourcePrice - $altPrice, 2);
            $savingsPct = $sourcePrice > 0 ? round(($savingsAmt / $sourcePrice) * 100.0, 1) : 0.0;

            $r['med_id'] = (int)$r['med_id'];
            $r['med_qty'] = (int)$r['med_qty'];
            $r['med_price'] = $altPrice;
            $r['mrp'] = (float)$r['mrp'] > 0 ? round((float)$r['mrp'], 2) : $altPrice;
            $r['unit_cost'] = $unitCost;
            $r['margin_pct'] = $marginPct;
            $r['savings_amount'] = $savingsAmt;
            $r['savings_pct'] = $savingsPct;
            $r['requires_rx'] = (int)$r['requires_rx'] === 1;
            $subs[] = $r;
        }
        $stmt->close();
    }
    return $subs;
}

/**
 * Alert types catalog for the Notification Center, preferences, and daily CLI cron.
 */
function notification_alert_types(string $role = 'admin'): array
{
    $all = [
        'low_stock' => [
            'label' => 'Low-Stock Alerts',
            'description' => 'Medicines at or below their minimum stock threshold.',
            'badge' => 'badge-warning',
            'roles' => ['admin', 'pharmacist'],
            'default_in_app' => true,
            'default_email' => true,
        ],
        'near_expiry' => [
            'label' => 'Near-Expiry Batches (30 / 60 / 90 Days)',
            'description' => 'In-stock batches expiring within 30, 60, or 90 days.',
            'badge' => 'badge-warning',
            'roles' => ['admin', 'pharmacist'],
            'default_in_app' => true,
            'default_email' => true,
        ],
        'expired_stock' => [
            'label' => 'Expired Stock Still on Shelf',
            'description' => 'Critical alert when expired batches still have quantity > 0.',
            'badge' => 'badge-danger',
            'roles' => ['admin', 'pharmacist'],
            'default_in_app' => true,
            'default_email' => true,
        ],
        'po_overdue' => [
            'label' => 'Overdue Purchase Orders',
            'description' => 'Draft or Ordered supplier POs past their expected delivery date.',
            'badge' => 'badge-danger',
            'roles' => ['admin'],
            'default_in_app' => true,
            'default_email' => true,
        ],
        'rx_pending' => [
            'label' => 'Prescriptions Pending > 24 Hours',
            'description' => 'Uploaded prescriptions waiting for verification for over 24 hours.',
            'badge' => 'badge-info',
            'roles' => ['admin', 'pharmacist'],
            'default_in_app' => true,
            'default_email' => true,
        ],
        'refill_due' => [
            'label' => 'Customer Refills Due',
            'description' => 'Chronic-care or repeat patients due for their next medication refill.',
            'badge' => 'badge-info',
            'roles' => ['admin', 'pharmacist'],
            'default_in_app' => true,
            'default_email' => true,
        ],
    ];

    $out = [];
    foreach ($all as $key => $meta) {
        if ($role === 'all' || in_array($role, $meta['roles'], true)) {
            $out[$key] = $meta;
        }
    }
    return $out;
}

function notification_type_badge_class(string $type): string
{
    $map = [
        'expired_stock' => 'badge-danger',
        'po_overdue' => 'badge-danger',
        'low_stock' => 'badge-warning',
        'near_expiry' => 'badge-warning',
        'rx_pending' => 'badge-info',
        'refill_due' => 'badge-info',
        'system' => 'badge-neutral',
    ];
    return $map[$type] ?? 'badge-neutral';
}

function notification_type_label(string $type): string
{
    $map = [
        'expired_stock' => 'Expired Stock',
        'po_overdue' => 'Overdue PO',
        'low_stock' => 'Low Stock',
        'near_expiry' => 'Near Expiry',
        'rx_pending' => 'Rx Pending',
        'refill_due' => 'Refill Due',
        'system' => 'System',
    ];
    return $map[$type] ?? ucfirst(str_replace('_', ' ', $type));
}

/**
 * Load notification preferences for a user merged over defaults.
 */
function get_user_notification_preferences(mysqli $conn, string $role, int $userId): array
{
    ensure_notifications_schema($conn);
    $catalog = notification_alert_types($role);
    $prefs = [];
    foreach ($catalog as $type => $meta) {
        $prefs[$type] = [
            'in_app' => (bool)$meta['default_in_app'],
            'email' => (bool)$meta['default_email'],
        ];
    }

    if (!in_array($role, ['admin', 'pharmacist'], true) || $userId <= 0) {
        return $prefs;
    }

    $stmt = $conn->prepare(
        'SELECT alert_type, in_app_enabled, email_enabled
         FROM notification_preferences
         WHERE user_role = ? AND user_id = ?'
    );
    if ($stmt) {
        $stmt->bind_param('si', $role, $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $t = (string)$row['alert_type'];
            if (isset($prefs[$t])) {
                $prefs[$t] = [
                    'in_app' => ((int)$row['in_app_enabled'] === 1),
                    'email' => ((int)$row['email_enabled'] === 1),
                ];
            }
        }
        $stmt->close();
    }
    return $prefs;
}

/**
 * Persist notification preferences for the signed-in user atomically.
 */
function save_user_notification_preferences(mysqli $conn, string $role, int $userId, array $prefs): void
{
    if (!in_array($role, ['admin', 'pharmacist'], true) || $userId <= 0) {
        return;
    }
    ensure_notifications_schema($conn);
    $allowed = notification_alert_types($role);

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare(
            'INSERT INTO notification_preferences (user_role, user_id, alert_type, in_app_enabled, email_enabled)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE in_app_enabled = VALUES(in_app_enabled), email_enabled = VALUES(email_enabled)'
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare notification preferences update.');
        }
        foreach ($allowed as $type => $_meta) {
            $inApp = !empty($prefs[$type]['in_app']) ? 1 : 0;
            $email = !empty($prefs[$type]['email']) ? 1 : 0;
            $stmt->bind_param('sisii', $role, $userId, $type, $inApp, $email);
            $stmt->execute();
        }
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Insert a notification deduplicated per (user_role, user_id, dedupe_key, alert_date).
 * Returns true if a new notification row was inserted, false if already existed today.
 */
function create_notification_once(
    mysqli $conn,
    string $userRole,
    ?int $userId,
    string $type,
    string $title,
    string $message,
    ?string $link = null,
    ?string $dedupeKey = null,
    ?string $alertDate = null
): bool {
    ensure_notifications_schema($conn);
    if (!in_array($userRole, ['admin', 'pharmacist', 'all'], true)) {
        $userRole = 'admin';
    }
    $today = $alertDate ?: date('Y-m-d');
    $cleanDedupe = $dedupeKey !== null ? substr(trim($dedupeKey), 0, 120) : null;

    if ($cleanDedupe !== null && $cleanDedupe !== '') {
        if ($userId === null) {
            $stmtChk = $conn->prepare(
                'SELECT id FROM notifications
                 WHERE user_role = ? AND user_id IS NULL AND dedupe_key = ? AND alert_date = ?
                 LIMIT 1'
            );
            if ($stmtChk) {
                $stmtChk->bind_param('sss', $userRole, $cleanDedupe, $today);
                $stmtChk->execute();
                $exists = (bool)$stmtChk->get_result()->fetch_assoc();
                $stmtChk->close();
                if ($exists) {
                    return false;
                }
            }
        } else {
            $stmtChk = $conn->prepare(
                'SELECT id FROM notifications
                 WHERE user_role = ? AND user_id = ? AND dedupe_key = ? AND alert_date = ?
                 LIMIT 1'
            );
            if ($stmtChk) {
                $stmtChk->bind_param('siss', $userRole, $userId, $cleanDedupe, $today);
                $stmtChk->execute();
                $exists = (bool)$stmtChk->get_result()->fetch_assoc();
                $stmtChk->close();
                if ($exists) {
                    return false;
                }
            }
        }
    }

    $cleanType = substr(trim($type), 0, 40);
    $cleanTitle = mb_substr(trim($title), 0, 160);
    $cleanLink = $link !== null && trim($link) !== '' ? substr(trim($link), 0, 255) : null;

    $stmtIns = $conn->prepare(
        'INSERT INTO notifications (user_role, user_id, type, title, message, link, dedupe_key, alert_date, is_read)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)'
    );
    if (!$stmtIns) {
        return false;
    }
    $stmtIns->bind_param('sissssss', $userRole, $userId, $cleanType, $cleanTitle, $message, $cleanLink, $cleanDedupe, $today);
    $ok = $stmtIns->execute();
    $stmtIns->close();
    return $ok;
}

/**
 * Fetch notifications visible to the signed-in user, honoring their in-app preferences.
 */
function fetch_user_notifications(
    mysqli $conn,
    string $role,
    int $userId,
    int $limit = 20,
    bool $unreadOnly = false,
    string $typeFilter = ''
): array {
    ensure_notifications_schema($conn);
    $prefs = get_user_notification_preferences($conn, $role, $userId);
    $disabledTypes = [];
    foreach ($prefs as $t => $cfg) {
        if (empty($cfg['in_app'])) {
            $disabledTypes[] = $t;
        }
    }

    $limit = max(1, min(100, $limit));
    $where = ["((user_role = ? AND (user_id IS NULL OR user_id = ?)) OR (user_role = 'all' AND user_id IS NULL))"];
    $types = 'si';
    $params = [$role, $userId];

    if ($unreadOnly) {
        $where[] = 'is_read = 0';
    }
    if ($typeFilter !== '') {
        $where[] = 'type = ?';
        $types .= 's';
        $params[] = $typeFilter;
    }
    if (!empty($disabledTypes)) {
        $ph = implode(',', array_fill(0, count($disabledTypes), '?'));
        $where[] = "type NOT IN ($ph)";
        $types .= str_repeat('s', count($disabledTypes));
        foreach ($disabledTypes as $dt) {
            $params[] = $dt;
        }
    }

    $sql = 'SELECT id, user_role, user_id, type, title, message, link, is_read, created_at
            FROM notifications
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY is_read ASC, created_at DESC, id DESC
            LIMIT ?';
    $types .= 'i';
    $params[] = $limit;

    $rows = [];
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
    }
    return $rows;
}

/**
 * Count unread notifications visible to the signed-in user (honoring in-app preferences).
 */
function count_unread_notifications(mysqli $conn, string $role, int $userId): int
{
    ensure_notifications_schema($conn);
    $prefs = get_user_notification_preferences($conn, $role, $userId);
    $disabledTypes = [];
    foreach ($prefs as $t => $cfg) {
        if (empty($cfg['in_app'])) {
            $disabledTypes[] = $t;
        }
    }

    $where = [
        "((user_role = ? AND (user_id IS NULL OR user_id = ?)) OR (user_role = 'all' AND user_id IS NULL))",
        'is_read = 0',
    ];
    $types = 'si';
    $params = [$role, $userId];
    if (!empty($disabledTypes)) {
        $ph = implode(',', array_fill(0, count($disabledTypes), '?'));
        $where[] = "type NOT IN ($ph)";
        $types .= str_repeat('s', count($disabledTypes));
        foreach ($disabledTypes as $dt) {
            $params[] = $dt;
        }
    }

    $sql = 'SELECT COUNT(*) AS cnt FROM notifications WHERE ' . implode(' AND ', $where);
    $stmt = $conn->prepare($sql);
    $cnt = 0;
    if ($stmt) {
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $cnt = (int)($stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $stmt->close();
    }
    return $cnt;
}

/**
 * Mark a single notification as read if and only if it belongs to the user/role (IDOR-safe).
 */
function mark_notification_read(mysqli $conn, int $notifId, string $role, int $userId): bool
{
    if ($notifId <= 0) {
        return false;
    }
    ensure_notifications_schema($conn);
    $stmt = $conn->prepare(
        "UPDATE notifications
         SET is_read = 1
         WHERE id = ?
           AND ((user_role = ? AND (user_id IS NULL OR user_id = ?)) OR (user_role = 'all' AND user_id IS NULL))
         LIMIT 1"
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('isi', $notifId, $role, $userId);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $affected > 0;
}

/**
 * Mark all notifications visible to the user/role as read.
 */
function mark_all_notifications_read(mysqli $conn, string $role, int $userId): int
{
    ensure_notifications_schema($conn);
    $stmt = $conn->prepare(
        "UPDATE notifications
         SET is_read = 1
         WHERE is_read = 0
           AND ((user_role = ? AND (user_id IS NULL OR user_id = ?)) OR (user_role = 'all' AND user_id IS NULL))"
    );
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('si', $role, $userId);
    $stmt->execute();
    $affected = max(0, (int)$stmt->affected_rows);
    $stmt->close();
    return $affected;
}

/**
 * Allowed blood group options for patient clinical profiles.
 */
function allowed_blood_groups(): array
{
    return ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
}

/**
 * Fetch structured allergy entries for a customer from `customer_allergies`.
 */
function get_customer_allergies(mysqli $conn, int $customerId): array
{
    if ($customerId <= 0) {
        return [];
    }
    ensure_clinical_profiles_schema($conn);
    $list = [];
    $stmt = $conn->prepare(
        "SELECT allergy_id, c_id, ingredient, severity, reaction_notes, created_at
         FROM customer_allergies
         WHERE c_id = ?
         ORDER BY FIELD(severity, 'Severe', 'Moderate', 'Mild'), ingredient ASC"
    );
    if ($stmt) {
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $list[] = $row;
        }
        $stmt->close();
    }
    return $list;
}

/**
 * Screen cart items against a customer's structured allergies (`customer_allergies`)
 * and free-text `customer.known_allergies` (matching against `composition` and `med_name`).
 */
function check_customer_allergies(mysqli $conn, int $customerId, array $items): array
{
    if ($customerId <= 0 || empty($items)) {
        return [];
    }
    ensure_clinical_profiles_schema($conn);

    $allergens = [];
    $seenLower = [];

    foreach (get_customer_allergies($conn, $customerId) as $row) {
        $ing = trim((string)$row['ingredient']);
        if ($ing === '') {
            continue;
        }
        $lk = strtolower($ing);
        $seenLower[$lk] = true;
        $allergens[] = [
            'ingredient' => $ing,
            'severity' => (string)($row['severity'] ?: 'Moderate'),
            'reaction_notes' => (string)($row['reaction_notes'] ?? ''),
            'source' => 'structured',
        ];
    }

    // Also inspect comma/semicolon-separated keywords in customer.known_allergies
    $stmtCust = $conn->prepare('SELECT known_allergies FROM customer WHERE c_id = ? LIMIT 1');
    if ($stmtCust) {
        $stmtCust->bind_param('i', $customerId);
        $stmtCust->execute();
        $cRow = $stmtCust->get_result()->fetch_assoc();
        $stmtCust->close();
        $rawKnown = trim((string)($cRow['known_allergies'] ?? ''));
        if ($rawKnown !== '') {
            $parts = preg_split('/[,;\r\n]+/', $rawKnown) ?: [];
            foreach ($parts as $part) {
                $term = trim($part);
                if (strlen($term) < 3) {
                    continue;
                }
                $lk = strtolower($term);
                if (isset($seenLower[$lk])) {
                    continue;
                }
                $seenLower[$lk] = true;
                $allergens[] = [
                    'ingredient' => $term,
                    'severity' => 'Moderate',
                    'reaction_notes' => 'Recorded in patient known allergies profile',
                    'source' => 'profile',
                ];
            }
        }
    }

    if (empty($allergens)) {
        return [];
    }

    // Resolve composition & med_name for items if missing from caller payload
    $missingIds = [];
    foreach ($items as $it) {
        $mid = (int)($it['med_id'] ?? 0);
        if ($mid > 0 && (!isset($it['composition']) || !isset($it['med_name']))) {
            $missingIds[$mid] = true;
        }
    }
    $medInfoMap = [];
    if (!empty($missingIds)) {
        $ids = array_keys($missingIds);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('i', count($ids));
        $stmtM = $conn->prepare("SELECT med_id, med_name, composition FROM meds WHERE med_id IN ($placeholders)");
        if ($stmtM) {
            $stmtM->bind_param($types, ...$ids);
            $stmtM->execute();
            $rM = $stmtM->get_result();
            while ($mRow = $rM->fetch_assoc()) {
                $medInfoMap[(int)$mRow['med_id']] = $mRow;
            }
            $stmtM->close();
        }
    }

    $conflicts = [];
    $dedupe = [];
    foreach ($items as $it) {
        $mid = (int)($it['med_id'] ?? 0);
        $mName = (string)($it['med_name'] ?? ($medInfoMap[$mid]['med_name'] ?? ('Med #' . $mid)));
        $comp = (string)($it['composition'] ?? ($medInfoMap[$mid]['composition'] ?? ''));
        $haystack = strtolower(trim($mName . ' ' . $comp));
        if ($haystack === '') {
            continue;
        }

        foreach ($allergens as $al) {
            $needle = strtolower($al['ingredient']);
            if ($needle !== '' && strpos($haystack, $needle) !== false) {
                $key = $mid . '|' . $needle;
                if (isset($dedupe[$key])) {
                    continue;
                }
                $dedupe[$key] = true;
                $conflicts[] = [
                    'med_id' => $mid,
                    'med_name' => $mName,
                    'composition' => $comp,
                    'ingredient' => $al['ingredient'],
                    'severity' => $al['severity'],
                    'reaction_notes' => $al['reaction_notes'],
                    'source' => $al['source'],
                ];
            }
        }
    }

    $sevRank = ['Severe' => 0, 'Moderate' => 1, 'Mild' => 2];
    usort($conflicts, function (array $a, array $b) use ($sevRank): int {
        $ra = $sevRank[$a['severity']] ?? 1;
        $rb = $sevRank[$b['severity']] ?? 1;
        return $ra !== $rb ? ($ra <=> $rb) : strcmp($a['med_name'], $b['med_name']);
    });

    return $conflicts;
}

/**
 * Allowed Indian Drugs & Cosmetics Act / NDPS schedules.
 */
function allowed_drug_schedules(): array
{
    return ['OTC', 'G', 'H', 'H1', 'X', 'NDPS'];
}

function normalize_drug_schedule($schedule): string
{
    $val = strtoupper(trim((string)$schedule));
    return in_array($val, allowed_drug_schedules(), true) ? $val : 'OTC';
}

/**
 * Returns true if schedule legally requires a verified prescription (H, H1, X, NDPS).
 */
function is_rx_required_schedule(string $schedule): bool
{
    return in_array(strtoupper(trim($schedule)), ['H', 'H1', 'X', 'NDPS'], true);
}

/**
 * Returns true if schedule requires statutory controlled-drug register logging (H1, X, NDPS).
 */
function is_controlled_register_schedule(string $schedule): bool
{
    return in_array(strtoupper(trim($schedule)), ['H1', 'X', 'NDPS'], true);
}

/**
 * Render consistent accessible badges (Rx, H, H1, X, NDPS, G) for inventory, batches, and POS.
 */
function drug_schedule_badge_html(string $schedule, bool $requiresRx = false, bool $showOtc = false): string
{
    $sched = normalize_drug_schedule($schedule);
    $needsRx = $requiresRx || is_rx_required_schedule($sched);
    $parts = [];

    if ($needsRx) {
        $parts[] = '<span class="badge badge-info" title="Valid Prescription Required">Rx</span>';
    }

    if ($sched === 'NDPS') {
        $parts[] = '<span class="badge badge-schedule-ndps" title="NDPS Act Narcotic / Psychotropic Controlled Substance">NDPS</span>';
    } elseif ($sched === 'X') {
        $parts[] = '<span class="badge badge-schedule-x" title="Schedule X Controlled Substance">Schedule X</span>';
    } elseif ($sched === 'H1') {
        $parts[] = '<span class="badge badge-schedule-h1" title="Schedule H1 (Register Required)">H1</span>';
    } elseif ($sched === 'H') {
        $parts[] = '<span class="badge badge-schedule-h" title="Schedule H Prescription Drug">H</span>';
    } elseif ($sched === 'G') {
        $parts[] = '<span class="badge badge-neutral" title="Schedule G (Medical Supervision)">G</span>';
    } elseif ($showOtc) {
        $parts[] = '<span class="badge badge-success" title="Over The Counter">OTC</span>';
    }

    return implode(' ', $parts);
}

/**
 * Recursively redact sensitive credential keys before storing JSON in audit_log.
 */
function audit_sanitize_payload($data)
{
    if (!is_array($data)) {
        return $data;
    }
    $sensitive = [
        'password', 'a_password', 'e_pass', 'pwd', 'new_password', 'current_password',
        'confirm_password', 'totp_secret', 'totp_backup_codes', 'session_token', 'csrf_token',
        'smtp_password',
    ];
    $out = [];
    foreach ($data as $k => $v) {
        $lk = strtolower((string)$k);
        if (in_array($lk, $sensitive, true)) {
            $out[$k] = '[REDACTED]';
        } elseif (is_array($v)) {
            $out[$k] = audit_sanitize_payload($v);
        } else {
            $out[$k] = $v;
        }
    }
    return $out;
}

/**
 * Append a structured event to `audit_log` with JSON old/new snapshots, IP, and User-Agent.
 */
function audit_log(
    string $action,
    string $entity,
    $id = null,
    $old = null,
    $new = null,
    ?mysqli $conn = null,
    ?array $actorOverride = null
): void {
    $db = $conn ?? ($GLOBALS['conn'] ?? null);
    if (!($db instanceof mysqli)) {
        return;
    }
    try {
        ensure_audit_and_security_schema($db);

        if ($actorOverride !== null) {
            $userId = isset($actorOverride['user_id']) && $actorOverride['user_id'] !== null ? (int)$actorOverride['user_id'] : null;
            $role = (string)($actorOverride['role'] ?? 'guest');
        } else {
            $sessRole = (string)($_SESSION['role'] ?? '');
            if ($sessRole === 'admin') {
                $userId = (int)($_SESSION['admin_id'] ?? 1);
                $role = 'admin';
            } elseif ($sessRole === 'pharmacist') {
                $userId = (int)($_SESSION['user'] ?? 0);
                $role = 'pharmacist';
            } else {
                $userId = null;
                $role = 'guest';
            }
        }

        $entityIdStr = ($id !== null && $id !== '') ? substr((string)$id, 0, 64) : null;
        $oldJson = $old !== null ? json_encode(audit_sanitize_payload($old), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $newJson = $new !== null ? json_encode(audit_sanitize_payload($new), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        if ($oldJson === false) {
            $oldJson = null;
        }
        if ($newJson === false) {
            $newJson = null;
        }

        $ip = function_exists('get_client_ip') ? get_client_ip() : substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $act = substr(trim($action), 0, 64);
        $ent = substr(trim($entity), 0, 50);

        $stmt = $db->prepare(
            'INSERT INTO `audit_log` (`user_id`, `role`, `action`, `entity_type`, `entity_id`, `old_value`, `new_value`, `ip`, `user_agent`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if ($stmt) {
            $stmt->bind_param('issssssss', $userId, $role, $act, $ent, $entityIdStr, $oldJson, $newJson, $ip, $ua);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        // Never disrupt business operations if audit logging encounters a transient DB issue.
    }
}

/**
 * Load all pharmacy settings merged over defaults and initialize currency symbol.
 */
function get_pharmacy_settings(mysqli $conn, bool $refresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }

    ensure_settings_table($conn);
    $settings = default_pharmacy_settings();
    try {
        $res = $conn->query('SELECT `setting_key`, `setting_value` FROM `settings`');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $k = (string)$row['setting_key'];
                if (array_key_exists($k, $settings)) {
                    $settings[$k] = (string)$row['setting_value'];
                }
            }
            $res->free();
        }
    } catch (Throwable $e) {
        // Keep defaults on error.
    }

    if (function_exists('set_currency_symbol')) {
        set_currency_symbol($settings['currency_symbol'] ?? '₹');
    }

    $cache = $settings;
    return $cache;
}

function get_setting(mysqli $conn, string $key, string $default = ''): string
{
    $all = get_pharmacy_settings($conn);
    return isset($all[$key]) ? (string)$all[$key] : $default;
}

/**
 * Persist pharmacy settings atomically using prepared statements.
 */
function save_pharmacy_settings(mysqli $conn, array $values): void
{
    ensure_settings_table($conn);
    $allowed = array_keys(default_pharmacy_settings());

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare(
            'INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)'
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare settings update.');
        }
        foreach ($values as $key => $val) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $strVal = (string)$val;
            $stmt->bind_param('ss', $key, $strVal);
            $stmt->execute();
        }
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    // Refresh static cache and global currency symbol
    get_pharmacy_settings($conn, true);
}

/**
 * Allowed Indian GST rate slabs for pharmacy goods.
 */
function allowed_gst_rates(): array
{
    return [0.0, 5.0, 12.0, 18.0, 28.0];
}

function normalize_gst_rate($rate): float
{
    $val = round((float)$rate, 2);
    foreach (allowed_gst_rates() as $allowed) {
        if (abs($val - $allowed) < 0.001) {
            return $allowed;
        }
    }
    return 12.0;
}

/**
 * Allowed payment modes for POS split payments.
 */
function allowed_payment_modes(): array
{
    return ['Cash', 'UPI', 'Card', 'Credit'];
}

/**
 * Compute tax-inclusive GST breakdown (intra-state CGST + SGST) for a line amount.
 * Guarantee: taxable + cgst + sgst === round(grossAmount, 2).
 */
function calculate_line_gst_inclusive(float $grossAmount, float $gstPercent): array
{
    $gross = max(0.0, round($grossAmount, 2));
    $rate = max(0.0, round($gstPercent, 2));
    if ($gross <= 0.0 || $rate <= 0.0) {
        return [
            'gross' => $gross,
            'gst_percent' => $rate,
            'taxable' => $gross,
            'gst_total' => 0.0,
            'cgst' => 0.0,
            'sgst' => 0.0,
        ];
    }

    $taxable = round($gross / (1.0 + ($rate / 100.0)), 2, PHP_ROUND_HALF_UP);
    $gstTotal = round($gross - $taxable, 2, PHP_ROUND_HALF_UP);
    $cgst = round($gstTotal / 2.0, 2, PHP_ROUND_HALF_UP);
    $sgst = round($gstTotal - $cgst, 2, PHP_ROUND_HALF_UP);

    return [
        'gross' => $gross,
        'gst_percent' => $rate,
        'taxable' => $taxable,
        'gst_total' => $gstTotal,
        'cgst' => $cgst,
        'sgst' => $sgst,
    ];
}

/**
 * Compute complete invoice GST, bill discount, loyalty discount, round-off, and per-rate summary.
 * Matches the `TOTAL_AMT` MySQL stored procedure identically.
 */
function calculate_invoice_totals(
    array $items,
    string $billDiscountType = 'none',
    float $billDiscountValue = 0.0,
    float $loyaltyDiscount = 0.0,
    float $promoDiscountAmt = 0.0
): array {
    $subtotal = 0.0;
    foreach ($items as $it) {
        $subtotal += (float)($it['tot_price'] ?? 0);
    }
    $subtotal = round($subtotal, 2, PHP_ROUND_HALF_UP);

    if (!in_array($billDiscountType, ['none', 'percent', 'amount'], true)) {
        $billDiscountType = 'none';
    }
    $billDiscountValue = max(0.0, round($billDiscountValue, 2, PHP_ROUND_HALF_UP));

    if ($billDiscountType === 'percent') {
        $cappedPct = min(100.0, $billDiscountValue);
        $billDiscountAmt = min($subtotal, round(($subtotal * $cappedPct) / 100.0, 2, PHP_ROUND_HALF_UP));
    } elseif ($billDiscountType === 'amount') {
        $billDiscountAmt = min($subtotal, $billDiscountValue);
    } else {
        $billDiscountValue = 0.0;
        $billDiscountAmt = 0.0;
    }

    $promoDiscountAmt = min(max(0.0, round($promoDiscountAmt, 2, PHP_ROUND_HALF_UP)), max(0.0, round($subtotal - $billDiscountAmt, 2, PHP_ROUND_HALF_UP)));
    $totalCommercialDisc = min($subtotal, round($billDiscountAmt + $promoDiscountAmt, 2, PHP_ROUND_HALF_UP));
    $ratio = $subtotal > 0.0 ? (($subtotal - $totalCommercialDisc) / $subtotal) : 1.0;

    $totalTaxable = 0.0;
    $totalCgst = 0.0;
    $totalSgst = 0.0;
    $rateSummary = [];
    $computedLines = [];

    foreach ($items as $it) {
        $lineGross = round((float)($it['tot_price'] ?? 0), 2, PHP_ROUND_HALF_UP);
        $lineRate = round((float)($it['gst_percent'] ?? 0), 2, PHP_ROUND_HALF_UP);
        $effGross = round($lineGross * $ratio, 2, PHP_ROUND_HALF_UP);
        $gst = calculate_line_gst_inclusive($effGross, $lineRate);

        $totalTaxable = round($totalTaxable + $gst['taxable'], 2, PHP_ROUND_HALF_UP);
        $totalCgst = round($totalCgst + $gst['cgst'], 2, PHP_ROUND_HALF_UP);
        $totalSgst = round($totalSgst + $gst['sgst'], 2, PHP_ROUND_HALF_UP);

        $rateKey = number_format($lineRate, 2, '.', '');
        if (!isset($rateSummary[$rateKey])) {
            $rateSummary[$rateKey] = [
                'gst_percent' => $lineRate,
                'cgst_rate' => round($lineRate / 2.0, 2),
                'sgst_rate' => round($lineRate / 2.0, 2),
                'taxable' => 0.0,
                'cgst' => 0.0,
                'sgst' => 0.0,
                'total_tax' => 0.0,
                'total_value' => 0.0,
            ];
        }
        $rateSummary[$rateKey]['taxable'] = round($rateSummary[$rateKey]['taxable'] + $gst['taxable'], 2, PHP_ROUND_HALF_UP);
        $rateSummary[$rateKey]['cgst'] = round($rateSummary[$rateKey]['cgst'] + $gst['cgst'], 2, PHP_ROUND_HALF_UP);
        $rateSummary[$rateKey]['sgst'] = round($rateSummary[$rateKey]['sgst'] + $gst['sgst'], 2, PHP_ROUND_HALF_UP);
        $rateSummary[$rateKey]['total_tax'] = round($rateSummary[$rateKey]['total_tax'] + $gst['gst_total'], 2, PHP_ROUND_HALF_UP);
        $rateSummary[$rateKey]['total_value'] = round($rateSummary[$rateKey]['total_value'] + $effGross, 2, PHP_ROUND_HALF_UP);

        $it['eff_gross'] = $effGross;
        $it['taxable_amt'] = $gst['taxable'];
        $it['cgst_amt'] = $gst['cgst'];
        $it['sgst_amt'] = $gst['sgst'];
        $computedLines[] = $it;
    }

    ksort($rateSummary, SORT_NUMERIC);

    $afterBillDisc = max(0.0, round($subtotal - $totalCommercialDisc, 2, PHP_ROUND_HALF_UP));
    $loyaltyDiscount = min(max(0.0, round($loyaltyDiscount, 2, PHP_ROUND_HALF_UP)), $afterBillDisc);
    $netBeforeRound = max(0.0, round($afterBillDisc - $loyaltyDiscount, 2, PHP_ROUND_HALF_UP));
    $grandTotal = round($netBeforeRound, 0, PHP_ROUND_HALF_UP);
    $roundOff = round($grandTotal - $netBeforeRound, 2, PHP_ROUND_HALF_UP);

    return [
        'subtotal' => $subtotal,
        'bill_discount_type' => $billDiscountType,
        'bill_discount_value' => $billDiscountValue,
        'bill_discount_amt' => $billDiscountAmt,
        'promo_discount_amt' => $promoDiscountAmt,
        'loyalty_discount' => $loyaltyDiscount,
        'taxable_amt' => $totalTaxable,
        'cgst_amt' => $totalCgst,
        'sgst_amt' => $totalSgst,
        'total_gst' => round($totalCgst + $totalSgst, 2, PHP_ROUND_HALF_UP),
        'net_before_round' => $netBeforeRound,
        'round_off' => $roundOff,
        'grand_total' => $grandTotal,
        'rate_summary' => array_values($rateSummary),
        'lines' => $computedLines,
    ];
}

/**
 * Convert a numeric invoice amount to words (Indian numbering system: Thousand, Lakh, Crore).
 */
function amount_in_words(float $amount, string $currencySymbol = '₹'): string
{
    $currencyNames = [
        '₹' => ['Rupees', 'Paise'],
        'INR' => ['Rupees', 'Paise'],
        'Rs' => ['Rupees', 'Paise'],
        '$' => ['Dollars', 'Cents'],
        '€' => ['Euros', 'Cents'],
        '£' => ['Pounds', 'Pence'],
    ];
    [$majorUnit, $minorUnit] = $currencyNames[trim($currencySymbol)] ?? ['Rupees', 'Paise'];

    $amount = max(0.0, round($amount, 2, PHP_ROUND_HALF_UP));
    $whole = (int)floor($amount);
    $paise = (int)round(($amount - $whole) * 100);
    if ($paise === 100) {
        $whole++;
        $paise = 0;
    }

    $ones = [
        '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
        'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
        'Seventeen', 'Eighteen', 'Nineteen',
    ];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    $twoDigits = function (int $n) use ($ones, $tens): string {
        if ($n < 20) {
            return $ones[$n];
        }
        return trim($tens[(int)floor($n / 10)] . ($n % 10 > 0 ? ' ' . $ones[$n % 10] : ''));
    };

    $convertWhole = function (int $num) use ($ones, $twoDigits): string {
        if ($num === 0) {
            return 'Zero';
        }
        $parts = [];
        $crore = (int)floor($num / 10000000);
        $num %= 10000000;
        if ($crore > 0) {
            $parts[] = ($crore < 100 ? $twoDigits($crore) : (string)$crore) . ' Crore';
        }
        $lakh = (int)floor($num / 100000);
        $num %= 100000;
        if ($lakh > 0) {
            $parts[] = $twoDigits($lakh) . ' Lakh';
        }
        $thousand = (int)floor($num / 1000);
        $num %= 1000;
        if ($thousand > 0) {
            $parts[] = $twoDigits($thousand) . ' Thousand';
        }
        $hundred = (int)floor($num / 100);
        $rem = $num % 100;
        if ($hundred > 0) {
            $parts[] = $ones[$hundred] . ' Hundred';
        }
        if ($rem > 0) {
            $parts[] = $twoDigits($rem);
        }
        return implode(' ', $parts);
    };

    $words = $majorUnit . ' ' . $convertWhole($whole);
    if ($paise > 0) {
        $words .= ' and ' . $twoDigits($paise) . ' ' . $minorUnit;
    }
    return $words . ' Only';
}

/**
 * Parse and validate split payment rows submitted from POS checkout.
 * If no split payment arrays are present in POST, defaults to a single Cash payment matching expectedTotal.
 * Throws RuntimeException on invalid payment mode, negative amount, or sum mismatch.
 */
function parse_and_validate_split_payments(array $post, float $expectedTotal): array
{
    $expected = max(0.0, round($expectedTotal, 2, PHP_ROUND_HALF_UP));
    $allowed = allowed_payment_modes();

    if (!isset($post['payment_mode']) && !isset($post['payment_amount'])) {
        return $expected > 0.0
            ? [['mode' => 'Cash', 'amount' => $expected, 'reference_no' => null]]
            : [];
    }

    $modes = is_array($post['payment_mode'] ?? null) ? $post['payment_mode'] : [(string)($post['payment_mode'] ?? 'Cash')];
    $amounts = is_array($post['payment_amount'] ?? null) ? $post['payment_amount'] : [(string)($post['payment_amount'] ?? '0')];
    $refs = is_array($post['payment_ref'] ?? null) ? $post['payment_ref'] : [(string)($post['payment_ref'] ?? '')];

    $count = max(count($modes), count($amounts));
    $payments = [];
    $sum = 0.0;

    for ($i = 0; $i < $count; $i++) {
        $mode = trim((string)($modes[$i] ?? 'Cash'));
        $rawAmt = trim((string)($amounts[$i] ?? ''));
        $ref = trim((string)($refs[$i] ?? ''));

        if ($rawAmt === '' && $ref === '') {
            continue;
        }
        if (!is_numeric($rawAmt)) {
            throw new RuntimeException('Payment amount must be a valid number.');
        }
        $amt = round((float)$rawAmt, 2, PHP_ROUND_HALF_UP);
        if ($amt < 0) {
            throw new RuntimeException('Payment amount cannot be negative.');
        }
        if ($amt === 0.0 && $expected > 0.0) {
            continue;
        }
        if (!in_array($mode, $allowed, true)) {
            throw new RuntimeException('Invalid payment mode selected.');
        }
        if (strlen($ref) > 100) {
            $ref = substr($ref, 0, 100);
        }

        $payments[] = [
            'mode' => $mode,
            'amount' => $amt,
            'reference_no' => $ref !== '' ? $ref : null,
        ];
        $sum = round($sum + $amt, 2, PHP_ROUND_HALF_UP);
    }

    if ($expected > 0.0 && empty($payments)) {
        throw new RuntimeException('Please enter at least one payment matching the invoice total (' . format_currency($expected) . ').');
    }

    if (abs($sum - $expected) > 0.001) {
        throw new RuntimeException(
            'Split payment total (' . format_currency($sum) . ') must exactly equal the invoice total (' . format_currency($expected) . ').'
        );
    }

    return $payments;
}

/**
 * Fetch recorded split payments for a sale invoice.
 */
function fetch_sale_payments(mysqli $conn, int $saleId): array
{
    if ($saleId <= 0) {
        return [];
    }
    ensure_sales_gst_and_payments_schema($conn);
    $payments = [];
    $stmt = $conn->prepare(
        'SELECT payment_id, payment_mode, amount, reference_no, paid_at
         FROM sales_payments
         WHERE sale_id = ?
         ORDER BY payment_id ASC'
    );
    if ($stmt) {
        $stmt->bind_param('i', $saleId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $payments[] = $row;
        }
        $stmt->close();
    }
    return $payments;
}

/**
 * Recalculate `sales.total_amt` via stored procedure safely without SQL interpolation.
 */
function recalculate_sale_total(mysqli $conn, int $saleId): void
{
    if ($saleId <= 0) {
        return;
    }
    $stmt = $conn->prepare('CALL `TOTAL_AMT`(?, @p1)');
    if ($stmt) {
        $stmt->bind_param('i', $saleId);
        $stmt->execute();
        $stmt->close();
        while ($conn->more_results() && $conn->next_result()) {
        }
    }
}

/**
 * Allocate stock across non-expired batches ordered by earliest expiry date (FEFO).
 * Should be called inside an active transaction; uses FOR UPDATE row locks.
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
         ORDER BY exp_date ASC, batch_id ASC
         FOR UPDATE'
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
        'SELECT batch_id FROM med_batches WHERE med_id = ? ORDER BY exp_date ASC, batch_id ASC LIMIT 1 FOR UPDATE'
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
 * Loyalty tier badge & earn-multiplier helper:
 * - Bronze (< 150 pts): 1.0x
 * - Silver (150–499 pts): 1.25x
 * - Gold (500+ pts): 1.5x
 */
function loyalty_tier(int $points): array
{
    if ($points >= 500) {
        return ['label' => 'Gold', 'class' => 'badge-warning', 'multiplier' => 1.5];
    }
    if ($points >= 150) {
        return ['label' => 'Silver', 'class' => 'badge-info', 'multiplier' => 1.25];
    }
    return ['label' => 'Bronze', 'class' => 'badge-neutral', 'multiplier' => 1.0];
}

/**
 * Compute earned loyalty points for a finalized spend using tier multiplier.
 * Base rate = 1 pt per ₹10 spent * multiplier (Bronze 1x, Silver 1.25x, Gold 1.5x).
 */
function calculate_loyalty_earn_points(float $netTotal, int $tierPoints): array
{
    $tier = loyalty_tier($tierPoints);
    $mult = (float)$tier['multiplier'];
    $earned = $netTotal > 0 ? (int)floor(($netTotal / 10.0) * $mult + 0.00001) : 0;
    return [
        'points' => max(0, $earned),
        'tier_label' => (string)$tier['label'],
        'multiplier' => $mult,
    ];
}

/**
 * Safely store an uploaded prescription file (JPG, PNG, WEBP, PDF up to 5 MB).
 * Validates upload origin, extension, real MIME type (finfo), and image/PDF content signatures.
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
    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException('Invalid file upload source.');
    }
    if (($file['size'] ?? 0) <= 0 || ($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RuntimeException('Prescription file must be between 1 byte and 5 MB.');
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedMap = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
    ];
    if (!isset($allowedMap[$ext])) {
        throw new RuntimeException('Allowed prescription file types: JPG, PNG, WEBP, or PDF.');
    }

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? finfo_file($finfo, $tmpPath) : false;
        if ($finfo) {
            finfo_close($finfo);
        }
        if ($detectedMime !== $allowedMap[$ext]) {
            throw new RuntimeException('Uploaded file content does not match its declared file extension.');
        }
    }

    if ($ext === 'pdf') {
        $fh = fopen($tmpPath, 'rb');
        $header = $fh ? fread($fh, 5) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($header !== '%PDF-') {
            throw new RuntimeException('Uploaded PDF file is invalid or corrupted.');
        }
    } else {
        if (@getimagesize($tmpPath) === false) {
            throw new RuntimeException('Uploaded image file is invalid or corrupted.');
        }
    }

    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'prescriptions';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        throw new RuntimeException('Could not initialize prescription uploads directory.');
    }

    $filename = 'rx_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destPath = $uploadDir . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($tmpPath, $destPath)) {
        throw new RuntimeException('Could not save uploaded prescription file.');
    }

    return 'uploads/prescriptions/' . $filename;
}

/**
 * Safely store an uploaded pharmacy logo image (PNG, JPG, WEBP up to 2 MB).
 * Uses strict extension allowlist, real MIME type (finfo), magic-byte signature, and getimagesize validation.
 * Returns relative file path on success, null if no file was uploaded, or throws RuntimeException on error.
 */
function save_logo_upload(array $file): ?string
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Logo upload failed (error code ' . (int)$file['error'] . ').');
    }
    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException('Invalid logo upload source.');
    }
    if (($file['size'] ?? 0) <= 0 || ($file['size'] ?? 0) > 2 * 1024 * 1024) {
        throw new RuntimeException('Logo file must be between 1 byte and 2 MB.');
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedMap = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];
    if (!isset($allowedMap[$ext])) {
        throw new RuntimeException('Allowed logo file types: PNG, JPG, or WEBP.');
    }

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? finfo_file($finfo, $tmpPath) : false;
        if ($finfo) {
            finfo_close($finfo);
        }
        if ($detectedMime !== $allowedMap[$ext]) {
            throw new RuntimeException('Uploaded logo content does not match its declared file extension.');
        }
    }

    // Explicit magic-byte signature validation
    $fh = fopen($tmpPath, 'rb');
    $sig = $fh ? fread($fh, 12) : '';
    if ($fh) {
        fclose($fh);
    }
    $magicOk = false;
    if ($ext === 'png') {
        $magicOk = substr($sig, 0, 8) === "\x89PNG\r\n\x1a\n";
    } elseif ($ext === 'jpg' || $ext === 'jpeg') {
        $magicOk = substr($sig, 0, 3) === "\xFF\xD8\xFF";
    } elseif ($ext === 'webp') {
        $magicOk = substr($sig, 0, 4) === 'RIFF' && substr($sig, 8, 4) === 'WEBP';
    }
    if (!$magicOk || @getimagesize($tmpPath) === false) {
        throw new RuntimeException('Uploaded logo image is invalid or corrupted.');
    }

    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logos';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        throw new RuntimeException('Could not initialize logo uploads directory.');
    }

    $filename = 'logo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destPath = $uploadDir . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($tmpPath, $destPath)) {
        throw new RuntimeException('Could not save uploaded logo file.');
    }

    return 'uploads/logos/' . $filename;
}
