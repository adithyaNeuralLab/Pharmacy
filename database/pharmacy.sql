-- ============================================================================
-- Pharmacy Management System (Pharmacia DBMS) - Complete MySQL Schema & Seed
-- Compatible with MySQL 5.7+ / 8.0+ and MariaDB 10.3+ (XAMPP / WAMP / Laragon)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `pharmacy`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `pharmacy`;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `invoice_share_tokens`;
DROP TABLE IF EXISTS `promotion_redemptions`;
DROP TABLE IF EXISTS `promotions`;
DROP TABLE IF EXISTS `chronic_refills`;
DROP TABLE IF EXISTS `customer_credit_entries`;
DROP TABLE IF EXISTS `family_groups`;
DROP TABLE IF EXISTS `supplier_payment_allocations`;
DROP TABLE IF EXISTS `supplier_payments`;
DROP TABLE IF EXISTS `purchase_invoices`;
DROP TABLE IF EXISTS `grn_items`;
DROP TABLE IF EXISTS `grns`;
DROP TABLE IF EXISTS `stocktake_items`;
DROP TABLE IF EXISTS `stocktake_sessions`;
DROP TABLE IF EXISTS `stock_transfer_items`;
DROP TABLE IF EXISTS `stock_transfers`;
DROP TABLE IF EXISTS `stock_adjustments`;
DROP TABLE IF EXISTS `batch_location_stock`;
DROP TABLE IF EXISTS `locations`;
DROP TABLE IF EXISTS `med_salts`;
DROP TABLE IF EXISTS `salts`;
DROP TABLE IF EXISTS `notification_preferences`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `customer_allergies`;
DROP TABLE IF EXISTS `controlled_register`;
DROP TABLE IF EXISTS `audit_log`;
DROP TABLE IF EXISTS `sales_payments`;
DROP TABLE IF EXISTS `settings`;
DROP TABLE IF EXISTS `loyalty_transactions`;
DROP TABLE IF EXISTS `returns`;
DROP TABLE IF EXISTS `purchase_order_items`;
DROP TABLE IF EXISTS `purchase_orders`;
DROP TABLE IF EXISTS `prescriptions`;
DROP TABLE IF EXISTS `doctors`;
DROP TABLE IF EXISTS `drug_interactions`;
DROP TABLE IF EXISTS `med_batches`;
DROP TABLE IF EXISTS `sales_items`;
DROP TABLE IF EXISTS `sales`;
DROP TABLE IF EXISTS `purchase`;
DROP TABLE IF EXISTS `emplogin`;
DROP TABLE IF EXISTS `admin`;
DROP TABLE IF EXISTS `customer`;
DROP TABLE IF EXISTS `suppliers`;
DROP TABLE IF EXISTS `meds`;
DROP TABLE IF EXISTS `employee`;
SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- 0. Pharmacy Settings (Key / Value Configuration)
-- ----------------------------------------------------------------------------
CREATE TABLE `settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` TEXT NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 1. Employees
-- ----------------------------------------------------------------------------
CREATE TABLE `employee` (
  `e_id` INT NOT NULL,
  `e_fname` VARCHAR(50) NOT NULL,
  `e_lname` VARCHAR(50) NOT NULL,
  `bdate` DATE NOT NULL,
  `e_age` INT NOT NULL,
  `e_sex` VARCHAR(15) NOT NULL,
  `e_type` VARCHAR(30) NOT NULL,
  `e_jdate` DATE NOT NULL,
  `e_sal` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `e_phno` VARCHAR(20) NOT NULL,
  `e_mail` VARCHAR(100) NOT NULL,
  `e_add` VARCHAR(255) NOT NULL,
  PRIMARY KEY (`e_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Admin Credentials (linked to Employee ID = 1)
-- ----------------------------------------------------------------------------
CREATE TABLE `admin` (
  `id` INT NOT NULL,
  `a_username` VARCHAR(50) NOT NULL,
  `a_password` VARCHAR(255) NOT NULL,
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `session_token` VARCHAR(64) DEFAULT NULL,
  `totp_secret` VARCHAR(64) DEFAULT NULL,
  `totp_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `totp_backup_codes` TEXT DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admin_username` (`a_username`),
  CONSTRAINT `fk_admin_employee` FOREIGN KEY (`id`) REFERENCES `employee` (`e_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Pharmacist / Employee Login Credentials
-- ----------------------------------------------------------------------------
CREATE TABLE `emplogin` (
  `e_id` INT NOT NULL,
  `e_username` VARCHAR(50) NOT NULL,
  `e_pass` VARCHAR(255) NOT NULL,
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `session_token` VARCHAR(64) DEFAULT NULL,
  PRIMARY KEY (`e_id`),
  UNIQUE KEY `uq_emp_username` (`e_username`),
  CONSTRAINT `fk_emplogin_employee` FOREIGN KEY (`e_id`) REFERENCES `employee` (`e_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Medicines Inventory (with Barcode, Reorder Thresholds & Clinical Info)
-- ----------------------------------------------------------------------------
CREATE TABLE `meds` (
  `med_id` INT NOT NULL,
  `med_name` VARCHAR(100) NOT NULL,
  `med_qty` INT NOT NULL DEFAULT 0,
  `category` VARCHAR(50) NOT NULL,
  `med_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `mrp` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `hsn_code` VARCHAR(20) NOT NULL DEFAULT '',
  `gst_percent` DECIMAL(5,2) NOT NULL DEFAULT 12.00,
  `location_rack` VARCHAR(50) NOT NULL,
  `barcode` VARCHAR(64) DEFAULT NULL,
  `min_stock` INT NOT NULL DEFAULT 50,
  `reorder_qty` INT NOT NULL DEFAULT 100,
  `composition` VARCHAR(255) NOT NULL DEFAULT '',
  `contraindications` TEXT DEFAULT NULL,
  `dosage_form` VARCHAR(60) NOT NULL DEFAULT '',
  `pack_size` VARCHAR(60) NOT NULL DEFAULT '',
  `manufacturer` VARCHAR(120) NOT NULL DEFAULT '',
  `uses` TEXT DEFAULT NULL,
  `side_effects` TEXT DEFAULT NULL,
  `storage_conditions` VARCHAR(200) NOT NULL DEFAULT 'Store below 25°C in a dry place',
  `storage_category` ENUM('Room Temp', 'Cold Chain') NOT NULL DEFAULT 'Room Temp',
  `pregnancy_lactation_notes` TEXT DEFAULT NULL,
  `drug_schedule` ENUM('OTC','G','H','H1','X','NDPS') NOT NULL DEFAULT 'OTC',
  `requires_rx` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`med_id`),
  UNIQUE KEY `uq_med_barcode` (`barcode`),
  KEY `idx_med_name` (`med_name`),
  KEY `idx_med_qty` (`med_qty`),
  KEY `idx_med_storage` (`storage_category`),
  FULLTEXT KEY `ft_meds_search` (`med_name`, `composition`, `category`, `manufacturer`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4b. Normalized Salt Compositions & Many-to-Many Medicine Salts (Substitutes)
-- ----------------------------------------------------------------------------
CREATE TABLE `salts` (
  `salt_id` INT NOT NULL AUTO_INCREMENT,
  `salt_name` VARCHAR(120) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`salt_id`),
  UNIQUE KEY `uq_salt_name` (`salt_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `med_salts` (
  `med_id` INT NOT NULL,
  `salt_id` INT NOT NULL,
  `strength` VARCHAR(40) NOT NULL DEFAULT '',
  PRIMARY KEY (`med_id`, `salt_id`),
  KEY `idx_ms_salt_strength` (`salt_id`, `strength`),
  CONSTRAINT `fk_ms_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ms_salt` FOREIGN KEY (`salt_id`) REFERENCES `salts` (`salt_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Suppliers
-- ----------------------------------------------------------------------------
CREATE TABLE `suppliers` (
  `sup_id` INT NOT NULL,
  `sup_name` VARCHAR(100) NOT NULL,
  `sup_add` VARCHAR(255) NOT NULL,
  `sup_phno` VARCHAR(20) NOT NULL,
  `sup_mail` VARCHAR(100) NOT NULL,
  PRIMARY KEY (`sup_id`),
  FULLTEXT KEY `ft_suppliers_search` (`sup_name`, `sup_add`, `sup_mail`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. Batch-wise Inventory (for FEFO Dispensing & Expiry Tracking)
-- ----------------------------------------------------------------------------
CREATE TABLE `med_batches` (
  `batch_id` INT NOT NULL AUTO_INCREMENT,
  `med_id` INT NOT NULL,
  `sup_id` INT DEFAULT NULL,
  `batch_no` VARCHAR(60) NOT NULL,
  `mfg_date` DATE NOT NULL,
  `exp_date` DATE NOT NULL,
  `batch_qty` INT NOT NULL DEFAULT 0,
  `unit_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`batch_id`),
  UNIQUE KEY `uq_med_batch_no` (`med_id`, `batch_no`),
  KEY `idx_batch_fefo` (`med_id`, `exp_date`, `batch_qty`),
  CONSTRAINT `fk_batch_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_batch_sup` FOREIGN KEY (`sup_id`) REFERENCES `suppliers` (`sup_id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. Stock Purchases
-- ----------------------------------------------------------------------------
CREATE TABLE `purchase` (
  `p_id` INT NOT NULL,
  `sup_id` INT NOT NULL,
  `med_id` INT NOT NULL,
  `p_qty` INT NOT NULL,
  `p_cost` DECIMAL(10,2) NOT NULL,
  `pur_date` DATE NOT NULL,
  `mfg_date` DATE NOT NULL,
  `exp_date` DATE NOT NULL,
  PRIMARY KEY (`p_id`, `sup_id`, `med_id`),
  KEY `idx_pur_date` (`pur_date`),
  KEY `idx_exp_date` (`exp_date`),
  CONSTRAINT `fk_purchase_supplier` FOREIGN KEY (`sup_id`) REFERENCES `suppliers` (`sup_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_purchase_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. Purchase Orders & Line Items
-- ----------------------------------------------------------------------------
CREATE TABLE `purchase_orders` (
  `po_id` INT NOT NULL AUTO_INCREMENT,
  `sup_id` INT NOT NULL,
  `order_date` DATE NOT NULL,
  `expected_date` DATE DEFAULT NULL,
  `status` ENUM('Draft', 'Ordered', 'Partially Received', 'Received', 'Cancelled') NOT NULL DEFAULT 'Draft',
  `total_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `notes` VARCHAR(255) DEFAULT NULL,
  `created_by` VARCHAR(100) DEFAULT NULL,
  `received_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`po_id`),
  KEY `idx_po_status` (`status`),
  CONSTRAINT `fk_po_supplier` FOREIGN KEY (`sup_id`) REFERENCES `suppliers` (`sup_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `purchase_order_items` (
  `po_item_id` INT NOT NULL AUTO_INCREMENT,
  `po_id` INT NOT NULL,
  `med_id` INT NOT NULL,
  `ordered_qty` INT NOT NULL,
  `received_qty` INT NOT NULL DEFAULT 0,
  `unit_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `batch_no` VARCHAR(60) DEFAULT NULL,
  `mfg_date` DATE DEFAULT NULL,
  `exp_date` DATE DEFAULT NULL,
  PRIMARY KEY (`po_item_id`),
  CONSTRAINT `fk_poi_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`po_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_poi_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9a. Family / Household Groups (Shared Loyalty Points)
-- ----------------------------------------------------------------------------
CREATE TABLE `family_groups` (
  `family_id` INT NOT NULL AUTO_INCREMENT,
  `family_name` VARCHAR(120) NOT NULL,
  `head_c_id` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`family_id`),
  KEY `idx_fg_head` (`head_c_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. Customers (with Clinical Profile, Credit Khata, Family & Loyalty Points)
-- ----------------------------------------------------------------------------
CREATE TABLE `customer` (
  `c_id` INT NOT NULL,
  `c_fname` VARCHAR(50) NOT NULL,
  `c_lname` VARCHAR(50) NOT NULL,
  `c_age` INT NOT NULL,
  `c_sex` VARCHAR(15) NOT NULL,
  `date_of_birth` DATE DEFAULT NULL,
  `anniversary_date` DATE DEFAULT NULL,
  `gender` VARCHAR(20) NOT NULL DEFAULT '',
  `blood_group` VARCHAR(10) NOT NULL DEFAULT '',
  `known_allergies` TEXT DEFAULT NULL,
  `chronic_conditions` TEXT DEFAULT NULL,
  `emergency_contact` VARCHAR(120) NOT NULL DEFAULT '',
  `c_phno` VARCHAR(20) NOT NULL,
  `c_mail` VARCHAR(100) NOT NULL,
  `loyalty_points` INT NOT NULL DEFAULT 0,
  `credit_limit` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `credit_due_days` INT NOT NULL DEFAULT 30,
  `family_id` INT DEFAULT NULL,
  PRIMARY KEY (`c_id`),
  KEY `idx_cust_family` (`family_id`),
  FULLTEXT KEY `ft_customer_search` (`c_fname`, `c_lname`, `c_phno`, `c_mail`),
  CONSTRAINT `fk_cust_family` FOREIGN KEY (`family_id`) REFERENCES `family_groups` (`family_id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9b. Structured Customer Drug Allergies
-- ----------------------------------------------------------------------------
CREATE TABLE `customer_allergies` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9c. Prescribing Doctors Directory
-- ----------------------------------------------------------------------------
CREATE TABLE `doctors` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. Digital Prescriptions
-- ----------------------------------------------------------------------------
CREATE TABLE `prescriptions` (
  `rx_id` INT NOT NULL AUTO_INCREMENT,
  `c_id` INT NOT NULL,
  `doctor_id` INT DEFAULT NULL,
  `doctor_name` VARCHAR(100) NOT NULL,
  `doctor_reg_no` VARCHAR(60) DEFAULT NULL,
  `rx_date` DATE NOT NULL,
  `notes` VARCHAR(500) DEFAULT NULL,
  `file_path` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('Pending', 'Verified', 'Dispensed', 'Rejected') NOT NULL DEFAULT 'Pending',
  `verified_by` VARCHAR(100) DEFAULT NULL,
  `verified_at` DATETIME DEFAULT NULL,
  `sale_id` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`rx_id`),
  KEY `idx_rx_status` (`status`),
  KEY `idx_rx_doctor` (`doctor_id`),
  CONSTRAINT `fk_rx_customer` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_rx_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. Sales Invoices & Line Items
-- ----------------------------------------------------------------------------
CREATE TABLE `sales` (
  `sale_id` INT NOT NULL AUTO_INCREMENT,
  `c_id` INT NOT NULL,
  `s_date` DATE DEFAULT NULL,
  `s_time` TIME DEFAULT NULL,
  `subtotal_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `bill_discount_type` ENUM('none', 'percent', 'amount') NOT NULL DEFAULT 'none',
  `bill_discount_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `bill_discount_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `promo_id` INT DEFAULT NULL,
  `promo_code` VARCHAR(40) DEFAULT NULL,
  `promo_discount_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `promo_summary` VARCHAR(255) DEFAULT NULL,
  `credit_due_date` DATE DEFAULT NULL,
  `taxable_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `cgst_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `sgst_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `round_off` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `total_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `discount_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `points_redeemed` INT NOT NULL DEFAULT 0,
  `points_earned` INT NOT NULL DEFAULT 0,
  `rx_id` INT DEFAULT NULL,
  `status` ENUM('Draft', 'Finalized') NOT NULL DEFAULT 'Draft',
  `e_id` INT NOT NULL,
  PRIMARY KEY (`sale_id`),
  KEY `idx_sales_date` (`s_date`),
  CONSTRAINT `fk_sales_customer` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sales_employee` FOREIGN KEY (`e_id`) REFERENCES `employee` (`e_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sales_rx` FOREIGN KEY (`rx_id`) REFERENCES `prescriptions` (`rx_id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `prescriptions`
  ADD CONSTRAINT `fk_rx_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE SET NULL ON UPDATE CASCADE;

CREATE TABLE `sales_items` (
  `sale_id` INT NOT NULL,
  `med_id` INT NOT NULL,
  `sale_qty` INT NOT NULL,
  `hsn_code` VARCHAR(20) NOT NULL DEFAULT '',
  `mrp` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `unit_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `gst_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `taxable_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `cgst_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `sgst_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `tot_price` DECIMAL(10,2) NOT NULL,
  `batch_no` VARCHAR(60) DEFAULT NULL,
  PRIMARY KEY (`sale_id`, `med_id`),
  CONSTRAINT `fk_si_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_si_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11b. Split Sales Payments (Cash / UPI / Card / Credit)
-- ----------------------------------------------------------------------------
CREATE TABLE `sales_payments` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. Drug Interactions
-- ----------------------------------------------------------------------------
CREATE TABLE `drug_interactions` (
  `interaction_id` INT NOT NULL AUTO_INCREMENT,
  `med_id_1` INT NOT NULL,
  `med_id_2` INT NOT NULL,
  `severity` ENUM('Mild', 'Moderate', 'Severe') NOT NULL DEFAULT 'Moderate',
  `description` VARCHAR(500) NOT NULL,
  PRIMARY KEY (`interaction_id`),
  UNIQUE KEY `uq_drug_pair` (`med_id_1`, `med_id_2`),
  CONSTRAINT `fk_int_med1` FOREIGN KEY (`med_id_1`) REFERENCES `meds` (`med_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_int_med2` FOREIGN KEY (`med_id_2`) REFERENCES `meds` (`med_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. Medicine Returns & Refunds
-- ----------------------------------------------------------------------------
CREATE TABLE `returns` (
  `return_id` INT NOT NULL AUTO_INCREMENT,
  `return_type` ENUM('Customer', 'Supplier') NOT NULL,
  `sale_id` INT DEFAULT NULL,
  `sup_id` INT DEFAULT NULL,
  `med_id` INT NOT NULL,
  `batch_no` VARCHAR(60) DEFAULT NULL,
  `return_qty` INT NOT NULL,
  `refund_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `reason` VARCHAR(255) NOT NULL,
  `refund_status` ENUM('Pending', 'Refunded', 'Credited') NOT NULL DEFAULT 'Pending',
  `return_date` DATE NOT NULL,
  `processed_by` VARCHAR(100) DEFAULT NULL,
  PRIMARY KEY (`return_id`),
  KEY `idx_returns_date` (`return_date`),
  CONSTRAINT `fk_ret_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_ret_sup` FOREIGN KEY (`sup_id`) REFERENCES `suppliers` (`sup_id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_ret_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 14. Customer Loyalty Ledger (with 12-Month Expiry & FIFO Remaining Lots)
-- ----------------------------------------------------------------------------
CREATE TABLE `loyalty_transactions` (
  `tx_id` INT NOT NULL AUTO_INCREMENT,
  `c_id` INT NOT NULL,
  `sale_id` INT DEFAULT NULL,
  `tx_type` ENUM('Earn', 'Redeem', 'Adjust', 'Expire') NOT NULL,
  `points` INT NOT NULL,
  `remaining_points` INT NOT NULL DEFAULT 0,
  `expires_at` DATE DEFAULT NULL,
  `is_expired` TINYINT(1) NOT NULL DEFAULT 0,
  `description` VARCHAR(255) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`tx_id`),
  KEY `idx_loy_cust` (`c_id`),
  KEY `idx_loy_expiry` (`is_expired`, `expires_at`),
  CONSTRAINT `fk_loy_cust` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_loy_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 15. Security & Activity Audit Trail
-- ----------------------------------------------------------------------------
CREATE TABLE `audit_log` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 16. Controlled-Drug Statutory Register (Schedule H1 / X / NDPS)
-- ----------------------------------------------------------------------------
CREATE TABLE `controlled_register` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 17. In-App Notifications & User Notification Preferences
-- ----------------------------------------------------------------------------
CREATE TABLE `notifications` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notification_preferences` (
  `pref_id` INT NOT NULL AUTO_INCREMENT,
  `user_role` ENUM('admin', 'pharmacist') NOT NULL,
  `user_id` INT NOT NULL,
  `alert_type` VARCHAR(40) NOT NULL,
  `in_app_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `email_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`pref_id`),
  UNIQUE KEY `uq_notif_pref` (`user_role`, `user_id`, `alert_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 18. Multi-Location Inventory, Stock Transfers, Adjustments & Stocktake
-- ----------------------------------------------------------------------------
CREATE TABLE `locations` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `batch_location_stock` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_transfers` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_transfer_items` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stocktake_sessions` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_adjustments` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stocktake_items` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 19. Supplier Financial Management (GRNs, Purchase Invoices & Payments)
-- ----------------------------------------------------------------------------
CREATE TABLE `grns` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `grn_items` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `purchase_invoices` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `supplier_payments` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `supplier_payment_allocations` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 22. Customer Credit Sales ("Khata") Ledger
-- ----------------------------------------------------------------------------
CREATE TABLE `customer_credit_entries` (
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
  KEY `idx_cce_overdue` (`entry_type`, `status`, `due_date`),
  CONSTRAINT `fk_cce_cust` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cce_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 23. Chronic Refill Schedules & Reminders
-- ----------------------------------------------------------------------------
CREATE TABLE `chronic_refills` (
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
  KEY `idx_cref_cust` (`c_id`),
  CONSTRAINT `fk_cref_cust` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cref_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cref_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 24. Coupons, Promotions & Redemptions (incl. Birthday / Anniversary Offers)
-- ----------------------------------------------------------------------------
CREATE TABLE `promotions` (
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
  KEY `idx_promo_target_cust` (`target_customer_id`),
  CONSTRAINT `fk_promo_free_med` FOREIGN KEY (`free_med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_promo_target_cust` FOREIGN KEY (`target_customer_id`) REFERENCES `customer` (`c_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `promotion_redemptions` (
  `redemption_id` INT NOT NULL AUTO_INCREMENT,
  `promo_id` INT NOT NULL,
  `sale_id` INT NOT NULL,
  `c_id` INT NOT NULL,
  `discount_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `free_item_note` VARCHAR(255) DEFAULT NULL,
  `redeemed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`redemption_id`),
  KEY `idx_pr_promo_cust` (`promo_id`, `c_id`),
  KEY `idx_pr_sale` (`sale_id`),
  CONSTRAINT `fk_pr_promo` FOREIGN KEY (`promo_id`) REFERENCES `promotions` (`promo_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pr_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pr_cust` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 25. Shareable Public Invoice Receipt Tokens (Expiring 32-char Token)
-- ----------------------------------------------------------------------------
CREATE TABLE `invoice_share_tokens` (
  `token_id` INT NOT NULL AUTO_INCREMENT,
  `sale_id` INT NOT NULL,
  `token` CHAR(32) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_by` VARCHAR(100) NOT NULL DEFAULT '',
  `view_count` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`token_id`),
  UNIQUE KEY `uq_ist_token` (`token`),
  KEY `idx_ist_sale_exp` (`sale_id`, `expires_at`),
  CONSTRAINT `fk_ist_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Triggers
-- ============================================================================
DELIMITER $$

DROP TRIGGER IF EXISTS `trg_sales_before_insert`$$
CREATE TRIGGER `trg_sales_before_insert`
BEFORE INSERT ON `sales`
FOR EACH ROW
BEGIN
  IF NEW.s_date IS NULL THEN
    SET NEW.s_date = CURDATE();
  END IF;
  IF NEW.s_time IS NULL THEN
    SET NEW.s_time = CURTIME();
  END IF;
  IF NEW.total_amt IS NULL THEN
    SET NEW.total_amt = 0.00;
  END IF;
END$$

DROP TRIGGER IF EXISTS `trg_purchase_after_insert`$$
CREATE TRIGGER `trg_purchase_after_insert`
AFTER INSERT ON `purchase`
FOR EACH ROW
BEGIN
  UPDATE `meds`
  SET `med_qty` = `med_qty` + NEW.p_qty
  WHERE `med_id` = NEW.med_id;
END$$

DROP TRIGGER IF EXISTS `trg_purchase_after_update`$$
CREATE TRIGGER `trg_purchase_after_update`
AFTER UPDATE ON `purchase`
FOR EACH ROW
BEGIN
  UPDATE `meds`
  SET `med_qty` = GREATEST(0, `med_qty` + (NEW.p_qty - OLD.p_qty))
  WHERE `med_id` = NEW.med_id;
END$$

DROP TRIGGER IF EXISTS `trg_purchase_after_delete`$$
CREATE TRIGGER `trg_purchase_after_delete`
AFTER DELETE ON `purchase`
FOR EACH ROW
BEGIN
  UPDATE `meds`
  SET `med_qty` = GREATEST(0, `med_qty` - OLD.p_qty)
  WHERE `med_id` = OLD.med_id;
END$$

DROP TRIGGER IF EXISTS `trg_sales_items_after_insert`$$
CREATE TRIGGER `trg_sales_items_after_insert`
AFTER INSERT ON `sales_items`
FOR EACH ROW
BEGIN
  UPDATE `meds`
  SET `med_qty` = GREATEST(0, `med_qty` - NEW.sale_qty)
  WHERE `med_id` = NEW.med_id;
END$$

DROP TRIGGER IF EXISTS `trg_sales_items_after_update`$$
CREATE TRIGGER `trg_sales_items_after_update`
AFTER UPDATE ON `sales_items`
FOR EACH ROW
BEGIN
  UPDATE `meds`
  SET `med_qty` = GREATEST(0, `med_qty` - (NEW.sale_qty - OLD.sale_qty))
  WHERE `med_id` = NEW.med_id;
END$$

DROP TRIGGER IF EXISTS `trg_sales_items_after_delete`$$
CREATE TRIGGER `trg_sales_items_after_delete`
AFTER DELETE ON `sales_items`
FOR EACH ROW
BEGIN
  UPDATE `meds`
  SET `med_qty` = `med_qty` + OLD.sale_qty
  WHERE `med_id` = OLD.med_id;

  UPDATE `sales`
  SET `subtotal_amt` = COALESCE((SELECT SUM(`tot_price`) FROM `sales_items` WHERE `sale_id` = OLD.sale_id), 0.00),
      `total_amt` = GREATEST(0.00, ROUND(COALESCE((SELECT SUM(`tot_price`) FROM `sales_items` WHERE `sale_id` = OLD.sale_id), 0.00) - `bill_discount_amt` - `discount_amt`, 0))
  WHERE `sale_id` = OLD.sale_id AND `status` <> 'Finalized';
END$$

-- ============================================================================
-- Stored Procedures & Functions
-- ============================================================================

DROP PROCEDURE IF EXISTS `TOTAL_AMT`$$
CREATE PROCEDURE `TOTAL_AMT`(IN `sid` INT, OUT `total` DECIMAL(10,2))
BEGIN
  DECLARE `v_status` VARCHAR(20) DEFAULT 'Draft';
  DECLARE `v_existing_total` DECIMAL(10,2) DEFAULT 0.00;
  DECLARE `v_subtotal` DECIMAL(10,2) DEFAULT 0.00;
  DECLARE `v_disc_type` VARCHAR(16) DEFAULT 'none';
  DECLARE `v_disc_val` DECIMAL(10,2) DEFAULT 0.00;
  DECLARE `v_bill_disc` DECIMAL(10,2) DEFAULT 0.00;
  DECLARE `v_promo_disc` DECIMAL(10,2) DEFAULT 0.00;
  DECLARE `v_eff_disc` DECIMAL(10,2) DEFAULT 0.00;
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
         COALESCE(`promo_discount_amt`, 0.00),
         COALESCE(`discount_amt`, 0.00)
  INTO `v_status`, `v_existing_total`, `v_disc_type`, `v_disc_val`, `v_promo_disc`, `v_loyalty_disc`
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

    SET `v_promo_disc` = LEAST(GREATEST(0.00, `v_promo_disc`), GREATEST(0.00, `v_subtotal` - `v_bill_disc`));
    SET `v_eff_disc` = LEAST(`v_subtotal`, ROUND(`v_bill_disc` + `v_promo_disc`, 2));

    IF `v_subtotal` > 0 THEN
      SET `v_ratio` = (`v_subtotal` - `v_eff_disc`) / `v_subtotal`;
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

    SET `v_loyalty_disc` = LEAST(GREATEST(0.00, `v_loyalty_disc`), GREATEST(0.00, `v_subtotal` - `v_eff_disc`));
    SET `v_net_before_round` = GREATEST(0.00, ROUND(`v_subtotal` - `v_eff_disc` - `v_loyalty_disc`, 2));
    SET `v_rounded` = ROUND(`v_net_before_round`, 0);
    SET `v_round_off` = ROUND(`v_rounded` - `v_net_before_round`, 2);
    SET `total` = `v_rounded`;

    UPDATE `sales`
    SET `subtotal_amt` = `v_subtotal`,
        `bill_discount_amt` = `v_bill_disc`,
        `promo_discount_amt` = `v_promo_disc`,
        `discount_amt` = `v_loyalty_disc`,
        `taxable_amt` = `v_taxable`,
        `cgst_amt` = `v_cgst`,
        `sgst_amt` = `v_sgst`,
        `round_off` = `v_round_off`,
        `total_amt` = `total`
    WHERE `sale_id` = `sid` AND `status` <> 'Finalized';
  END IF;
END$$

DROP PROCEDURE IF EXISTS `STOCK`$$
CREATE PROCEDURE `STOCK`()
BEGIN
  SELECT `med_id`, `med_name`, `med_qty`, `min_stock`, `reorder_qty`, `category`, `med_price`, `location_rack`
  FROM `meds`
  WHERE `med_qty` < `min_stock`
  ORDER BY `med_qty` ASC, `med_name` ASC;
END$$

DROP PROCEDURE IF EXISTS `EXPIRY`$$
CREATE PROCEDURE `EXPIRY`()
BEGIN
  DECLARE `v_days` INT DEFAULT 180;
  SELECT COALESCE(MAX(CAST(`setting_value` AS UNSIGNED)), 180) INTO `v_days`
  FROM `settings`
  WHERE `setting_key` = 'expiry_alert_days';
  IF `v_days` <= 0 THEN
    SET `v_days` = 180;
  END IF;
  SELECT `p_id`, `sup_id`, `med_id`, `p_qty`, `p_cost`, `pur_date`, `mfg_date`, `exp_date`
  FROM `purchase`
  WHERE `exp_date` <= DATE_ADD(CURDATE(), INTERVAL `v_days` DAY)
  ORDER BY `exp_date` ASC;
END$$

DROP PROCEDURE IF EXISTS `SEARCH_INVENTORY`$$
CREATE PROCEDURE `SEARCH_INVENTORY`(IN `query_str` VARCHAR(100))
BEGIN
  SELECT
    `med_id` AS `medid`,
    `med_name` AS `medname`,
    `med_qty` AS `medqty`,
    `category` AS `medcategory`,
    `med_price` AS `medprice`,
    `mrp` AS `medmrp`,
    `hsn_code` AS `medhsn`,
    `gst_percent` AS `medgst`,
    `location_rack` AS `medlocation`,
    `barcode` AS `medbarcode`,
    `composition` AS `medcomposition`,
    `drug_schedule` AS `drugschedule`,
    `requires_rx` AS `requiresrx`
  FROM `meds`
  WHERE CONCAT_WS(' ', `med_id`, `med_name`, `category`, `location_rack`, COALESCE(`barcode`, ''), `hsn_code`, `drug_schedule`, `composition`) LIKE CONCAT('%', `query_str`, '%')
  ORDER BY `med_name` ASC;
END$$

DROP FUNCTION IF EXISTS `P_AMT`$$
CREATE FUNCTION `P_AMT`(`start_date` DATE, `end_date` DATE)
RETURNS DECIMAL(12,2)
DETERMINISTIC
READS SQL DATA
BEGIN
  DECLARE `total_purchase` DECIMAL(12,2) DEFAULT 0.00;
  SELECT COALESCE(SUM(`p_cost`), 0.00) INTO `total_purchase`
  FROM `purchase`
  WHERE `pur_date` >= `start_date` AND `pur_date` <= `end_date`;
  RETURN `total_purchase`;
END$$

DROP FUNCTION IF EXISTS `S_AMT`$$
CREATE FUNCTION `S_AMT`(`start_date` DATE, `end_date` DATE)
RETURNS DECIMAL(12,2)
DETERMINISTIC
READS SQL DATA
BEGIN
  DECLARE `total_sales` DECIMAL(12,2) DEFAULT 0.00;
  SELECT COALESCE(SUM(`total_amt`), 0.00) INTO `total_sales`
  FROM `sales`
  WHERE `s_date` >= `start_date` AND `s_date` <= `end_date`;
  RETURN `total_sales`;
END$$

DELIMITER ;

-- ============================================================================
-- Seed Data (Settings, Demo Accounts & Rich Sample Pharmacy Dataset)
-- ============================================================================

INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
('pharmacy_name', 'Pharmacia Pharmacy & Drug Store'),
('pharmacy_address', 'Main Pharmacy Block, Puttur, Karnataka - 574201'),
('pharmacy_phone', '+91 98765 00001'),
('gstin', '29AABCP1234F1Z5'),
('dl_no_20', 'KA-DK-20-104821'),
('dl_no_21', 'KA-DK-21-104822'),
('logo_path', ''),
('invoice_footer', 'Thank you for choosing Pharmacia. Medicines once sold will not be taken back without original invoice. Get well soon!'),
('currency_symbol', '₹'),
('low_stock_threshold', '50'),
('expiry_alert_days', '180'),
('session_timeout_minutes', '20'),
('single_active_session', '0'),
('mail_enabled', '0'),
('mail_transport', 'mail'),
('mail_from_email', 'noreply@pharmacia.local'),
('mail_from_name', 'Pharmacia Alerts'),
('admin_alert_email', 'admin@pharmacia.local'),
('smtp_host', ''),
('smtp_port', '587'),
('smtp_encryption', 'tls'),
('smtp_username', ''),
('smtp_password', ''),
('refill_due_days', '30');

INSERT INTO `employee` (`e_id`, `e_fname`, `e_lname`, `bdate`, `e_age`, `e_sex`, `e_type`, `e_jdate`, `e_sal`, `e_phno`, `e_mail`, `e_add`) VALUES
(1, 'Admin', 'Manager', '1990-05-14', 35, 'Male', 'Manager', '2021-01-10', 65000.00, '9876500001', 'admin@pharmacia.local', 'Main Pharmacy Block, Puttur'),
(2, 'Ananya', 'Rao', '1995-08-22', 30, 'Female', 'Pharmacist', '2022-03-15', 38000.00, '9876543210', 'ananya.rao@pharmacia.local', 'MG Road, Mangalore'),
(3, 'Rohan', 'Shetty', '1993-11-04', 32, 'Male', 'Pharmacist', '2023-06-01', 36000.00, '9876543211', 'rohan.shetty@pharmacia.local', 'Balmatta, Mangalore');

INSERT INTO `admin` (`id`, `a_username`, `a_password`) VALUES
(1, 'admin', '$2y$12$JWY0oZqzve9eWTTaTbOIhO52trDicFWybF1UWQsq08tdtN4FfrDuq');

INSERT INTO `emplogin` (`e_id`, `e_username`, `e_pass`) VALUES
(2, 'pharmacist', '$2y$12$TcXo8YmMvy8TovRj4Ox8xuE8ATs1gt1mtCpC5vAKRYsYAx7Od6TaC'),
(3, 'rohan', '$2y$12$q.7lCZMgtnaVcFY1c5LEM..GZQ9wgeovArxFC7lfmLRVxlL4wcjZi');

INSERT INTO `meds` (`med_id`, `med_name`, `med_qty`, `category`, `med_price`, `mrp`, `hsn_code`, `gst_percent`, `location_rack`, `barcode`, `min_stock`, `reorder_qty`, `composition`, `contraindications`, `dosage_form`, `pack_size`, `manufacturer`, `uses`, `side_effects`, `storage_conditions`, `storage_category`, `pregnancy_lactation_notes`, `drug_schedule`, `requires_rx`) VALUES
(101, 'Paracetamol 500mg', 240, 'Tablet', 18.50, 18.50, '30049099', 12.00, 'Rack A-1', '8901010001015', 50, 150, 'Paracetamol 500mg', 'Severe hepatic impairment, chronic alcohol dependency', 'Film-Coated Tablet', 'Strip of 15 tablets', 'Cipla Ltd', 'Relief of mild to moderate pain and fever (antipyretic & analgesic)', 'Rare: nausea, allergic rash; hepatotoxicity in overdose', 'Store below 25°C away from moisture', 'Room Temp', 'Generally considered safe in pregnancy and breastfeeding at therapeutic doses.', 'OTC', 0),
(102, 'Amoxicillin 250mg', 32, 'Capsule', 64.00, 64.00, '30041020', 12.00, 'Rack A-2', '8901010001022', 50, 100, 'Amoxicillin 250mg', 'Penicillin or beta-lactam hypersensitivity', 'Hard Gelatin Capsule', 'Strip of 10 capsules', 'Sun Pharma', 'Broad-spectrum beta-lactam antibiotic for respiratory, ENT, and urinary tract infections', 'Diarrhea, nausea, mild skin rash', 'Store below 25°C in a dry place', 'Room Temp', 'Category B: compatible with pregnancy and lactation under physician guidance.', 'H', 1),
(103, 'Cough Relief Syrup 100ml', 85, 'Syrup', 112.00, 112.00, '30049069', 12.00, 'Rack B-1', '8901010001039', 40, 80, 'Dextromethorphan 10mg + Chlorpheniramine 2mg', 'MAO inhibitor therapy within 14 days, narrow-angle glaucoma', 'Oral Syrup', '100 ml amber bottle', 'Dr. Reddy''s Labs', 'Symptomatic relief of dry cough and allergic upper respiratory congestion', 'Drowsiness, dry mouth, mild dizziness', 'Store below 30°C; keep tightly closed', 'Room Temp', 'Consult physician during 1st trimester or breastfeeding due to sedating antihistamine.', 'G', 0),
(104, 'Cetirizine 10mg', 18, 'Tablet', 24.00, 24.00, '30049099', 5.00, 'Rack A-3', '8901010001046', 50, 120, 'Cetirizine 10mg', 'End-stage renal disease (CrCl < 10 ml/min)', 'Tablet', 'Strip of 10 tablets', 'GSK Pharma', 'Allergic rhinitis, urticaria, seasonal hay fever', 'Mild drowsiness, fatigue, dry mouth', 'Store below 25°C', 'Room Temp', 'Use only if clearly needed during pregnancy; small amounts enter breast milk.', 'OTC', 0),
(105, 'Azithromycin 500mg', 110, 'Tablet', 95.00, 95.00, '30042064', 12.00, 'Rack C-1', '8901010001053', 40, 80, 'Azithromycin 500mg', 'History of cholestatic jaundice or QT prolongation', 'Film-Coated Tablet', 'Strip of 5 tablets', 'Alembic Pharma', 'Macrolide antibiotic for bacterial pneumonia, sinusitis, and skin infections', 'Abdominal cramping, loose stools, nausea', 'Store below 25°C in original blister', 'Room Temp', 'Generally safe in pregnancy when clinically indicated; monitor infant for GI symptoms.', 'H1', 1),
(106, 'Omeprazole 20mg', 40, 'Capsule', 52.50, 52.50, '30049099', 12.00, 'Rack C-2', '8901010001060', 50, 100, 'Omeprazole 20mg', 'Known hypersensitivity to proton pump inhibitors', 'Enteric-Coated Capsule', 'Strip of 15 capsules', 'Zydus Cadila', 'GERD, peptic ulcer disease, acid reflux, H. pylori eradication adjunct', 'Headache, flatulence, mild abdominal discomfort', 'Store below 25°C protected from light and humidity', 'Room Temp', 'Use lowest effective dose if required during pregnancy/lactation.', 'OTC', 0),
(107, 'Vitamin D3 Drops', 60, 'Drops', 145.00, 145.00, '30045020', 18.00, 'Rack B-3', '8901010001077', 30, 60, 'Cholecalciferol 800IU', 'Hypercalcemia, hypervitaminosis D', 'Oral Drops', '15 ml dropper bottle', 'Abbott Healthcare', 'Prevention and treatment of Vitamin D deficiency in infants and adults', 'Rare at recommended dose; excess causes hypercalcemia', 'Store below 25°C away from direct sunlight', 'Room Temp', 'Safe at recommended daily allowance during pregnancy and lactation.', 'OTC', 0),
(108, 'Ibuprofen 400mg', 155, 'Tablet', 32.00, 32.00, '30049099', 5.00, 'Rack A-4', '8901010001084', 50, 150, 'Ibuprofen 400mg', 'Active peptic ulcer, severe renal/heart failure, 3rd trimester pregnancy', 'Sugar-Coated Tablet', 'Strip of 15 tablets', 'Abbott Healthcare', 'Anti-inflammatory analgesic for musculoskeletal pain, dental pain, and fever', 'Gastric irritation, heartburn, dyspepsia', 'Store below 25°C', 'Room Temp', 'Contraindicated in 3rd trimester of pregnancy; compatible with breastfeeding.', 'OTC', 0),
(109, 'Alprazolam 0.5mg', 45, 'Tablet', 48.00, 48.00, '30049099', 12.00, 'Vault X-1', '8901010001091', 20, 50, 'Alprazolam 0.5mg', 'Acute narrow-angle glaucoma, severe respiratory depression', 'Uncoated Tablet', 'Strip of 10 tablets', 'Torrent Pharma', 'Short-term management of acute anxiety and panic disorders', 'Sedation, impaired coordination, dependence risk on prolonged use', 'Store below 25°C in locked Schedule X cabinet', 'Room Temp', 'Avoid in pregnancy and breastfeeding due to neonatal sedation/withdrawal risk.', 'X', 1),
(110, 'Tramadol 50mg', 30, 'Capsule', 85.00, 85.00, '30049099', 12.00, 'Vault N-1', '8901010001107', 15, 40, 'Tramadol 50mg', 'Acute intoxication with alcohol/opioids, uncontrolled epilepsy', 'Capsule', 'Strip of 10 capsules', 'Zydus Cadila', 'Moderate to severe acute or chronic pain management', 'Dizziness, nausea, constipation, drowsiness', 'Store below 25°C in locked NDPS vault', 'Room Temp', 'Not recommended during pregnancy or lactation due to opioid transfer.', 'NDPS', 1),
(111, 'Dolo 500 Tablet', 180, 'Tablet', 15.00, 15.00, '30049099', 12.00, 'Rack A-1', '8901010001114', 50, 150, 'Paracetamol 500mg', 'Severe hepatic impairment, chronic alcohol dependency', 'Tablet', 'Strip of 15 tablets', 'Micro Labs Ltd', 'Antipyretic and analgesic for fever, headache, and body ache', 'Rare: nausea, allergic skin rash', 'Store below 25°C in a dry place', 'Room Temp', 'Generally considered safe in pregnancy and breastfeeding at therapeutic doses.', 'OTC', 0),
(112, 'Mox 250 Capsule', 95, 'Capsule', 52.00, 52.00, '30041020', 12.00, 'Rack A-2', '8901010001121', 40, 100, 'Amoxicillin 250mg', 'Penicillin or beta-lactam hypersensitivity', 'Capsule', 'Strip of 10 capsules', 'Sun Pharma', 'Bacterial infections of respiratory tract, ear, throat, and urinary tract', 'Mild diarrhea, nausea, rash', 'Store below 25°C away from moisture', 'Room Temp', 'Category B: compatible with pregnancy and lactation under physician guidance.', 'H', 1),
(113, 'Insulin Glargine 100IU Pen', 25, 'Injection', 480.00, 480.00, '30043110', 5.00, 'Cold Fridge-1', '8901010001138', 10, 25, 'Insulin Glargine 100IU/ml', 'Hypoglycemia episodes, hypersensitivity to insulin glargine', 'Pre-filled Pen', '3 ml disposable pen', 'Sanofi India', 'Long-acting basal insulin analog for Type 1 and Type 2 diabetes mellitus', 'Hypoglycemia, injection-site lipodystrophy', 'Refrigerate at 2°C–8°C. Do not freeze. Keep in-use pen below 25°C for max 28 days.', 'Cold Chain', 'Use under close endocrinologist monitoring during pregnancy and lactation.', 'H', 1);

INSERT INTO `salts` (`salt_id`, `salt_name`) VALUES
(1, 'Paracetamol'),
(2, 'Amoxicillin'),
(3, 'Dextromethorphan'),
(4, 'Chlorpheniramine'),
(5, 'Cetirizine'),
(6, 'Azithromycin'),
(7, 'Omeprazole'),
(8, 'Cholecalciferol'),
(9, 'Ibuprofen'),
(10, 'Alprazolam'),
(11, 'Tramadol'),
(12, 'Insulin Glargine');

INSERT INTO `med_salts` (`med_id`, `salt_id`, `strength`) VALUES
(101, 1, '500mg'),
(102, 2, '250mg'),
(103, 3, '10mg'),
(103, 4, '2mg'),
(104, 5, '10mg'),
(105, 6, '500mg'),
(106, 7, '20mg'),
(107, 8, '800IU'),
(108, 9, '400mg'),
(109, 10, '0.5mg'),
(110, 11, '50mg'),
(111, 1, '500mg'),
(112, 2, '250mg'),
(113, 12, '100IU/ml');

INSERT INTO `suppliers` (`sup_id`, `sup_name`, `sup_add`, `sup_phno`, `sup_mail`) VALUES
(201, 'MedCore Distributors', 'Industrial Estate, Bengaluru', '9900112233', 'orders@medcore.in'),
(202, 'Apex Pharma Supply', 'Peenya Phase 2, Bengaluru', '9900445566', 'supply@apexpharma.in'),
(203, 'Coastal Health Logistics', 'Baikampady, Mangalore', '9900778899', 'contact@coastalhealth.in');

INSERT INTO `med_batches` (`med_id`, `sup_id`, `batch_no`, `mfg_date`, `exp_date`, `batch_qty`, `unit_cost`) VALUES
(101, 201, 'BCH-101A', DATE_SUB(CURDATE(), INTERVAL 240 DAY), DATE_ADD(CURDATE(), INTERVAL 90 DAY), 90, 11.00),
(101, 201, 'BCH-101B', DATE_SUB(CURDATE(), INTERVAL 90 DAY), DATE_ADD(CURDATE(), INTERVAL 365 DAY), 150, 11.00),
(102, 202, 'BCH-102A', DATE_SUB(CURDATE(), INTERVAL 300 DAY), DATE_ADD(CURDATE(), INTERVAL 60 DAY), 32, 38.00),
(103, 203, 'BCH-103A', DATE_SUB(CURDATE(), INTERVAL 200 DAY), DATE_ADD(CURDATE(), INTERVAL 120 DAY), 35, 70.00),
(103, 203, 'BCH-103B', DATE_SUB(CURDATE(), INTERVAL 120 DAY), DATE_ADD(CURDATE(), INTERVAL 240 DAY), 50, 70.00),
(104, 201, 'BCH-104A', DATE_SUB(CURDATE(), INTERVAL 280 DAY), DATE_ADD(CURDATE(), INTERVAL 90 DAY), 18, 14.00),
(105, 202, 'BCH-105A', DATE_SUB(CURDATE(), INTERVAL 180 DAY), DATE_ADD(CURDATE(), INTERVAL 150 DAY), 40, 60.00),
(105, 202, 'BCH-105B', DATE_SUB(CURDATE(), INTERVAL 90 DAY), DATE_ADD(CURDATE(), INTERVAL 400 DAY), 70, 60.00),
(106, 201, 'BCH-106A', DATE_SUB(CURDATE(), INTERVAL 150 DAY), DATE_ADD(CURDATE(), INTERVAL 180 DAY), 40, 31.00),
(107, 203, 'BCH-107A', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 300 DAY), 60, 92.00),
(108, 202, 'BCH-108A', DATE_SUB(CURDATE(), INTERVAL 250 DAY), DATE_ADD(CURDATE(), INTERVAL 75 DAY), 55, 19.00),
(108, 202, 'BCH-108B', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 330 DAY), 100, 19.00),
(109, 202, 'BCH-109A', DATE_SUB(CURDATE(), INTERVAL 45 DAY), DATE_ADD(CURDATE(), INTERVAL 320 DAY), 45, 28.00),
(110, 203, 'BCH-110A', DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 335 DAY), 30, 52.00),
(111, 201, 'BCH-111A', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 360 DAY), 180, 9.50),
(112, 202, 'BCH-112A', DATE_SUB(CURDATE(), INTERVAL 45 DAY), DATE_ADD(CURDATE(), INTERVAL 290 DAY), 95, 31.00),
(113, 203, 'BCH-113A', DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 240 DAY), 25, 355.00);

-- Disable purchase trigger temporarily while inserting initial stock matching seed quantities
DROP TRIGGER IF EXISTS `trg_purchase_after_insert`;
INSERT INTO `purchase` (`p_id`, `sup_id`, `med_id`, `p_qty`, `p_cost`, `pur_date`, `mfg_date`, `exp_date`) VALUES
(301, 201, 101, 200, 2200.00, DATE_SUB(CURDATE(), INTERVAL 45 DAY), DATE_SUB(CURDATE(), INTERVAL 180 DAY), DATE_ADD(CURDATE(), INTERVAL 365 DAY)),
(302, 202, 102, 50, 1900.00, DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_SUB(CURDATE(), INTERVAL 300 DAY), DATE_ADD(CURDATE(), INTERVAL 60 DAY)),
(303, 203, 103, 90, 6300.00, DATE_SUB(CURDATE(), INTERVAL 20 DAY), DATE_SUB(CURDATE(), INTERVAL 120 DAY), DATE_ADD(CURDATE(), INTERVAL 240 DAY)),
(304, 201, 104, 40, 560.00, DATE_SUB(CURDATE(), INTERVAL 15 DAY), DATE_SUB(CURDATE(), INTERVAL 280 DAY), DATE_ADD(CURDATE(), INTERVAL 90 DAY)),
(305, 202, 105, 120, 7200.00, DATE_SUB(CURDATE(), INTERVAL 10 DAY), DATE_SUB(CURDATE(), INTERVAL 90 DAY), DATE_ADD(CURDATE(), INTERVAL 400 DAY));

DELIMITER $$
CREATE TRIGGER `trg_purchase_after_insert`
AFTER INSERT ON `purchase`
FOR EACH ROW
BEGIN
  UPDATE `meds`
  SET `med_qty` = `med_qty` + NEW.p_qty
  WHERE `med_id` = NEW.med_id;
END$$
DELIMITER ;

INSERT INTO `customer` (`c_id`, `c_fname`, `c_lname`, `c_age`, `c_sex`, `date_of_birth`, `anniversary_date`, `gender`, `blood_group`, `known_allergies`, `chronic_conditions`, `emergency_contact`, `c_phno`, `c_mail`, `loyalty_points`, `credit_limit`, `credit_due_days`, `family_id`) VALUES
(401, 'Kavya', 'Nair', 29, 'Female', '1997-04-12', '2022-06-15', 'Female', 'O+', 'Penicillin, Amoxicillin', 'Seasonal Allergic Rhinitis', 'Ramesh Nair (+91 98450 99111)', '9845011122', 'kavya.nair@example.com', 126, 2000.00, 15, NULL),
(402, 'Suresh', 'Kulkarni', 54, 'Male', '1972-09-25', '1999-11-20', 'Male', 'B+', 'Ibuprofen, NSAID', 'Hypertension, Type 2 Diabetes', 'Latha Kulkarni (+91 98450 99222)', '9845022233', 'suresh.k@example.com', 240, 5000.00, 30, NULL),
(403, 'Meera', 'Pai', 41, 'Female', '1985-02-18', NULL, 'Female', 'A+', NULL, 'Mild Bronchial Asthma', 'Prakash Pai (+91 98450 99333)', '9845033344', 'meera.pai@example.com', 65, 1000.00, 30, NULL);

INSERT INTO `customer_allergies` (`c_id`, `ingredient`, `severity`, `reaction_notes`) VALUES
(401, 'Penicillin', 'Severe', 'Hives and airway tightness — avoid all beta-lactams'),
(401, 'Amoxicillin', 'Severe', 'Beta-lactam cross-reactivity'),
(402, 'Ibuprofen', 'Moderate', 'Gastric irritation and NSAID sensitivity');

INSERT INTO `doctors` (`doctor_id`, `name`, `specialization`, `registration_no`, `phone`, `clinic`, `commission_percent`) VALUES
(1, 'Dr. Vikram Bhat (MD)', 'Internal Medicine', 'KMC-48210', '9845100101', 'City Care Clinic, Puttur', 5.00),
(2, 'Dr. Shreya Kamath', 'ENT & Respiratory', 'KMC-51904', '9845100202', 'Coastal Health Centre, Mangalore', 4.00),
(3, 'Dr. Rajeshwari Hegde', 'Pediatrics', 'KMC-39115', '9845100303', 'Little Steps Clinic, Puttur', 3.50),
(4, 'Dr. Praveen Alva', 'Orthopedics & Pain', 'KMC-62048', '9845100404', 'Alva Spine & Joint Care, Mangalore', 0.00);

INSERT INTO `prescriptions` (`rx_id`, `c_id`, `doctor_id`, `doctor_name`, `doctor_reg_no`, `rx_date`, `notes`, `status`, `verified_by`, `verified_at`) VALUES
(1, 401, 1, 'Dr. Vikram Bhat (MD)', 'KMC-48210', DATE_SUB(CURDATE(), INTERVAL 2 DAY), 'Cetirizine 10mg OD x 5 days for allergic rhinitis', 'Verified', 'Ananya Rao', NOW()),
(2, 402, 2, 'Dr. Shreya Kamath', 'KMC-51904', CURDATE(), 'Azithromycin 500mg OD x 3 days + Omeprazole 20mg', 'Pending', NULL, NULL);

DROP TRIGGER IF EXISTS `trg_sales_items_after_insert`;
INSERT INTO `sales` (`sale_id`, `c_id`, `s_date`, `s_time`, `subtotal_amt`, `bill_discount_type`, `bill_discount_value`, `bill_discount_amt`, `taxable_amt`, `cgst_amt`, `sgst_amt`, `round_off`, `total_amt`, `discount_amt`, `points_redeemed`, `points_earned`, `status`, `e_id`) VALUES
(1, 401, DATE_SUB(CURDATE(), INTERVAL 5 DAY), '10:15:00', 261.00, 'none', 0.00, 0.00, 233.04, 13.98, 13.98, 0.00, 261.00, 0.00, 0, 26, 'Finalized', 2),
(2, 402, DATE_SUB(CURDATE(), INTERVAL 2 DAY), '15:40:00', 224.00, 'none', 0.00, 0.00, 205.72, 9.15, 9.13, 0.00, 224.00, 0.00, 0, 22, 'Finalized', 1),
(3, 403, CURDATE(), '09:30:00', 190.00, 'none', 0.00, 0.00, 169.64, 10.18, 10.18, 0.00, 190.00, 0.00, 0, 19, 'Finalized', 2);

INSERT INTO `sales_items` (`sale_id`, `med_id`, `sale_qty`, `hsn_code`, `mrp`, `unit_price`, `gst_percent`, `taxable_amt`, `cgst_amt`, `sgst_amt`, `tot_price`, `batch_no`) VALUES
(1, 101, 2, '30049099', 18.50, 18.50, 12.00, 33.04, 1.98, 1.98, 37.00, 'BCH-101A'),
(1, 103, 2, '30049069', 112.00, 112.00, 12.00, 200.00, 12.00, 12.00, 224.00, 'BCH-103A'),
(2, 102, 2, '30041020', 64.00, 64.00, 12.00, 114.29, 6.86, 6.85, 128.00, 'BCH-102A'),
(2, 104, 4, '30049099', 24.00, 24.00, 5.00, 91.43, 2.29, 2.28, 96.00, 'BCH-104A'),
(3, 105, 2, '30042064', 95.00, 95.00, 12.00, 169.64, 10.18, 10.18, 190.00, 'BCH-105A');

INSERT INTO `sales_payments` (`sale_id`, `payment_mode`, `amount`, `reference_no`) VALUES
(1, 'UPI', 200.00, 'UPI4029182736'),
(1, 'Cash', 61.00, NULL),
(2, 'Card', 224.00, 'CARD-4821'),
(3, 'Cash', 190.00, NULL);

DELIMITER $$
CREATE TRIGGER `trg_sales_items_after_insert`
AFTER INSERT ON `sales_items`
FOR EACH ROW
BEGIN
  UPDATE `meds`
  SET `med_qty` = GREATEST(0, `med_qty` - NEW.sale_qty)
  WHERE `med_id` = NEW.med_id;
END$$
DELIMITER ;

INSERT INTO `drug_interactions` (`med_id_1`, `med_id_2`, `severity`, `description`) VALUES
(101, 108, 'Mild', 'Combined Paracetamol + Ibuprofen increases GI/renal monitoring need in dehydrated or elderly patients; space doses carefully.'),
(102, 105, 'Moderate', 'Concurrent bacteriostatic macrolide (Azithromycin) and bactericidal penicillin (Amoxicillin) may reduce beta-lactam efficacy.'),
(103, 104, 'Moderate', 'Additive CNS sedation and drowsiness when combining Chlorpheniramine cough syrup with Cetirizine.'),
(106, 105, 'Mild', 'Omeprazole may alter gastric pH and slightly affect absorption kinetics; monitor clinical response.');

INSERT INTO `purchase_orders` (`po_id`, `sup_id`, `order_date`, `expected_date`, `status`, `total_cost`, `notes`, `created_by`) VALUES
(1, 202, DATE_SUB(CURDATE(), INTERVAL 2 DAY), DATE_ADD(CURDATE(), INTERVAL 3 DAY), 'Ordered', 3800.00, 'Urgent antibiotic restock for low-stock alert', 'admin'),
(2, 201, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 5 DAY), 'Draft', 1680.00, 'Cetirizine & Omeprazole replenishment', 'admin');

INSERT INTO `purchase_order_items` (`po_id`, `med_id`, `ordered_qty`, `unit_cost`, `batch_no`, `mfg_date`, `exp_date`) VALUES
(1, 102, 100, 38.00, 'BCH-102B', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 365 DAY)),
(2, 104, 120, 14.00, NULL, NULL, NULL);

INSERT INTO `returns` (`return_type`, `sale_id`, `sup_id`, `med_id`, `batch_no`, `return_qty`, `refund_amount`, `reason`, `refund_status`, `return_date`, `processed_by`) VALUES
('Customer', 1, NULL, 101, 'BCH-101A', 1, 18.50, 'Customer purchased extra strip by mistake (unopened)', 'Refunded', DATE_SUB(CURDATE(), INTERVAL 3 DAY), 'Ananya Rao'),
('Supplier', NULL, 202, 102, 'BCH-102A', 5, 190.00, 'Near-expiry outer carton damage reported on audit', 'Credited', DATE_SUB(CURDATE(), INTERVAL 1 DAY), 'admin');

INSERT INTO `loyalty_transactions` (`c_id`, `sale_id`, `tx_type`, `points`, `remaining_points`, `expires_at`, `is_expired`, `description`) VALUES
(401, 1, 'Earn', 26, 26, DATE_ADD(CURDATE(), INTERVAL 11 MONTH), 0, 'Points earned on Invoice #1'),
(401, NULL, 'Adjust', 100, 100, DATE_ADD(CURDATE(), INTERVAL 10 MONTH), 0, 'Welcome loyalty bonus'),
(402, 2, 'Earn', 22, 22, DATE_ADD(CURDATE(), INTERVAL 12 MONTH), 0, 'Points earned on Invoice #2'),
(402, NULL, 'Adjust', 218, 218, DATE_ADD(CURDATE(), INTERVAL 9 MONTH), 0, 'Senior citizen loyalty balance'),
(403, 3, 'Earn', 19, 19, DATE_ADD(CURDATE(), INTERVAL 12 MONTH), 0, 'Points earned on Invoice #3'),
(403, NULL, 'Adjust', 46, 46, DATE_ADD(CURDATE(), INTERVAL 20 DAY), 0, 'Opening loyalty balance (expiring soon)');

INSERT INTO `controlled_register` (`entry_date`, `sale_id`, `med_id`, `drug_schedule`, `batch_no`, `qty_dispensed`, `patient_name`, `patient_age`, `patient_address`, `doctor_name`, `doctor_reg_no`, `pharmacist_id`, `balance_after`) VALUES
(CURDATE(), 3, 105, 'H1', 'BCH-105A', 2, 'Meera Pai', 41, 'Main Road, Puttur, Karnataka', 'Dr. Shreya Kamath', 'KMC-51904', 2, 110);

INSERT INTO `notifications` (`user_role`, `user_id`, `type`, `title`, `message`, `link`, `dedupe_key`, `alert_date`, `is_read`) VALUES
('all', NULL, 'system', 'Notification Center Active', 'Configure in-app and daily email alert preferences from Notification Preferences or schedule cron/daily_alerts.php.', 'notification-preferences.php', 'welcome:v250', DATE_SUB(CURDATE(), INTERVAL 1 DAY), 0);

INSERT INTO `locations` (`location_id`, `name`, `code`, `location_type`, `description`, `is_default`) VALUES
(1, 'Main Counter', 'MAIN', 'Counter', 'Primary front-counter dispensing shelves', 1),
(2, 'Back Store', 'BACK', 'BackStore', 'Reserve carton and bulk backroom stock', 0),
(3, 'Cold Storage', 'COLD', 'ColdStorage', '2°C–8°C medical refrigerator for cold-chain stock', 0),
(4, 'Branch Store', 'BRANCH', 'Branch', 'Secondary dispensing branch location', 0);

INSERT INTO `batch_location_stock` (`batch_id`, `location_id`, `qty`)
SELECT b.batch_id,
       CASE WHEN m.storage_category = 'Cold Chain' THEN 3 ELSE 1 END,
       b.batch_qty
FROM `med_batches` b
INNER JOIN `meds` m ON m.med_id = b.med_id
WHERE b.batch_qty > 0;

INSERT INTO `grns` (`grn_id`, `grn_no`, `po_id`, `sup_id`, `grn_date`, `notes`, `created_by`) VALUES
(1, 'GRN-2026-0001', NULL, 201, DATE_SUB(CURDATE(), INTERVAL 45 DAY), 'Initial Paracetamol & Cetirizine receipt', 'admin'),
(2, 'GRN-2026-0002', NULL, 202, DATE_SUB(CURDATE(), INTERVAL 30 DAY), 'Antibiotic replenishment receipt', 'admin');

INSERT INTO `grn_items` (`grn_id`, `po_item_id`, `med_id`, `batch_no`, `mfg_date`, `exp_date`, `accepted_qty`, `rejected_qty`, `free_qty`, `mrp`, `purchase_rate`, `gst_percent`, `discount_amt`, `line_total`, `effective_unit_cost`, `margin_pct`) VALUES
(1, NULL, 101, 'BCH-101B', DATE_SUB(CURDATE(), INTERVAL 90 DAY), DATE_ADD(CURDATE(), INTERVAL 365 DAY), 140, 2, 10, 18.50, 11.79, 12.00, 0.00, 1848.67, 11.00, 33.40),
(2, NULL, 102, 'BCH-102A', DATE_SUB(CURDATE(), INTERVAL 300 DAY), DATE_ADD(CURDATE(), INTERVAL 60 DAY), 32, 0, 0, 64.00, 38.00, 12.00, 0.00, 1361.92, 38.00, 33.50);

INSERT INTO `purchase_invoices` (`invoice_id`, `sup_id`, `po_id`, `grn_id`, `supplier_bill_no`, `bill_date`, `due_date`, `subtotal_amt`, `gst_amt`, `discount_amt`, `freight_amt`, `total_amt`, `paid_amt`, `status`, `notes`, `created_by`) VALUES
(1, 201, NULL, 1, 'MC-INV-2026-101', DATE_SUB(CURDATE(), INTERVAL 45 DAY), DATE_SUB(CURDATE(), INTERVAL 15 DAY), 1650.60, 198.07, 0.00, 150.00, 1998.67, 1000.00, 'Partial', 'Net 30 days supplier bill', 'admin'),
(2, 202, NULL, 2, 'APX-2026-204', DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 15 DAY), 1216.00, 145.92, 0.00, 0.00, 1361.92, 0.00, 'Unpaid', 'Net 45 days credit invoice', 'admin');

INSERT INTO `supplier_payments` (`payment_id`, `sup_id`, `payment_date`, `payment_mode`, `reference_no`, `amount`, `unallocated_amt`, `is_advance`, `notes`, `created_by`) VALUES
(1, 201, DATE_SUB(CURDATE(), INTERVAL 20 DAY), 'Bank', 'NEFT-88291033', 1000.00, 0.00, 0, 'Partial payment against MC-INV-2026-101', 'admin');

INSERT INTO `supplier_payment_allocations` (`payment_id`, `invoice_id`, `allocated_amt`) VALUES
(1, 1, 1000.00);

INSERT INTO `customer_credit_entries` (`c_id`, `sale_id`, `entry_type`, `amount`, `payment_mode`, `reference_no`, `due_date`, `paid_amt`, `status`, `notes`, `created_by`) VALUES
(402, NULL, 'Charge', 450.00, 'Credit', 'OPENING-KHATA', DATE_SUB(CURDATE(), INTERVAL 10 DAY), 0.00, 'Unpaid', 'Opening monthly chronic refill khata balance', 'admin');

INSERT INTO `chronic_refills` (`c_id`, `sale_id`, `med_id`, `med_name`, `qty`, `interval_days`, `last_filled_date`, `next_due_date`, `status`, `notes`, `created_by`) VALUES
(402, 2, 106, 'Omeprazole 20mg', 2, 30, DATE_SUB(CURDATE(), INTERVAL 28 DAY), DATE_ADD(CURDATE(), INTERVAL 2 DAY), 'Active', 'Daily gastric protection refill', 'admin'),
(401, 1, 104, 'Cetirizine 10mg', 1, 15, DATE_SUB(CURDATE(), INTERVAL 15 DAY), CURDATE(), 'Active', 'Seasonal allergic rhinitis refill', 'Ananya Rao');

INSERT INTO `promotions` (`code`, `name`, `promo_type`, `discount_value`, `min_cart_value`, `scope_type`, `scope_value`, `free_med_id`, `free_qty`, `valid_from`, `valid_to`, `max_uses`, `per_customer_limit`, `used_count`, `is_active`, `target_customer_id`, `occasion_type`, `created_by`) VALUES
('SAVE10', '10% Off Orders Above ₹100', 'percent', 10.00, 100.00, 'all', '', NULL, 1, DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 365 DAY), 500, 5, 0, 1, NULL, 'general', 'admin'),
('FLAT25', 'Flat ₹25 Off Above ₹150', 'flat', 25.00, 150.00, 'all', '', NULL, 1, DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 365 DAY), 250, 3, 0, 1, NULL, 'general', 'admin'),
('TABBOGO', 'Buy 1 Get 1 Free on Tablets', 'bogo', 0.00, 0.00, 'category', 'Tablet', NULL, 1, DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 365 DAY), 100, 2, 0, 1, NULL, 'general', 'admin');
