-- ============================================================================
-- Pharmacy Management System (Pharmacia DBMS) - Complete MySQL Schema & Seed
-- Compatible with MySQL 5.7+ / 8.0+ and MariaDB 10.3+ (XAMPP / WAMP / Laragon)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `pharmacy`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `pharmacy`;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `loyalty_transactions`;
DROP TABLE IF EXISTS `returns`;
DROP TABLE IF EXISTS `purchase_order_items`;
DROP TABLE IF EXISTS `purchase_orders`;
DROP TABLE IF EXISTS `prescriptions`;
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
  `location_rack` VARCHAR(50) NOT NULL,
  `barcode` VARCHAR(64) DEFAULT NULL,
  `min_stock` INT NOT NULL DEFAULT 50,
  `reorder_qty` INT NOT NULL DEFAULT 100,
  `composition` VARCHAR(255) NOT NULL DEFAULT '',
  `contraindications` TEXT DEFAULT NULL,
  `requires_rx` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`med_id`),
  UNIQUE KEY `uq_med_barcode` (`barcode`),
  KEY `idx_med_name` (`med_name`),
  KEY `idx_med_qty` (`med_qty`)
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
  PRIMARY KEY (`sup_id`)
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
  `status` ENUM('Draft', 'Ordered', 'Received', 'Cancelled') NOT NULL DEFAULT 'Draft',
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
-- 9. Customers (with Loyalty Points)
-- ----------------------------------------------------------------------------
CREATE TABLE `customer` (
  `c_id` INT NOT NULL,
  `c_fname` VARCHAR(50) NOT NULL,
  `c_lname` VARCHAR(50) NOT NULL,
  `c_age` INT NOT NULL,
  `c_sex` VARCHAR(15) NOT NULL,
  `c_phno` VARCHAR(20) NOT NULL,
  `c_mail` VARCHAR(100) NOT NULL,
  `loyalty_points` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`c_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. Digital Prescriptions
-- ----------------------------------------------------------------------------
CREATE TABLE `prescriptions` (
  `rx_id` INT NOT NULL AUTO_INCREMENT,
  `c_id` INT NOT NULL,
  `doctor_name` VARCHAR(100) NOT NULL,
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
  CONSTRAINT `fk_rx_customer` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. Sales Invoices & Line Items
-- ----------------------------------------------------------------------------
CREATE TABLE `sales` (
  `sale_id` INT NOT NULL AUTO_INCREMENT,
  `c_id` INT NOT NULL,
  `s_date` DATE DEFAULT NULL,
  `s_time` TIME DEFAULT NULL,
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
  `tot_price` DECIMAL(10,2) NOT NULL,
  `batch_no` VARCHAR(60) DEFAULT NULL,
  PRIMARY KEY (`sale_id`, `med_id`),
  CONSTRAINT `fk_si_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_si_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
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
-- 14. Customer Loyalty Ledger
-- ----------------------------------------------------------------------------
CREATE TABLE `loyalty_transactions` (
  `tx_id` INT NOT NULL AUTO_INCREMENT,
  `c_id` INT NOT NULL,
  `sale_id` INT DEFAULT NULL,
  `tx_type` ENUM('Earn', 'Redeem', 'Adjust') NOT NULL,
  `points` INT NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`tx_id`),
  KEY `idx_loy_cust` (`c_id`),
  CONSTRAINT `fk_loy_cust` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_loy_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE SET NULL ON UPDATE CASCADE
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
  SET `total_amt` = GREATEST(0.00, COALESCE((SELECT SUM(`tot_price`) FROM `sales_items` WHERE `sale_id` = OLD.sale_id), 0.00) - `discount_amt`)
  WHERE `sale_id` = OLD.sale_id;
END$$

-- ============================================================================
-- Stored Procedures & Functions
-- ============================================================================

DROP PROCEDURE IF EXISTS `TOTAL_AMT`$$
CREATE PROCEDURE `TOTAL_AMT`(IN `sid` INT, OUT `total` DECIMAL(10,2))
BEGIN
  DECLARE `raw_total` DECIMAL(10,2) DEFAULT 0.00;
  DECLARE `disc` DECIMAL(10,2) DEFAULT 0.00;

  SELECT COALESCE(SUM(`tot_price`), 0.00) INTO `raw_total`
  FROM `sales_items`
  WHERE `sale_id` = `sid`;

  SELECT COALESCE(`discount_amt`, 0.00) INTO `disc`
  FROM `sales`
  WHERE `sale_id` = `sid`
  LIMIT 1;

  SET `total` = GREATEST(0.00, `raw_total` - `disc`);

  UPDATE `sales`
  SET `total_amt` = `total`
  WHERE `sale_id` = `sid`;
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
  SELECT `p_id`, `sup_id`, `med_id`, `p_qty`, `p_cost`, `pur_date`, `mfg_date`, `exp_date`
  FROM `purchase`
  WHERE `exp_date` <= DATE_ADD(CURDATE(), INTERVAL 6 MONTH)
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
    `location_rack` AS `medlocation`,
    `barcode` AS `medbarcode`,
    `composition` AS `medcomposition`,
    `requires_rx` AS `requiresrx`
  FROM `meds`
  WHERE CONCAT_WS(' ', `med_id`, `med_name`, `category`, `location_rack`, COALESCE(`barcode`, ''), `composition`) LIKE CONCAT('%', `query_str`, '%')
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
-- Seed Data (Demo Accounts & Rich Sample Pharmacy Dataset)
-- ============================================================================

INSERT INTO `employee` (`e_id`, `e_fname`, `e_lname`, `bdate`, `e_age`, `e_sex`, `e_type`, `e_jdate`, `e_sal`, `e_phno`, `e_mail`, `e_add`) VALUES
(1, 'Admin', 'Manager', '1990-05-14', 35, 'Male', 'Manager', '2021-01-10', 65000.00, '9876500001', 'admin@pharmacia.local', 'Main Pharmacy Block, Puttur'),
(2, 'Ananya', 'Rao', '1995-08-22', 30, 'Female', 'Pharmacist', '2022-03-15', 38000.00, '9876543210', 'ananya.rao@pharmacia.local', 'MG Road, Mangalore'),
(3, 'Rohan', 'Shetty', '1993-11-04', 32, 'Male', 'Pharmacist', '2023-06-01', 36000.00, '9876543211', 'rohan.shetty@pharmacia.local', 'Balmatta, Mangalore');

INSERT INTO `admin` (`id`, `a_username`, `a_password`) VALUES
(1, 'admin', '$2y$12$JWY0oZqzve9eWTTaTbOIhO52trDicFWybF1UWQsq08tdtN4FfrDuq');

INSERT INTO `emplogin` (`e_id`, `e_username`, `e_pass`) VALUES
(2, 'pharmacist', '$2y$12$TcXo8YmMvy8TovRj4Ox8xuE8ATs1gt1mtCpC5vAKRYsYAx7Od6TaC'),
(3, 'rohan', '$2y$12$q.7lCZMgtnaVcFY1c5LEM..GZQ9wgeovArxFC7lfmLRVxlL4wcjZi');

INSERT INTO `meds` (`med_id`, `med_name`, `med_qty`, `category`, `med_price`, `location_rack`, `barcode`, `min_stock`, `reorder_qty`, `composition`, `contraindications`, `requires_rx`) VALUES
(101, 'Paracetamol 500mg', 240, 'Tablet', 18.50, 'Rack A-1', '8901010001015', 50, 150, 'Acetaminophen (Paracetamol) 500mg', 'Severe hepatic impairment, chronic alcohol dependency', 0),
(102, 'Amoxicillin 250mg', 32, 'Capsule', 64.00, 'Rack A-2', '8901010001022', 50, 100, 'Amoxicillin Trihydrate 250mg', 'Penicillin or beta-lactam hypersensitivity', 1),
(103, 'Cough Relief Syrup 100ml', 85, 'Syrup', 112.00, 'Rack B-1', '8901010001039', 40, 80, 'Dextromethorphan 10mg + Chlorpheniramine 2mg / 5ml', 'MAO inhibitor therapy within 14 days, narrow-angle glaucoma', 0),
(104, 'Cetirizine 10mg', 18, 'Tablet', 24.00, 'Rack A-3', '8901010001046', 50, 120, 'Cetirizine Hydrochloride 10mg', 'End-stage renal disease (CrCl < 10 ml/min)', 0),
(105, 'Azithromycin 500mg', 110, 'Tablet', 95.00, 'Rack C-1', '8901010001053', 40, 80, 'Azithromycin Dihydrate 500mg', 'History of cholestatic jaundice or QT prolongation', 1),
(106, 'Omeprazole 20mg', 40, 'Capsule', 52.50, 'Rack C-2', '8901010001060', 50, 100, 'Omeprazole Magnesium 20mg', 'Known hypersensitivity to proton pump inhibitors', 0),
(107, 'Vitamin D3 Drops', 60, 'Drops', 145.00, 'Rack B-3', '8901010001077', 30, 60, 'Cholecalciferol (Vitamin D3) 800 IU/ml', 'Hypercalcemia, hypervitaminosis D', 0),
(108, 'Ibuprofen 400mg', 155, 'Tablet', 32.00, 'Rack A-4', '8901010001084', 50, 150, 'Ibuprofen 400mg (NSAID)', 'Active peptic ulcer, severe renal/heart failure, 3rd trimester pregnancy', 0);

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
(108, 202, 'BCH-108B', DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL 330 DAY), 100, 19.00);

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

