# Pharmacia — Pharmacy Management System (PHP & MySQL)

A modern, responsive **Pharmacy & Drug Database Management System (DBMS)** built with **PHP**, **MySQL**, **HTML5**, **CSS3**, and **Vanilla JavaScript**. It provides separate portals for **Administrators** and **Pharmacists** to manage medicine inventory, suppliers, stock purchases, employees, customers, point-of-sale (POS) billing, and financial/expiry analytics.

---

## Key Features

### Role-Based Portals
- **Administrator Portal (`mainpage.php` -> `adminmainpage.php`)**
  - Live KPI dashboard: total medicines, stock units, total sales revenue, low-stock count (`< 50` units), and expiring batches (`<= 6 months`).
  - Full CRUD for **Medicines**, **Suppliers**, **Stock Purchases**, **Employees** (with optional Pharmacist portal login creation), and **Customers**.
  - **Point of Sale (POS)** billing with real-time stock checks, printable invoices, and order finalization.
  - **Analytics & Reports**: Low-stock report (`CALL STOCK()`), 6-month expiry report (`CALL EXPIRY()`), and date-range Transaction & Profit report (`P_AMT`, `S_AMT`).
- **Pharmacist Portal (`mainpage1.php` -> `pharmmainpage.php`)**
  - Counter dashboard with stock snapshot and personal sales totals.
  - Fast **Inventory Lookup** (`CALL SEARCH_INVENTORY()`) by medicine name, ID, category, or rack location.
  - Customer onboarding & lookup (`pharm-customer.php`, `pharm-customer-view.php`).
  - Streamlined **POS Counter** (`pharm-pos1.php`, `pharm-pos2.php`) with print-ready receipts.

### UI, UX & Security Enhancements
- **Responsive Design & Dark Mode**: Persistent sidebar on desktop, slide-over drawer on mobile/tablet, and light/dark theme toggle persisted in `localStorage`.
- **Interactive Data Tables**: Instant client-side search filtering and sortable columns (`Intl.Collator` + numeric sorting).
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
│   └── footer.php            # Shared footer & accessible delete confirmation <dialog>
├── config.php                # MySQL connection (supports env vars or XAMPP defaults)
├── index.php                 # Entry redirect to login/dashboard
├── mainpage.php              # Admin login portal
├── mainpage1.php             # Pharmacist login portal
├── adminmainpage.php         # Admin dashboard
├── pharmmainpage.php         # Pharmacist dashboard
├── inventory-*.php           # Medicine inventory CRUD
├── supplier-*.php            # Supplier CRUD
├── purchase-*.php            # Stock purchase batch CRUD
├── employee-*.php            # Employee CRUD
├── customer-*.php            # Customer CRUD
├── pos1.php / pos2.php       # Admin POS & printable invoice
├── pharm-*.php               # Pharmacist inventory, customer & POS pages
├── sales-view.php            # Sales invoice history
├── salesitems-view.php       # Dispensed line items history
├── stockreport.php           # Low-stock alert report
├── expiryreport.php          # Expiring-soon batch report
└── salesreport.php           # Date-range purchase, sales & profit report
```

---

## Database Objects (`database/pharmacy.sql`)

- **Tables**: `employee`, `admin`, `emplogin`, `meds`, `suppliers`, `purchase`, `customer`, `sales`, `sales_items`
- **Triggers**:
  - `trg_sales_before_insert`: Auto-populates `s_date`, `s_time`, and default `total_amt`
  - `trg_purchase_after_insert` / `update` / `delete`: Keeps `meds.med_qty` synchronized with incoming stock batches
  - `trg_sales_items_after_insert` / `delete`: Deducts/restores `meds.med_qty` and recalculates `sales.total_amt`
- **Stored Procedures & Functions**:
  - `TOTAL_AMT(sid, OUT total)` — Computes and saves an invoice total
  - `STOCK()` — Lists medicines with `med_qty < 50`
  - `EXPIRY()` — Lists purchase batches expiring within 6 months
  - `SEARCH_INVENTORY(query_str)` — Searches medicines by ID, name, category, or rack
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

## Authors

- **Adarsha A P**
- **Adithya M**  
VCET, CSE
