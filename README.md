# Pharmacia — Pharmacy Management System (PHP & MySQL)

A modern, responsive **Pharmacy & Drug Database Management System (DBMS)** built with **PHP**, **MySQL**, **HTML5**, **CSS3**, and **Vanilla JavaScript**. It provides role-based portals for **Administrators** and **Pharmacists** covering batch-wise FEFO inventory, barcode scanning, automatic reorder suggestions, supplier purchase orders, digital prescriptions, drug interaction checks, returns/refunds, customer loyalty rewards, and financial/expiry analytics.

---

## Key Features

### Clinical, Supply & POS Capabilities
| Module | Pages | Functionality |
| :--- | :--- | :--- |
| **Batch-wise Inventory & FEFO** | `batches.php`, `purchase-add.php` | Track batch numbers, manufacturing/expiry dates, batch quantities, and dispense automatically by **First Expiry, First Out (FEFO)** (`exp_date > CURDATE()`). |
| **Barcode Scanning** | `pos1.php`, `pharm-pos1.php`, `inventory-*.php` | Supports USB keyboard-wedge scanners, live camera scanning via `BarcodeDetector` (`getUserMedia`), and 1-click EAN-13 barcode generation. |
| **Automatic Reorder Suggestions** | `reorder-suggestions.php` | Flags medicines at or below `min_stock`, calculates suggested order quantities from `reorder_qty` & latest supplier cost, and generates Draft POs in one click. |
| **Purchase Order Management** | `purchase-orders.php`, `po-view.php` | Create supplier POs (`Draft` -> `Ordered` -> `Received` / `Cancelled`), print orders, and receive stock directly into `purchase` & `med_batches`. |
| **Digital Prescriptions** | `prescriptions.php` | Upload Rx scans/PDFs (`JPG`, `PNG`, `WEBP`, `PDF`), verify or reject prescriptions, link verified Rx records to POS, and mark as `Dispensed` on checkout. |
| **Drug Interaction Checker** | `drug-interactions.php`, `pos1.php`, `pharm-pos1.php` | Maintain active compositions, contraindications, and interaction pairs (`Mild` / `Moderate` / `Severe`), with automatic live warnings in POS. |
| **Medicine Returns & Refunds** | `returns.php` | Process customer returns (with optional inventory & FEFO batch restocking), supplier damaged/expired returns, and refund/credit settlement tracking. |
| **Customer Loyalty System** | `loyalty.php`, `pos2.php`, `pharm-pos2.php` | Earn **1 point per ₹10** spent on finalized invoices, redeem **1 point = ₹1.00** discount at checkout, and view `Gold` / `Silver` / `Bronze` tiers & ledger. |

### Role-Based Portals
- **Administrator Portal (`mainpage.php` -> `adminmainpage.php`)**
  - Live KPI dashboard: total medicines, stock units, total sales revenue, low-stock count (`< min_stock`), expiring batches (`<= 6 months`), 7-day sales revenue chart, and stock-by-category breakdown.
  - Full CRUD for **Medicines**, **Suppliers**, **Stock Purchases**, **Employees** (with optional Pharmacist portal login creation), and **Customers** (with loyalty tier badges).
  - **Analytics & Reports**: Low-stock report (`CALL STOCK()`), 6-month expiry report (`CALL EXPIRY()`), date-range Transaction & Profit report (`P_AMT`, `S_AMT`), and 1-click **CSV Export**.
- **Pharmacist Portal (`mainpage1.php` -> `pharmmainpage.php`)**
  - Counter dashboard with stock snapshot, recent invoices, and personal sales totals.
  - Fast **Inventory Lookup** (`CALL SEARCH_INVENTORY()`) and **Batches & FEFO** lookup with barcode scanning and status filter chips.
  - Access to **Digital Prescriptions**, **Drug Interaction Checker**, **Customer Returns**, **Customer Loyalty**, **Customers**, **My Sales History** (`pharm-sales.php`), and the **POS Counter** (`pharm-pos1.php`, `pharm-pos2.php`).

### UI, UX & Security Enhancements
- **Clean Sectioned Navigation & Dark Mode**: Single-click sectioned sidebar on desktop, slide-over drawer on mobile/tablet, system-aware light/dark theme (`color-scheme` + `localStorage` persistence) across both portals and login screens, plus 1-click demo credential fill.
- **Interactive Data Tables**: Instant client-side search filtering (`/` keyboard shortcut), status filter chips, sortable columns (`Intl.Collator` + numeric sorting), and CSV export of visible rows.
- **Accessible Native Modals & Print Receipts**: `<dialog>` modals for destructive confirmations and camera barcode scanning, plus clean `@media print` receipts and PO layouts.
- **Database Integrity & Security**: Prepared statements (`mysqli`), CSRF protection across mutations, HTML output escaping, transactional stock/batch updates, role-guarded sessions, and MySQL triggers/stored routines.

---

## Tech Stack

| Layer | Technology |
| :--- | :--- |
| Backend | PHP 8.x (MySQLi) |
| Database | MySQL 5.7+ / 8.0+ or MariaDB 10.3+ |
| Frontend | Semantic HTML5, Modern CSS3 (Grid, Flexbox, CSS Variables, `color-scheme`, `@media print`), Vanilla JS |

