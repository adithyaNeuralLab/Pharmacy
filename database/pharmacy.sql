-- ============================================================================
-- Pharmacy Management System (Pharmacia DBMS) - Complete MySQL Schema & Seed
-- Compatible with MySQL 5.7+ / 8.0+ and MariaDB 10.3+ (XAMPP / WAMP / Laragon)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `pharmacy`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `pharmacy`;

SET FOREIGN_KEY_CHECKS = 0;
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
-- 4. Medicines Inventory
-- ----------------------------------------------------------------------------
CREATE TABLE `meds` (
  `med_id` INT NOT NULL,
  `med_name` VARCHAR(100) NOT NULL,
  `med_qty` INT NOT NULL DEFAULT 0,
  `category` VARCHAR(50) NOT NULL,
  `med_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `location_rack` VARCHAR(50) NOT NULL,
  PRIMARY KEY (`med_id`),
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
-- 6. Stock Purchases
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
-- 7. Customers
-- ----------------------------------------------------------------------------
CREATE TABLE `customer` (
  `c_id` INT NOT NULL,
  `c_fname` VARCHAR(50) NOT NULL,
  `c_lname` VARCHAR(50) NOT NULL,
  `c_age` INT NOT NULL,
  `c_sex` VARCHAR(15) NOT NULL,
  `c_phno` VARCHAR(20) NOT NULL,
  `c_mail` VARCHAR(100) NOT NULL,
  PRIMARY KEY (`c_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. Sales Invoices
-- ----------------------------------------------------------------------------
CREATE TABLE `sales` (
  `sale_id` INT NOT NULL AUTO_INCREMENT,
  `c_id` INT NOT NULL,
  `s_date` DATE DEFAULT NULL,
  `s_time` TIME DEFAULT NULL,
  `total_amt` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `e_id` INT NOT NULL,
  PRIMARY KEY (`sale_id`),
  KEY `idx_sales_date` (`s_date`),
  CONSTRAINT `fk_sales_customer` FOREIGN KEY (`c_id`) REFERENCES `customer` (`c_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sales_employee` FOREIGN KEY (`e_id`) REFERENCES `employee` (`e_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. Sales Line Items
-- ----------------------------------------------------------------------------
CREATE TABLE `sales_items` (
  `sale_id` INT NOT NULL,
  `med_id` INT NOT NULL,
  `sale_qty` INT NOT NULL,
  `tot_price` DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (`sale_id`, `med_id`),
  CONSTRAINT `fk_si_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sale_id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_si_med` FOREIGN KEY (`med_id`) REFERENCES `meds` (`med_id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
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
  SET `total_amt` = COALESCE((SELECT SUM(`tot_price`) FROM `sales_items` WHERE `sale_id` = OLD.sale_id), 0.00)
  WHERE `sale_id` = OLD.sale_id;
END$$

-- ============================================================================
-- Stored Procedures & Functions
-- ============================================================================

DROP PROCEDURE IF EXISTS `TOTAL_AMT`$$
CREATE PROCEDURE `TOTAL_AMT`(IN `sid` INT, OUT `total` DECIMAL(10,2))
BEGIN
  SELECT COALESCE(SUM(`tot_price`), 0.00) INTO `total`
  FROM `sales_items`
  WHERE `sale_id` = `sid`;

  UPDATE `sales`
  SET `total_amt` = `total`
  WHERE `sale_id` = `sid`;
END$$

DROP PROCEDURE IF EXISTS `STOCK`$$
CREATE PROCEDURE `STOCK`()
BEGIN
  SELECT `med_id`, `med_name`, `med_qty`, `category`, `med_price`, `location_rack`
  FROM `meds`
  WHERE `med_qty` < 50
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
    `location_rack` AS `medlocation`
  FROM `meds`
  WHERE CONCAT_WS(' ', `med_id`, `med_name`, `category`, `location_rack`) LIKE CONCAT('%', `query_str`, '%')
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
-- Seed Data (Demo Accounts & Sample Pharmacy Dataset)
-- ============================================================================

INSERT INTO `employee` (`e_id`, `e_fname`, `e_lname`, `bdate`, `e_age`, `e_sex`, `e_type`, `e_jdate`, `e_sal`, `e_phno`, `e_mail`, `e_add`) VALUES
(1, 'Admin', 'Manager', '1990-05-14', 35, 'Male', 'Manager', '2021-01-10', 65000.00, '9876500001', 'admin@pharmacia.local', 'Main Pharmacy Block, Puttur'),
(2, 'Ananya', 'Rao', '1995-08-22', 30, 'Female', 'Pharmacist', '2022-03-15', 38000.00, '9876543210', 'ananya.rao@pharmacia.local', 'MG Road, Mangalore'),
(3, 'Rohan', 'Shetty', '1993-11-04', 32, 'Male', 'Pharmacist', '2023-06-01', 36000.00, '9876543211', 'rohan.shetty@pharmacia.local', 'Balmatta, Mangalore');

INSERT INTO `admin` (`id`, `a_username`, `a_password`) VALUES
(1, 'admin', 'admin123');

INSERT INTO `emplogin` (`e_id`, `e_username`, `e_pass`) VALUES
(2, 'pharmacist', 'pharma123'),
(3, 'rohan', 'rohan123');

INSERT INTO `meds` (`med_id`, `med_name`, `med_qty`, `category`, `med_price`, `location_rack`) VALUES
(101, 'Paracetamol 500mg', 240, 'Tablet', 18.50, 'Rack A-1'),
(102, 'Amoxicillin 250mg', 32, 'Capsule', 64.00, 'Rack A-2'),
(103, 'Cough Relief Syrup 100ml', 85, 'Syrup', 112.00, 'Rack B-1'),
(104, 'Cetirizine 10mg', 18, 'Tablet', 24.00, 'Rack A-3'),
(105, 'Azithromycin 500mg', 110, 'Tablet', 95.00, 'Rack C-1'),
(106, 'Omeprazole 20mg', 40, 'Capsule', 52.50, 'Rack C-2'),
(107, 'Vitamin D3 Drops', 60, 'Syrup', 145.00, 'Rack B-3'),
(108, 'Ibuprofen 400mg', 155, 'Tablet', 32.00, 'Rack A-4');

INSERT INTO `suppliers` (`sup_id`, `sup_name`, `sup_add`, `sup_phno`, `sup_mail`) VALUES
(201, 'MedCore Distributors', 'Industrial Estate, Bengaluru', '9900112233', 'orders@medcore.in'),
(202, 'Apex Pharma Supply', 'Peenya Phase 2, Bengaluru', '9900445566', 'supply@apexpharma.in'),
(203, 'Coastal Health Logistics', 'Baikampady, Mangalore', '9900778899', 'contact@coastalhealth.in');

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

INSERT INTO `customer` (`c_id`, `c_fname`, `c_lname`, `c_age`, `c_sex`, `c_phno`, `c_mail`) VALUES
(401, 'Kavya', 'Nair', 29, 'Female', '9845011122', 'kavya.nair@example.com'),
(402, 'Suresh', 'Kulkarni', 54, 'Male', '9845022233', 'suresh.k@example.com'),
(403, 'Meera', 'Pai', 41, 'Female', '9845033344', 'meera.pai@example.com');

DROP TRIGGER IF EXISTS `trg_sales_items_after_insert`;
INSERT INTO `sales` (`sale_id`, `c_id`, `s_date`, `s_time`, `total_amt`, `e_id`) VALUES
(1, 401, DATE_SUB(CURDATE(), INTERVAL 5 DAY), '10:15:00', 261.00, 2),
(2, 402, DATE_SUB(CURDATE(), INTERVAL 2 DAY), '15:40:00', 224.00, 1),
(3, 403, CURDATE(), '09:30:00', 190.00, 2);

INSERT INTO `sales_items` (`sale_id`, `med_id`, `sale_qty`, `tot_price`) VALUES
(1, 101, 2, 37.00),
(1, 103, 2, 224.00),
(2, 102, 2, 128.00),
(2, 104, 4, 96.00),
(3, 105, 2, 190.00);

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
