# Pharmacia — Pharmacy Management System (PHP & MySQL)

A modern, responsive **Pharmacy & Drug Database Management System (DBMS)** built with **PHP**, **MySQL**, **HTML5**, **CSS3**, and **Vanilla JavaScript**. It provides separate portals for **Administrators** and **Pharmacists** to manage medicine inventory, suppliers, stock purchases, employees, customers, point-of-sale (POS) billing, and financial/expiry analytics.

---

## Key Features

### Role-Based Portals
- **Administrator Portal (`mainpage.php` -> `adminmainpage.php`)**
  - Live KPI dashboard: total medicines, stock units, total sales revenue, low-stock count (`< min_stock`), expiring batches (`<= 6 months`), 7-day sales revenue mini chart, and stock-by-category breakdown.
  - Full CRUD for **Medicines** (with EAN/UPC barcodes, reorder thresholds, composition, contraindications & Rx flag), **Suppliers**, **Stock Purchases**, **Employees**, and **Customers**.
  - **Batch-wise Inventory & FEFO** (`batches.php`): Track batch numbers, manufacturing/expiry dates, batch quantities, and automatic **First Expiry, First Out (FEFO)** stock allocation.
  - **Automatic Reorder Suggestions & Purchase Orders** (`reorder-suggestions.php`, `purchase-orders.php`, `po-view.php`): Detect below-minimum stock, auto-generate Draft POs by supplier, track `Draft -> Ordered -> Received`, and receive batches directly into stock.
  - **Clinical & POS** (`pos1.php`, `pos2.php`, `prescriptions.php`, `drug-interactions.php`, `returns.php`, `loyalty.php`): Barcode scanning (USB wedge + camera `BarcodeDetector`), live drug interaction & contraindication warnings, digital prescription upload/verification/linking, customer & supplier returns/refunds, and loyalty point earning/redemption (`1 pt per ₹10`, `1 pt = ₹1.00`).
  - **Analytics & Reports**: Low-stock report (`CALL STOCK()`), 6-month expiry report (`CALL EXPIRY()`), date-range Transaction & Profit report (`P_AMT`, `S_AMT`), and 1-click **CSV Export**.
- **Pharmacist Portal (`mainpage1.php` -> `pharmmainpage.php`)**
  - Counter dashboard with stock snapshot, recent invoices, and personal sales totals.
  - Fast **Inventory Lookup** (`CALL SEARCH_INVENTORY()`) & **Batches & FEFO** lookup with barcode scanning and stock-status filter chips.
  - **Digital Prescriptions**, **Drug Interaction Checker**, **Customer Returns**, **Customer Loyalty**, and **My Sales History** (`pharm-sales.php`).
  - Streamlined **POS Counter** (`pharm-pos1.php`, `pharm-pos2.php`) with barcode scanning, FEFO batch dispensing, live interaction alerts, loyalty redemption, and print-ready receipts.

### UI, UX & Security Enhancements
- **Clean Sectioned Navigation & Dark Mode**: Single-click sectioned sidebar on desktop, slide-over drawer on mobile/tablet, system-aware light/dark theme (`color-scheme` + `localStorage` persistence) across both portals and login screens, plus 1-click demo credential fill.
- **Interactive Data Tables**: Instant client-side search filtering (`/` keyboard shortcut), status filter chips, sortable columns (`Intl.Collator` + numeric sorting), and CSV export of visible rows.
- **Accessible Native Modals**: `<dialog>` confirmation modal for all destructive delete actions, submitted via `POST` with CSRF tokens.
- **Database Integrity & Security**: Prepared statements (`mysqli`), CSRF protection across mutations, HTML output escaping, role-guarded sessions, and MySQL triggers/stored routines.

---

## Tech Stack

| Layer | Technology |
| :--- | :--- |
| Backend | PHP 8.x (MySQLi) |
| Database | MySQL 5.7+ / 8.0+ or MariaDB 10.3+ |
| Frontend | Semantic HTML5, Modern CSS3 (Grid, Flexbox, CSS Variables, `@media print`), Vanilla JS |

---

## Project Structure