INSERT INTO `customer` (`c_id`, `c_fname`, `c_lname`, `c_age`, `c_sex`, `c_phno`, `c_mail`, `loyalty_points`) VALUES
(401, 'Kavya', 'Nair', 29, 'Female', '9845011122', 'kavya.nair@example.com', 126),
(402, 'Suresh', 'Kulkarni', 54, 'Male', '9845022233', 'suresh.k@example.com', 240),
(403, 'Meera', 'Pai', 41, 'Female', '9845033344', 'meera.pai@example.com', 65);

INSERT INTO `prescriptions` (`rx_id`, `c_id`, `doctor_name`, `rx_date`, `notes`, `status`, `verified_by`, `verified_at`) VALUES
(1, 401, 'Dr. Vikram Bhat (MD)', DATE_SUB(CURDATE(), INTERVAL 2 DAY), 'Amoxicillin 250mg TID x 5 days for acute throat infection', 'Verified', 'Ananya Rao', NOW()),
(2, 402, 'Dr. Shreya Kamath', CURDATE(), 'Azithromycin 500mg OD x 3 days + Omeprazole 20mg', 'Pending', NULL, NULL);

DROP TRIGGER IF EXISTS `trg_sales_items_after_insert`;
INSERT INTO `sales` (`sale_id`, `c_id`, `s_date`, `s_time`, `total_amt`, `discount_amt`, `points_redeemed`, `points_earned`, `status`, `e_id`) VALUES
(1, 401, DATE_SUB(CURDATE(), INTERVAL 5 DAY), '10:15:00', 261.00, 0.00, 0, 26, 'Finalized', 2),
(2, 402, DATE_SUB(CURDATE(), INTERVAL 2 DAY), '15:40:00', 224.00, 0.00, 0, 22, 'Finalized', 1),
(3, 403, CURDATE(), '09:30:00', 190.00, 0.00, 0, 19, 'Finalized', 2);

INSERT INTO `sales_items` (`sale_id`, `med_id`, `sale_qty`, `tot_price`, `batch_no`) VALUES
(1, 101, 2, 37.00, 'BCH-101A'),
(1, 103, 2, 224.00, 'BCH-103A'),
(2, 102, 2, 128.00, 'BCH-102A'),
(2, 104, 4, 96.00, 'BCH-104A'),
(3, 105, 2, 190.00, 'BCH-105A');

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

INSERT INTO `loyalty_transactions` (`c_id`, `sale_id`, `tx_type`, `points`, `description`) VALUES
(401, 1, 'Earn', 26, 'Points earned on Invoice #1'),
(401, NULL, 'Adjust', 100, 'Welcome loyalty bonus'),
(402, 2, 'Earn', 22, 'Points earned on Invoice #2'),
(402, NULL, 'Adjust', 218, 'Senior citizen loyalty balance'),
(403, 3, 'Earn', 19, 'Points earned on Invoice #3'),
(403, NULL, 'Adjust', 46, 'Opening loyalty balance');