---

## Project Structure

```text
PHARMACY/
├── assets/
│   ├── css/app.css           # Unified responsive design system, dark mode & print styles
│   └── js/app.js             # Drawer, table sort/filter, CSV export, theme toggle, modals & barcode scanner
├── database/
│   └── pharmacy.sql          # Full MySQL schema, triggers, stored procedures, functions & seed data
├── includes/
│   ├── auth.php              # Session guards, CSRF tokens, flash messages, formatting helpers
│   ├── icons.php             # Inline SVG icon helper
│   ├── layout.php            # Shared page shell, sectioned sidebar navigation, topbar
│   ├── pharmacy_helpers.php  # FEFO allocation/restoration, interaction checks, loyalty tiers, Rx uploads
│   └── footer.php            # Shared footer, delete confirmation & camera barcode scanner <dialog>s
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
├── inventory-*.php           # Medicine inventory CRUD (with barcode & clinical fields)
├── supplier-*.php            # Supplier CRUD
├── purchase-*.php            # Stock purchase batch CRUD
├── employee-*.php            # Employee CRUD
├── customer-*.php            # Customer CRUD
├── pos1.php / pos2.php       # Admin POS, FEFO allocation, loyalty checkout & printable invoice
├── pos-delete.php            # Admin POS item removal (restores stock & FEFO batches)
├── pharm-sales.php           # Pharmacist personal sales & receipt history
├── pharm-*.php               # Pharmacist inventory, customer & POS pages
├── sales-view.php            # Sales invoice history
├── salesitems-view.php       # Dispensed line items history
├── stockreport.php           # Low-stock alert report (links to purchase-add.php)
├── expiryreport.php          # Expiring-soon batch report
├── salesreport.php           # Date-range purchase, sales & profit report
└── LICENSE                   # MIT License
```

---

## Database Objects (`database/pharmacy.sql`)

- **Tables**: `employee`, `admin`, `emplogin`, `meds`, `med_batches`, `suppliers`, `purchase`, `purchase_orders`, `purchase_order_items`, `customer`, `prescriptions`, `sales`, `sales_items`, `drug_interactions`, `returns`, `loyalty_transactions`
- **Triggers**:
  - `trg_sales_before_insert`: Auto-populates `s_date`, `s_time`, and default `total_amt`
  - `trg_purchase_after_insert` / `update` / `delete`: Keeps `meds.med_qty` synchronized with incoming stock batches
  - `trg_sales_items_after_insert` / `update` / `delete`: Deducts/restores `meds.med_qty` and recalculates `sales.total_amt`
- **Stored Procedures & Functions**:
  - `TOTAL_AMT(sid, OUT total)` — Computes and saves an invoice total (accounting for loyalty discounts)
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
   - Click **Import**, select `database/pharmacy.sql`, and run it (creates the `pharmacy` database, tables, triggers, routines, and sample seed data).
   - *Note*: If upgrading from an older version, re-import `database/pharmacy.sql` so all new tables (`med_batches`, `purchase_orders`, `prescriptions`, `drug_interactions`, `returns`, `loyalty_transactions`) and columns are created.
4. **Configure connection (optional)**:
   - Default `config.php` connects to `localhost`, user `root`, empty password `""`, database `pharmacy`.
   - Override via environment variables (`DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`, `DB_PORT`) or edit `config.php`.
5. **Open in browser**:
   - Navigate to `http://localhost/PHARMACY/` (or `http://localhost/PHARMACY/mainpage.php`).

---

## Default Demo Accounts & Seed Barcodes

| Role | Portal | Username | Password |
| :--- | :--- | :--- | :--- |
| Administrator | `mainpage.php` | `admin` | `admin123` |
| Pharmacist | `mainpage1.php` | `pharmacist` | `pharma123` |
| Pharmacist | `mainpage1.php` | `rohan` | `rohan123` |

Sample seeded barcodes for testing POS / Inventory scanning: `8901010001015` (Paracetamol 500mg), `8901010001022` (Amoxicillin 250mg), `8901010001039` (Cough Relief Syrup), `8901010001053` (Azithromycin 500mg), `8901010001084` (Ibuprofen 400mg).

---

## Repository Branches & Tags

| Type | Name | Purpose |
| :--- | :--- | :--- |
| Branch | `main` | Production-ready releases |
| Branch | `develop` | Active development & feature integration |
| Branch | `staging` | Pre-release verification |
| Branch | `release/v1.1.0` | v1.1.0 release preparation branch |
| Branch | `release/v2.0.0` | v2.0.0 release preparation branch |
| Tag | `v0.1.0` | Initial repository setup (`LICENSE`) |
| Tag | `v1.0.0` | Modernized UI, security, SQL schema & baseline |
| Tag | `v1.1.0` | Simplified navigation, POS/dashboard upgrades, pharmacist sales history & CSV export |
| Tag | `v2.0.0` | Batch/FEFO inventory, barcode scanning, auto reorder & POs, digital Rx, returns/refunds, drug interactions & loyalty system |

---

## Authors & License

- **Adarsha A P**
- **Adithya M**  
VCET, CSE — Licensed under the [MIT License](LICENSE).