```text
PHARMACY/
├── assets/
│   ├── css/app.css           # Unified responsive design system & dark mode
│   └── js/app.js             # Sidebar drawer, table sort/filter, theme toggle, modal dialogs
├── database/
│   └── pharmacy.sql          # Full MySQL schema, triggers, stored procedures, functions & seed data
├── includes/
│   ├── auth.php              # Session guards, CSRF tokens, flash messages, formatting helpers
│   ├── icons.php             # Inline SVG icon helper
│   ├── layout.php            # Shared page shell, sidebar navigation, topbar
│   ├── pharmacy_helpers.php  # FEFO allocation, interaction checks, loyalty tiers, Rx uploads
│   └── footer.php            # Shared footer, delete modal & barcode scanner <dialog>
├── uploads/prescriptions/    # Uploaded digital prescriptions (gitignored except .gitkeep)
├── config.php                # MySQL connection (supports env vars or XAMPP defaults)
├── index.php                 # Entry redirect to login/dashboard
├── mainpage.php              # Admin login portal
├── mainpage1.php             # Pharmacist login portal
├── adminmainpage.php         # Admin dashboard
├── pharmmainpage.php         # Pharmacist dashboard
├── batches.php               # Batch-wise inventory & FEFO dispensing queue
├── reorder-suggestions.php   # Minimum stock alerts & 1-click PO generation
├── purchase-orders.php       # Supplier Purchase Order management
├── po-view.php               # Purchase Order line items & stock receiving
├── prescriptions.php         # Digital prescription upload, verification & POS linking
├── drug-interactions.php     # Drug composition, contraindications & interaction checker
├── returns.php               # Customer & supplier returns and refund tracking
├── loyalty.php               # Customer loyalty points, tiers & ledger
├── inventory-*.php           # Medicine inventory CRUD
├── supplier-*.php            # Supplier CRUD
├── purchase-*.php            # Stock purchase batch CRUD
├── employee-*.php            # Employee CRUD
├── customer-*.php            # Customer CRUD
├── pos1.php / pos2.php       # Admin POS & printable invoice
├── pharm-sales.php           # Pharmacist personal sales & receipt history
├── pharm-*.php               # Pharmacist inventory, customer & POS pages
├── sales-view.php            # Sales invoice history
├── salesitems-view.php       # Dispensed line items history
├── stockreport.php           # Low-stock alert report
├── expiryreport.php          # Expiring-soon batch report
└── salesreport.php           # Date-range purchase, sales & profit report
```

---

## Database Objects (`database/pharmacy.sql`)

- **Tables**: `employee`, `admin`, `emplogin`, `meds`, `med_batches`, `suppliers`, `purchase`, `purchase_orders`, `purchase_order_items`, `customer`, `prescriptions`, `sales`, `sales_items`, `drug_interactions`, `returns`, `loyalty_transactions`
- **Triggers**:
  - `trg_sales_before_insert`: Auto-populates `s_date`, `s_time`, and default `total_amt`
  - `trg_purchase_after_insert` / `update` / `delete`: Keeps `meds.med_qty` synchronized with incoming stock batches
  - `trg_sales_items_after_insert` / `update` / `delete`: Deducts/restores `meds.med_qty` and recalculates `sales.total_amt`
- **Stored Procedures & Functions**:
  - `TOTAL_AMT(sid, OUT total)` — Computes and saves an invoice total (with loyalty discount)
  - `STOCK()` — Lists medicines with `med_qty < min_stock`
  - `EXPIRY()` — Lists purchase batches expiring within 6 months
  - `SEARCH_INVENTORY(query_str)` — Searches medicines by ID, name, category, rack, barcode, or composition
  - `P_AMT(start_date, end_date)` & `S_AMT(start_date, end_date)` — Computes total purchase cost and sales revenue in a date range

---

## Local Setup (XAMPP / WAMP / Laragon)

1. **Clone or copy** this repository into your web server root (for example `C:\xampp\htdocs\PHARMACY`).
2. **Start Apache and MySQL** from the XAMPP/WAMP/Laragon control panel.
3. **Import the database**:
   - Open **phpMyAdmin** (`http://localhost/phpmyadmin`).
   - Click **Import**, select `database/pharmacy.sql`, and run it (it creates the `pharmacy` database, tables, triggers, routines, and sample seed data).
4. **Configure connection (optional)**:
   - Default `config.php` connects to `localhost`, user `root`, empty password `""`, database `pharmacy`.
   - Override via environment variables (`DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`, `DB_PORT`) or edit `config.php`.
5. **Open in browser**:
   - Navigate to `http://localhost/PHARMACY/` (or `http://localhost/PHARMACY/mainpage.php`).

---

## Default Demo Accounts

| Role | Portal | Username | Password |
| :--- | :--- | :--- | :--- |
| Administrator | `mainpage.php` | `admin` | `admin123` |
| Pharmacist | `mainpage1.php` | `pharmacist` | `pharma123` |
| Pharmacist | `mainpage1.php` | `rohan` | `rohan123` |

---

## Repository Branches & Tags

- **Branches**: `main` (production releases), `develop` (integration), `staging` (pre-release verification), `release/v1.1.0`, `release/v2.0.0`
- **Tags**: `v0.1.0` (initial repo), `v1.0.0` (modernized baseline), `v1.1.0` (simplified navigation, POS/dashboard upgrades, pharmacist sales history & CSV export), `v2.0.0` (batch/FEFO inventory, barcode scanning, auto reorder & POs, digital Rx, returns/refunds, drug interaction checker, and customer loyalty system)

---

## Authors

- **Adarsha A P**
- **Adithya M**  
VCET, CSE
