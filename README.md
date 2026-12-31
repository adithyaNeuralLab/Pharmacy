# Pharmacia — Pharmacy Management System (PHP & MySQL)

**Current Version:** `v2.10.0`

A modern, responsive **Pharmacy & Drug Database Management System (DBMS)** built with **PHP**, **MySQL**, **HTML5**, **CSS3**, and **Vanilla JavaScript**. It provides role-based portals for **Administrators** and **Pharmacists** covering advanced customer retention & CRM (customer credit "Khata" sales with per-customer limits, FIFO dues ledger, overdue tracking & audited Admin limit overrides; chronic refill reminders with "repeat every N days" POS scheduling & one-click `wa.me`/`sms:` deep links; coupons & promotions supporting percent/flat/BOGO/free-item, min cart, scope & per-customer limits; auto-generated one-time Birthday & Anniversary offers on both dashboards; shared Family/Household loyalty pools; tier-based earn multipliers Bronze `1x` / Silver `1.25x` / Gold `1.5x` with 12-month points expiry & "Points Expiring Soon" reminders; and expiring 32-char tokenised public receipt links for WhatsApp sharing), supplier financial management (Goods Received Notes with accepted/rejected/free scheme quantities & live margin preview, supplier purchase invoices, multi-invoice/partial/advance supplier payments, debit/credit supplier ledger with overdue ageing buckets `0–30`/`31–60`/`61–90`/`90+` & printable statements, purchase price history with best-supplier comparison & `> X%` price-increase alerts, data-driven 5-star supplier ratings, and partial PO receiving with auto-close & email-to-supplier), a full stock control suite (stock adjustments with Pharmacist-request/Admin-approval workflow, rack-grouped physical stocktake with barcode counting & 1-click variance posting, chronological stock ledger, multi-location stock & transfers, pure-SVG EAN-13 printable barcode/shelf-label sheets, and 1-click expiry Return-to-Supplier suggestions), normalized salt compositions & generic substitute suggestions (cheapest-first with savings/margin and auto-suggest on out-of-stock/expired items), a `Ctrl+K` global command palette (`LIKE` + `FULLTEXT`), clinical medicine detail pages (`med-view.php`) with Cold Chain / Room Temp storage badges, pure-SVG business insights & P&L analytics (sales trends, ABC analysis, dead stock, stock turnover, 30/60/90-day demand forecasting with weekly seasonality, and a Pharmacist "My Performance" view), an in-app notification center with scheduled CLI alerts & pure-PHP SMTP/mail daily digests, doctor & patient clinical profiles (prescriber directory, structured drug allergies, blocking POS allergy override modals with audit logging, patient medication history + 1-click repeat purchase, and doctor-wise referral sales reports), controlled-drug compliance (Schedule H/H1/X/NDPS Rx blocking, statutory H1 register & daily stock reconciliation), complete audit trail logging with JSON diffs, RFC 6238 TOTP 2FA, session inactivity timeout & single-session controls, password policies & admin temporary resets, pharmacy settings & branding, Indian GST tax-inclusive billing (HSN, CGST/SGST split, bill discounts, round-off), split multi-mode payments, GSTR-1 reporting, batch-wise FEFO inventory, barcode scanning, automatic reorder suggestions, supplier purchase orders, digital prescriptions, drug interaction checks, returns/refunds, customer loyalty rewards, and financial/expiry analytics.

---

## Key Features

### Clinical, Supply & POS Capabilities
| Module | Pages | Functionality |
| :--- | :--- | :--- |
| **Customer Credit ("Khata")** | `customer-khata.php`, `includes/customer_helpers.php`, `includes/pos_invoice.php` | Per-customer credit limits & due days, POS `Credit` payment mode linked to dues ledger, FIFO receive-payment screen (`Cash`/`UPI`/`Card`/`Bank`/`Cheque`), overdue accounts list with WhatsApp/SMS reminders, and automatic POS credit-limit blocking (with audit-logged Admin-only override). |
| **Chronic Refill Reminders** | `refills.php`, `includes/pos_invoice.php` | Tick **"Repeat every N days"** during POS checkout to store recurring schedules in `chronic_refills`, and work from the daily **"Refills due this week"** queue featuring one-click WhatsApp (`https://wa.me/...`) and SMS (`sms:...`) prefilled deep links. |
| **Coupons, Promotions & Celebration Offers** | `promotions.php`, `coupon-validate-api.php`, `adminmainpage.php`, `pharmmainpage.php` | Manage `percent`, `flat`, `bogo`, and `free_item` coupons with min cart value, `all`/`category`/`medicine` scope, validity dates, global & per-customer limits; validate live in POS, print applied offers on invoices, and auto-generate one-time personal **Birthday & Anniversary** coupons shown on both dashboards. |
| **Family Accounts, Multipliers & Points Expiry** | `loyalty.php`, `includes/customer_helpers.php` | Link customers into shared `family_groups` households pooling loyalty points & tier status; earn tier-multiplied points (**Bronze 1x**, **Silver 1.25x**, **Gold 1.5x**); automatically expire 12-month-old lots FIFO and surface a **"Points Expiring Soon"** reminder table. |
| **Shareable Public Receipt Links** | `receipt-public.php`, `pos2.php`, `pharm-pos2.php` | Generate expiring 32-character cryptographically random tokenised read-only public receipt URLs for WhatsApp sharing (returns HTTP `404` for guessed tokens and HTTP `410` once expired). |
| **GRN & Purchase Invoices** | `grn.php`, `includes/supplier_helpers.php` | Record Goods Received Notes linked to POs or direct deliveries with per-line accepted, rejected, and free (scheme) quantities, batch/expiry, MRP, purchase rate, GST, discount, freight, due date, and live margin % preview; transactionally syncs `med_batches`, `batch_location_stock`, `purchase`, and auto-closes fully received POs. |
| **Supplier Payments** | `supplier-payments.php` | Admin-only payment vouchers (`Cash` / `Bank` / `UPI` / `Cheque` with reference no.) supporting single-bill, multi-invoice, partial, and unallocated advance payments with 1-click oldest-first auto-allocation and `FOR UPDATE` row locking. |
| **Supplier Ledger & Ageing** | `supplier-ledger.php` | Chronological Debit/Credit statement per supplier combining purchase invoices, payments, and credited returns with running balance, unallocated advance tracking, overdue ageing buckets (`0–30`, `31–60`, `61–90`, `90+` days), printable statement header, and formula-safe CSV export. |
| **Purchase Price Intelligence & Ratings** | `purchase-price-history.php`, `supplier-view.php` | Tracks chronological purchase rates & scheme-adjusted effective unit costs per medicine per supplier, compares the **Best Supplier** with savings spread, flags price-increase alerts (`> X%` configurable), and computes 5-star Supplier Ratings (on-time delivery, non-rejection quality, price competitiveness) on `supplier-view.php`. |
| **Stock Adjustments & Approval Workflow** | `stock-adjust.php`, `includes/stock_helpers.php` | Record damage, theft, expired write-offs, free samples, or found stock with batch/location tracking and Pharmacist-request -> Admin-approval workflow; every approval transactionally updates `med_batches`, `batch_location_stock`, and `meds.med_qty` with full audit logging. |
| **Physical Stocktake & Count Sheets** | `stocktake.php` | Create physical count sessions, print rack-grouped count sheets, enter counted quantities with barcode-scanner jump/increment support, inspect unit & value variance, and post all variance adjustments in one click. |
| **Chronological Stock Ledger** | `stock-ledger.php` | Displays every movement (purchases, sales, returns, approved adjustments, and location transfers) for any medicine/batch with a reconciled running balance matching `meds.med_qty` and CSV/Print export. |
| **Multi-Location Stock & Transfers** | `stock-transfers.php` | Manages `locations` (`Main Counter`, `Back Store`, `Cold Storage`, `Branch Store`, plus custom locations) and `batch_location_stock`, executing zero-drift transactional transfer documents that keep total pharmacy stock constant. |
| **Pure-SVG EAN-13 Barcode & Shelf Labels** | `barcode-labels.php` | Generates printable label sheets (`38×25mm`, `50×25mm`, `A4 3×8`) featuring medicine name, MRP, batch, expiry, Cold Chain marker, and ISO/IEC 15420 EAN-13 barcodes drawn in pure SVG. |
| **Expiry Return-to-Supplier Suggestions** | `expiryreport.php`, `returns.php` | Lists live shelf batches expiring within a configurable `N`-day window (`30d`/`60d`/`90d`/`180d`) with estimated credit value and 1-click **Return to Supplier** posting straight into `returns.php`. |
| **Generic Substitutes & Salt Normalization** | `substitutes-api.php`, `pos1.php`, `pharm-pos1.php`, `inventory-view.php`, `pharm-inventory.php` | Normalizes active ingredients into `salts` and `med_salts` (many-to-many with strength) so medicines with identical salt + strength are recognized as substitutes. Displays in-stock, non-expired alternatives sorted cheapest first with customer savings, pharmacy margin (Admin), and 1-click Add to Cart, and auto-suggests substitutes whenever a selected POS item is out of stock or expired. |
| **Global Quick-Search (`Ctrl+K`)** | `search-api.php`, `includes/layout.php`, `includes/footer.php`, `assets/js/app.js` | Vanilla-JS `Ctrl+K` / `Cmd+K` command palette with full keyboard navigation (`↑`/`↓`/`Enter`/`Esc`) backed by a fast authenticated `LIKE` + `FULLTEXT` JSON endpoint searching medicines, customers, invoices (role/owner scoped), and suppliers (Admin only). |
| **Clinical Medicine Monograph & Storage Badges** | `med-view.php`, `inventory-add.php`, `inventory-update.php` | Dedicated clinical detail page displaying normalized salts, dosage form, pack size, manufacturer, therapeutic uses, side effects, storage conditions, **Cold Chain** / **Room Temp** storage badges, pregnancy/lactation notes, batches, 30-day SVG sales trend, drug interactions, and in-stock substitutes. |
| **Insights, P&L & Demand Forecasting** | `insights.php`, `pharm-performance.php`, `reorder-suggestions.php`, `assets/js/charts.js`, `includes/analytics_helpers.php` | Pure-SVG reusable chart engine (line, bar, donut, hour-of-day heatmap — dark-mode aware, responsive, interactive tooltips, zero external libraries/CDN). Admin `insights.php` provides daily/weekly/monthly sales trend, top 10 selling & top 10 profit medicines, category & payment-mode donuts, new vs returning customers, ABC analysis (`80/15/5`), dead/slow-moving stock with value locked, stock turnover ratio, days-of-stock remaining, 30/60/90-day moving average + weekly seasonality demand forecast (integrated as **"Forecast need for next 14 days"** in `reorder-suggestions.php`), monthly P&L (revenue, batch COGS, GST, gross profit, margin %) with CSV export, and standardized date presets (`Today`, `7d`, `30d`, `This FY Apr–Mar`) across all reports. Pharmacists receive a dedicated, scoped **My Performance** view (`pharm-performance.php`). |
| **In-App Notification Center & Preferences** | `notifications-api.php`, `notification-preferences.php`, `adminmainpage.php`, `pharmmainpage.php` | Topbar bell icon with live unread badge and dropdown (Vanilla JS polls `notifications-api.php` every 60s and pauses when the tab is hidden), per-item Mark Read & Mark All Read (CSRF & RBAC/IDOR-protected), Dashboard **Alerts** widget for both roles, and per-user In-App vs Email Digest preference matrix. |
| **Scheduled Daily Alerts & Email Digest** | `cron/daily_alerts.php`, `includes/mailer.php`, `settings.php` | CLI-only scheduled job (web access blocked via `PHP_SAPI`, `router.php`, and `cron/.htaccess`) generating deduplicated daily alerts for low stock, near expiry (30/60/90d), expired stock still on shelf, overdue POs, prescriptions pending > 24h, and customer refills due — plus pure-PHP `mail()` / direct SMTP socket (`STARTTLS`/`SSL`/`AUTH LOGIN`) daily admin digest and a **Send Test Email** button in Pharmacy Settings. |
| **Doctors Directory & Referral Report** | `doctor-view.php`, `doctor-add.php`, `doctor-update.php`, `doctor-delete.php`, `doctor-report.php`, `prescriptions.php` | Admin-only prescribing physicians directory (`doctors` table: specialization, unique registration no., phone, clinic, optional commission %), searchable doctor selector on digital prescriptions, and date-range Doctor-Wise Sales & Referral Commission Report with CSV export. |
| **Patient Clinical Profiles & Allergy Screening** | `customer-*.php`, `pharm-customer*.php`, `pos*.php`, `pharm-pos*.php`, `includes/pos_invoice.php` | Captures DOB, gender, blood group, chronic conditions, emergency contact, free-text known allergies, and structured `customer_allergies` (ingredient + `Mild`/`Moderate`/`Severe` severity). POS automatically triggers a blocking allergy alert modal if any cart medicine matches the patient's allergies, requiring an audited clinical override reason saved to `audit_log`. |
| **Patient Medication History & Repeat Purchase** | `patient-history.php` | Shared printable clinical profile and reverse-chronological timeline of all past invoices, prescriptions, and dispensed medicines for any patient, featuring a **Repeat Last Purchase** action that loads the previous finalized cart into a new POS draft order using live FEFO stock allocation. |
| **Controlled-Drug Compliance & Schedules** | `inventory-*.php`, `batches.php`, `pos*.php`, `pharm-pos*.php`, `includes/pos_invoice.php` | Classifies medicines into `OTC`, `G`, `H`, `H1`, `X`, and `NDPS` (auto-enabling `requires_rx` for `H`/`H1`/`X`/`NDPS`), displays color-coded `Rx`/`H`/`H1`/`X`/`NDPS` badges across inventory, batches & POS cart, blocks POS checkout unless a **Verified** prescription is linked, and enforces patient/prescriber statutory fields for `H1`/`X`/`NDPS`. |
| **Statutory Schedule H1 Register** | `h1-register.php` | Read-only printable Drugs & Cosmetics Rules Rule 65(3)(1) register (Admin + Pharmacist) auto-populated on every `H1`/`X`/`NDPS` sale (`controlled_register`), with date-range & schedule filters, print signature block, and formula-safe CSV export. |
| **Daily Controlled-Drug Reconciliation** | `controlled-reconciliation.php` | Verifies `Opening Stock + Purchases − Sales − Returns = Expected Closing` against actual system & batch stock for controlled drugs, highlighting any stock variance/mismatch in red with CSV & print export. |
| **Audit Trail & JSON Diff Viewer** | `audit-log.php`, `includes/pharmacy_helpers.php` | Admin-only paginated audit log (`audit_log` table) tracking logins/logouts, medicine CRUD, price changes, stock adjustments, POS finalization & item removals, returns, PO status transitions, employee changes, settings updates, and prescription verification/rejection — with expandable Old-vs-New JSON diffs and formula-safe CSV export. |
| **Account Security, Password Policy & Admin Reset** | `change-password.php`, `forgot-password.php`, `employee-view.php` | Self-service password change for both roles enforcing strong policy (min 8 chars, upper/lower/digit), plus Admin-issued one-time temporary passwords that force a password change on next login. |
| **Session Inactivity Timeout & Single Session** | `session-keepalive.php`, `settings.php`, `includes/auth.php`, `assets/js/app.js` | Configurable inactivity timeout (default 20 min) with a 1-minute live countdown JS warning dialog (`Stay Signed In` / auto-logout) and optional **Single Active Session per User** toggle. |
| **Admin TOTP 2FA (RFC 6238)** | `security-2fa.php`, `includes/totp.php`, `mainpage.php` | Pure-PHP (no Composer) optional Admin 2FA with QR-less setup (Base32 secret + `otpauth://` URI), login verification, and 8 single-use hashed backup codes. |
| **Pharmacy Settings & Branding** | `settings.php`, `logo-file.php` | Admin-only configuration for pharmacy name, address, phone, GSTIN, Drug Licence numbers (Form 20/21), currency symbol, invoice footer, low-stock & expiry-alert thresholds, and MIME/magic-byte validated logo upload. |
| **GST Tax Billing & Split Payments** | `pos1.php`, `pos2.php`, `pharm-pos1.php`, `pharm-pos2.php`, `includes/pos_invoice.php` | HSN codes, MRP & tax-inclusive GST (`0%`/`5%`/`12%`/`18%`/`28%`) with intra-state CGST + SGST split, bill-level discounts (% or flat), round-off, split payments (`Cash` / `UPI` / `Card` / `Credit` + reference no.), per-rate GST summary, and amount in words on printable tax invoices. |
| **GST Summary Report (GSTR-1)** | `gstreport.php` | Admin-only date-range GSTR-1 tax-slab summary, HSN-wise summary, payment mode collections, invoice GST register, and formula-safe CSV export. |
| **Batch-wise Inventory & FEFO** | `batches.php`, `purchase-add.php` | Track batch numbers, manufacturing/expiry dates, batch quantities, and dispense automatically by **First Expiry, First Out (FEFO)** (`exp_date > CURDATE()`). |
| **Barcode Scanning** | `pos1.php`, `pharm-pos1.php`, `inventory-*.php` | Supports USB keyboard-wedge scanners, live camera scanning via `BarcodeDetector` (`getUserMedia`), and 1-click EAN-13 barcode generation. |
| **Automatic Reorder Suggestions** | `reorder-suggestions.php` | Flags medicines at or below `min_stock`, calculates suggested order quantities from `reorder_qty` & latest supplier cost, and generates Draft POs in one click. |
| **Purchase Order Management** | `purchase-orders.php`, `po-view.php` | Create supplier POs (`Draft` -> `Ordered` -> `Partially Received` -> `Received` / `Cancelled`), print PDF-like POs with pharmacy GSTIN/DL header, email POs directly to suppliers via pure-PHP mailer, receive partial quantities (or full GRN + Bill), and auto-close POs once fully received. |
| **Digital Prescriptions** | `prescriptions.php` | Upload Rx scans/PDFs (`JPG`, `PNG`, `WEBP`, `PDF`), verify or reject prescriptions, link verified Rx records to POS, and mark as `Dispensed` on checkout. |
| **Drug Interaction Checker** | `drug-interactions.php`, `pos1.php`, `pharm-pos1.php` | Maintain active compositions, contraindications, and interaction pairs (`Mild` / `Moderate` / `Severe`), with automatic live warnings in POS. |
| **Medicine Returns & Refunds** | `returns.php` | Process customer returns (with optional inventory & FEFO batch restocking), supplier damaged/expired returns, and refund/credit settlement tracking. |
| **Customer Loyalty System** | `loyalty.php`, `pos2.php`, `pharm-pos2.php` | Earn **1 point per ₹10** spent on finalized invoices, redeem **1 point = ₹1.00** discount at checkout, and view `Gold` / `Silver` / `Bronze` tiers & ledger. |

### Role-Based Portals
- **Administrator Portal (`mainpage.php` -> `adminmainpage.php`)**
  - Live KPI dashboard: total medicines, stock units, total sales revenue, low-stock count (`< min_stock`), expiring batches (`<= 6 months`), 7-day sales revenue chart, and stock-by-category breakdown.
  - Full CRUD for **Medicines**, **Suppliers**, **Stock Purchases**, **Employees** (with optional Pharmacist portal login creation), and **Customers** (with loyalty tier badges).
  - **Analytics & Reports**: Low-stock report (`CALL STOCK()`), configurable expiry report (`expiry_alert_days` / `CALL EXPIRY()`), date-range Transaction & Profit report (`P_AMT`, `S_AMT`), **GST Summary Report** (`gstreport.php`, GSTR-1 style by tax rate & HSN), and 1-click formula-safe **CSV Export**.
  - **System Configuration & Security**: Admin-only **Pharmacy Settings** (`settings.php`), **Audit Trail** (`audit-log.php`), **Account Security** (`change-password.php`), **TOTP 2FA** (`security-2fa.php`), and one-time employee password resets (`employee-view.php`).
- **Pharmacist Portal (`mainpage1.php` -> `pharmmainpage.php`)**
  - Counter dashboard with stock snapshot, recent invoices, and personal sales totals.
  - Fast **Inventory Lookup** (`CALL SEARCH_INVENTORY()`) and **Batches & FEFO** lookup with barcode scanning and status filter chips.
  - Access to **Digital Prescriptions**, **Drug Interaction Checker**, **Customer Returns**, **Customer Loyalty**, **Customers**, **My Sales History** (`pharm-sales.php`), and the **POS Counter** (`pharm-pos1.php`, `pharm-pos2.php`).

### UI, UX & Security Enhancements
- **Clean Sectioned Navigation & Dark Mode**: Single-click sectioned sidebar on desktop, slide-over drawer on mobile/tablet, system-aware light/dark theme (`color-scheme` + `localStorage` persistence) across both portals and login screens, plus 1-click demo credential fill.
- **Interactive Data Tables**: Instant client-side search filtering (`/` keyboard shortcut), status filter chips, sortable columns (`Intl.Collator` + numeric sorting), and CSV export of visible rows.
- **Accessible Native Modals & Print Receipts**: `<dialog>` modals for destructive confirmations and camera barcode scanning, plus clean `@media print` receipts and PO layouts.
- **Database Integrity & Security**: Bcrypt password hashing (`password_hash`/`password_verify` with transparent legacy migration), prepared statements (`mysqli`), CSRF protection across login/logout/mutations, login brute-force rate limiting, strict MIME + magic-byte upload validation with authenticated prescription streaming (`prescription-file.php`), `HttpOnly` + `SameSite=Lax` cookies, HTTP security headers (`CSP`, `X-Frame-Options`, `X-Content-Type-Options`), transactional `FOR UPDATE` stock/FEFO locking, finalized-invoice immutability & RBAC/IDOR isolation, and CSV formula injection sanitization.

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
│   ├── js/app.js             # Drawer, table sort/filter, CSV export, theme toggle, modals, barcode scanner & notification polling
│   └── js/charts.js          # Zero-dependency pure-SVG chart helper (line, bar, donut, heatmap, dark-mode & tooltips)
├── cron/
│   ├── .htaccess             # Denies direct web access to scheduled CLI scripts
│   └── daily_alerts.php      # CLI-only daily alerts generator (deduplicated) & Admin digest mailer
├── database/
│   └── pharmacy.sql          # Full MySQL schema, triggers, stored procedures, functions & seed data
├── includes/
│   ├── analytics_helpers.php # Shared ABC, dead-stock, batch COGS/P&L, 30/60/90d demand forecasting & date-range presets
│   ├── auth.php              # Session/cookie security, inactivity timeout, single-session checks, password policy, CSRF, currency & CSV helpers
│   ├── customer_helpers.php  # Customer Khata credit ledger, chronic refills, WhatsApp/SMS links, coupons engine, celebration offers, family loyalty, expiry & receipt tokens
│   ├── icons.php             # Inline SVG icon helper
│   ├── layout.php            # Shared page shell, sectioned sidebar navigation, topbar + notification bell
│   ├── mailer.php            # Pure-PHP mail() & direct SMTP socket (STARTTLS/SSL/AUTH LOGIN) helper
│   ├── pharmacy_helpers.php  # Audit log helper, settings, notifications, idempotent schema migrations, GST math, split payments, FEFO, interactions, loyalty, uploads
│   ├── pos_invoice.php       # Shared transactional POS checkout processor & printable GST tax invoice renderer
│   ├── stock_helpers.php     # Stock adjustments/approval tx, location transfers, stock ledger builder & pure-SVG EAN-13 encoder
│   ├── supplier_helpers.php  # GRN line metrics, transactional supplier payments, ledger/ageing, price intelligence & supplier ratings
│   ├── totp.php              # Pure-PHP RFC 6238 TOTP & single-use backup code helpers (no Composer)
│   └── footer.php            # Shared footer, delete confirmation, camera scanner & session-timeout warning <dialog>s
├── installer/
│   ├── Pharmacia-Setup.exe   # Standalone Windows GUI/CLI installer (embeds app + launcher)
│   ├── PharmaciaSetup.cs     # C# source for standalone installer & uninstaller
│   ├── PharmaciaLauncher.cs  # C# source for desktop runtime launcher (MariaDB + PHP)
│   ├── build-installer.ps1   # Reproducible build script for Pharmacia-Setup.exe
│   └── README.md             # Installer usage, silent CLI flags & offline cache guide
├── tests/
│   └── run_tests.py          # Automated PHP lint, security & end-to-end integration test suite
├── uploads/
│   ├── .htaccess             # Blocks direct web access & script execution
│   ├── logos/                # Uploaded pharmacy logos (protected by .htaccess, served via logo-file.php)
│   └── prescriptions/        # Uploaded digital prescriptions (protected by .htaccess, served via prescription-file.php)
├── config.php                # MySQL connection (supports .env, env vars, or XAMPP defaults)
├── router.php                # Security router for standalone PHP built-in server
├── settings.php              # Admin-only Pharmacy Settings, session timeout & logo upload page
├── audit-log.php             # Admin-only paginated Audit Trail with JSON diff viewer & CSV export
├── change-password.php       # Password change page for both roles (enforces strong password policy)
├── security-2fa.php          # Admin-only QR-less TOTP 2FA setup & 8 backup codes manager
├── forgot-password.php       # Offline admin-assisted password reset request helper
├── session-keepalive.php     # Authenticated JSON keepalive endpoint for inactivity warning dialog
├── logo-file.php             # Authenticated, path-traversal-safe pharmacy logo streamer
├── gstreport.php             # Admin-only GSTR-1 GST Summary Report & CSV export
├── h1-register.php           # Statutory read-only Schedule H1 / X / NDPS Register (Admin & Pharmacist)
├── controlled-reconciliation.php # Daily Opening + Purchases - Sales - Returns = Closing reconciliation sheet
├── doctor-*.php              # Admin-only Prescribing Doctors directory CRUD
├── doctor-report.php         # Admin-only Doctor-Wise Sales & Referral Commission Report (CSV/Print)
├── patient-history.php       # Printable Patient Medication History timeline & Repeat Last Purchase into POS
├── notifications-api.php     # Authenticated JSON endpoint for topbar notification polling & mark-read
├── notification-preferences.php # Per-user In-App vs Email alert preferences & full notification inbox
├── insights.php              # Admin-only Insights & Analytics dashboard (pure-SVG charts, ABC, dead stock, forecast & monthly P&L)
├── pharm-performance.php     # Pharmacist-only personal performance metrics & pure-SVG charts
├── med-view.php              # Clinical medicine monograph, Cold Chain badge, batches, 30d sales trend, interactions & substitutes
├── substitutes-api.php       # Authenticated JSON endpoint for normalized salt+strength substitutes (cheapest first, savings & margin)
├── search-api.php            # Authenticated LIKE + FULLTEXT global quick-search endpoint powering Ctrl+K command palette
├── stock-adjust.php          # Stock adjustments (damage/theft/expired/sample/found) with Pharmacist -> Admin approval workflow
├── stocktake.php             # Admin physical stocktake sessions, rack-grouped printable sheets, variance & 1-click posting
├── stock-ledger.php          # Chronological stock movement ledger with running balance & CSV export
├── stock-transfers.php       # Multi-location inventory & transactional stock transfer documents
├── barcode-labels.php        # Printable pure-SVG EAN-13 barcode & shelf-label sheets (38x25mm, 50x25mm, A4 3x8)
├── grn.php                   # Admin-only Goods Received Notes (GRN) & Purchase Invoices with free scheme qty & margin preview
├── supplier-payments.php     # Admin-only Supplier Payments (partial, multi-invoice & advance allocations)
├── supplier-ledger.php       # Admin-only Supplier Debit/Credit Ledger, overdue ageing buckets (0-30/31-60/61-90/90+) & printable statement
├── purchase-price-history.php # Admin-only Purchase Price History, Best-Supplier comparison & configurable price-increase alerts (>X%)
├── customer-khata.php        # Customer Credit ("Khata") dues ledger, FIFO payment collection, overdue list & Admin credit limits
├── refills.php               # Daily "Refills due this week" chronic refill queue with one-click WhatsApp (wa.me) & SMS deep links
├── promotions.php            # Admin-only Coupons & Promotions manager (percent/flat/BOGO/free_item) & Birthday/Anniversary personal offers
├── coupon-validate-api.php   # Authenticated JSON coupon preview & validation endpoint for POS checkout
├── receipt-public.php        # Public read-only tokenised tax receipt viewer (expiring 32-char CSPRNG token, WhatsApp shareable)
├── prescription-file.php     # Authenticated, path-traversal-safe prescription file streamer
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

- **Tables**: `settings`, `family_groups`, `customer_credit_entries`, `chronic_refills`, `promotions`, `promotion_redemptions`, `invoice_share_tokens`, `grns`, `grn_items`, `purchase_invoices`, `supplier_payments`, `supplier_payment_allocations`, `locations`, `batch_location_stock`, `stock_transfers`, `stock_transfer_items`, `stock_adjustments`, `stocktake_sessions`, `stocktake_items`, `salts` & `med_salts` (normalized salt/strength substitute graph), `notifications` (deduplicated daily & system alerts), `notification_preferences` (per-user in-app vs email toggles), `audit_log` (immutable JSON diff audit trail), `controlled_register` (statutory Schedule H1/X/NDPS dispensing ledger), `doctors` (prescribers directory with optional commission %), `customer_allergies` (structured ingredient allergies & severity), `employee`, `admin` (with `must_change_password`, `session_token`, `totp_secret`, `totp_enabled`, `totp_backup_codes`), `emplogin` (with `must_change_password`, `session_token`), `meds` (with `hsn_code`, `gst_percent`, `mrp`, `drug_schedule`, `requires_rx`, clinical monograph columns, `storage_category` & `FULLTEXT` index), `med_batches`, `suppliers` (with `FULLTEXT` index), `purchase`, `purchase_orders`, `purchase_order_items`, `customer` (with clinical profile columns & `FULLTEXT` index), `prescriptions` (with `doctor_id` FK & `doctor_reg_no`), `sales` (with GST, bill discount & round-off fields), `sales_items` (with per-line HSN, MRP, taxable, CGST & SGST), `sales_payments` (split payments), `drug_interactions`, `returns`, `loyalty_transactions`
- **Triggers**:
  - `trg_sales_before_insert`: Auto-populates `s_date`, `s_time`, and default `total_amt`
  - `trg_purchase_after_insert` / `update` / `delete`: Keeps `meds.med_qty` synchronized with incoming stock batches
  - `trg_sales_items_after_insert` / `update` / `delete`: Deducts/restores `meds.med_qty` and keeps Draft `sales` totals synchronized (preserving finalized invoice immutability)
- **Stored Procedures & Functions**:
  - `TOTAL_AMT(sid, OUT total)` — Consistently computes per-line GST (CGST + SGST), bill discount (% or flat), loyalty discount, and round-off while keeping finalized invoices immutable
  - `STOCK()` — Lists medicines with `med_qty < min_stock`
  - `EXPIRY()` — Lists purchase batches expiring within the configured `expiry_alert_days` window (default 180 days)
  - `SEARCH_INVENTORY(query_str)` — Searches medicines by ID, name, category, rack, barcode, HSN code, or composition
  - `P_AMT(start_date, end_date)` & `S_AMT(start_date, end_date)` — Computes total purchase cost and sales revenue in a date range

---

## Standalone Windows Installer (Recommended — No XAMPP Required)

A self-contained Windows installation folder is included in [`installer/`](installer/):

1. Download **`installer/Pharmacia-Setup.exe`** directly from this repository (or clone the repo and run `.\installer\Pharmacia-Setup.exe`).
2. Double-click **`Pharmacia-Setup.exe`** and choose:
   - **Standalone Portable Edition (Recommended)**: Extracts Pharmacia to `%LOCALAPPDATA%\Pharmacia`, automatically downloads and configures portable **PHP 8.x** and **MariaDB 11.4 LTS**, initializes and seeds `database/pharmacy.sql`, creates **`Pharmacia-Launcher.exe`**, Desktop & Start Menu shortcuts (**Pharmacia DBMS**), and a Windows uninstaller (`Uninstall-Pharmacia.exe`).
   - **XAMPP / Existing Web Server**: Copies the app to `C:\xampp\htdocs\PHARMACY` (or a custom webroot), imports `database/pharmacy.sql` if XAMPP MySQL is running, and creates a browser shortcut.
3. Click **Pharmacia DBMS** on your Desktop to start the local database & web server and open the portal in your browser.

Silent CLI installation & rebuild instructions are documented in [`installer/README.md`](installer/README.md).

---

## Manual Local Setup (XAMPP / WAMP / Laragon)

1. **Clone or copy** this repository into your web server root (for example `C:\xampp\htdocs\PHARMACY`).
2. **Start Apache and MySQL** from the XAMPP/WAMP/Laragon control panel.
3. **Import the database**:
   - Open **phpMyAdmin** (`http://localhost/phpmyadmin`).
   - Click **Import**, select `database/pharmacy.sql`, and run it (creates the `pharmacy` database, tables, triggers, routines, and sample seed data).
   - *Note*: If upgrading from an older version, re-import `database/pharmacy.sql` — or let Pharmacia's built-in idempotent migrations (`ensure_pharmacy_upgrade_schema()`) automatically add `settings`, `sales_payments`, `meds` HSN/GST/MRP columns, `sales`/`sales_items` GST & round-off columns, and upgrade `TOTAL_AMT` on first load (while legacy plaintext passwords auto-upgrade to bcrypt on first login).
4. **Configure connection (optional)**:
   - Default `config.php` connects to `127.0.0.1`, user `root`, empty password `""`, database `pharmacy`.
   - Override via `.env`, environment variables (`DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`, `DB_PORT`), or edit `config.php`.
5. **Open in browser**:
   - Navigate to `http://localhost/PHARMACY/` (or `http://localhost/PHARMACY/mainpage.php`).

---

## Testing & Security Verification

Run the automated PHP lint, security, and end-to-end integration test suite in [`tests/run_tests.py`](tests/run_tests.py) against a live MySQL/MariaDB + PHP 8 environment:

```powershell
python tests/run_tests.py
```

The test suite verifies PHP syntax across all PHP files, security headers & cookie flags, router blocking of sensitive files (including `/cron/daily_alerts.php` and `/cron/.htaccess`), CSRF enforcement (login, logout, and mutations), login rate limiting, bcrypt & legacy password migration, prescription & logo upload MIME/magic-byte validation & authenticated streaming, admin-only RBAC on Pharmacy Settings, GST Summary Report, Audit Trail, 2FA, Doctors CRUD & Doctor Sales Report, audit trail creation & CSV export, strong password policy & forced one-time temporary password reset, session inactivity timeout & single-active-session revocation, RFC 6238 TOTP 2FA (wrong code rejected, valid TOTP & backup codes accepted), controlled-drug schedule enforcement (blocking scheduled drugs without verified Rx, requiring H1/X/NDPS statutory fields, auto-writing `controlled_register`, verifying `h1-register.php` & daily reconciliation mismatch highlighting while keeping OTC flow unchanged), doctor & patient clinical profiles (allergy warning modal triggering in POS, blocking checkout without override reason, logging `allergy_override` in `audit_log`, patient medication history + Repeat Last Purchase draft loading, doctor-wise referral report & CSV export), in-app notification center & scheduled CLI cron alerts (`cron/daily_alerts.php` per-day deduplication across low-stock/near-expiry/expired/overdue-PO/pending-Rx alerts, HTTP 403 web block on cron, `notifications-api.php` RBAC/IDOR isolation & mark-read/mark-all-read, `notification-preferences.php` persistence, dashboard Alerts widgets & email settings validation), insights & analytics (`insights.php` pure-SVG charts & P&L CSV, analytics SQL math verification for monthly P&L/ABC/dead-stock/14-day demand forecast/FY date presets, `"Forecast need for next 14 days"` in `reorder-suggestions.php`, date presets across all reports, Admin-only RBAC on `insights.php` & scoped Pharmacist `pharm-performance.php`), generic substitutes & global search (`salts`/`med_salts` normalization, `substitutes-api.php` cheapest-first ordering/OOS & strength exclusion/margin RBAC, `med-view.php` clinical monograph & Cold Chain badge, `search-api.php` authentication/RBAC/IDOR & SQL injection resistance), stock control tools (Pharmacist adjustment request -> Admin approval workflow with RBAC block & audit trail, physical stocktake variance posting, stock ledger balance reconciled to `meds.med_qty`, multi-location transfers keeping total stock constant, pure-SVG EAN-13 barcode labels & expiry Return-to-Supplier suggestions), supplier financial management (partial PO receiving & auto-close on full GRN, GRN accepted + free scheme qty syncing to `med_batches` while excluding rejected units, partial & multi-invoice/advance payment math, supplier ledger running balance & `0–30`/`31–60`/`61–90`/`90+` overdue ageing buckets, `> X%` price-increase alerts & best-supplier comparison, computed 5-star supplier ratings, and Admin-only RBAC on all supplier payment/finance pages), customer CRM & retention (Khata credit-limit enforcement blocking Pharmacist/unconfirmed over-limit sales, audited Admin credit-limit override, FIFO khata settlement, chronic refill scheduling & `wa.me`/`sms:` deep links, coupon rules across `percent`/`flat`/`bogo`/`free_item` + min cart/scope/per-customer limits, auto-generated Birthday/Anniversary personal coupons, family household pooled loyalty, Bronze `1x` / Silver `1.25x` / Gold `1.5x` earn multipliers, 12-month points expiry & "Points Expiring Soon" list, and 32-char public receipt tokens returning `200`/`404`/`410` on valid/guessed/expired access), tax-inclusive GST math (`5%`, `12%`, `18%`), bill discounts & round-off, split payment total enforcement, GSTR-1 CSV formula-safe export, XSS escaping, SQL injection resistance, FEFO batch allocation, loyalty earn/redeem, finalized-invoice immutability, Purchase Order locking, and Pharmacist RBAC/IDOR isolation.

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
| Branch | `release/v2.0.1` | v2.0.1 security, E2E test suite & Windows installer release branch |
| Branch | `release/v2.1.0` | v2.1.0 Pharmacy Settings, GST billing, split payments & GSTR-1 report release branch |
| Branch | `release/v2.2.0` | v2.2.0 Audit Trail, password policy/resets, session timeout & Admin TOTP 2FA release branch |
| Branch | `release/v2.3.0` | v2.3.0 Controlled-drug schedules, statutory H1/X/NDPS register & daily reconciliation release branch |
| Branch | `release/v2.4.0` | v2.4.0 Doctor & patient clinical profiles, allergy screening/override audit, patient history & doctor sales report release branch |
| Branch | `release/v2.5.0` | v2.5.0 In-app notification center, scheduled CLI daily alerts, pure-PHP SMTP/mail digests & dashboard alerts widgets release branch |
| Branch | `release/v2.6.0` | v2.6.0 Pure-SVG Insights & P&L analytics, ABC/dead-stock/forecasting, date presets & Pharmacist My Performance release branch |
| Branch | `release/v2.7.0` | v2.7.0 Normalized salt substitutes, clinical med-view.php, Cold Chain storage badges & Ctrl+K global quick-search release branch |
| Branch | `release/v2.8.0` | v2.8.0 Stock control suite (adjustments approval workflow, stocktake, stock ledger, multi-location transfers, pure-SVG EAN-13 labels & expiry returns) release branch |
| Branch | `release/v2.9.0` | v2.9.0 Supplier financial management (GRN & purchase invoices, partial/advance supplier payments, ledger & ageing buckets, price intelligence, supplier ratings & partial PO receiving/email) release branch |
| Branch | `release/v2.10.0` | v2.10.0 Customer CRM & retention (Khata credit limits/ledger, chronic refills with WhatsApp/SMS links, coupons/promotions, birthday/anniversary offers, family accounts, tier multipliers, 12-month points expiry & public receipt links) release branch |
| Tag | `v0.1.0` | Initial repository setup (`LICENSE`) |
| Tag | `v1.0.0` | Modernized UI, security, SQL schema & baseline |
| Tag | `v1.1.0` | Simplified navigation, POS/dashboard upgrades, pharmacist sales history & CSV export |
| Tag | `v2.0.0` | Batch/FEFO inventory, barcode scanning, auto reorder & POs, digital Rx, returns/refunds, drug interactions & loyalty system |
| Tag | `v2.0.1` | Security hardening (bcrypt, rate limiting, RBAC/IDOR, secure Rx streaming), E2E test suite & standalone Windows `.exe` installer |
| Tag | `v2.1.0` | Pharmacy Settings & logo upload, HSN/MRP/GST tax-inclusive POS billing (CGST+SGST, bill discount, round-off), split payments & GSTR-1 summary report |
| Tag | `v2.2.0` | Complete Audit Trail (`audit-log.php` + JSON diff + CSV), Change Password & one-time Admin temp resets, session inactivity timeout & single-session mode, pure-PHP RFC 6238 Admin TOTP 2FA |
| Tag | `v2.3.0` | Controlled-drug compliance (`drug_schedule` OTC/G/H/H1/X/NDPS, POS Rx blocking, statutory `controlled_register` & `h1-register.php`, visual badges, daily stock reconciliation with mismatch alerts) |
| Tag | `v2.4.0` | Doctor & patient clinical profiles (`doctors`, `customer_allergies`, extended `customer`, searchable Rx doctor picker, blocking POS allergy modal with audited override reason, printable `patient-history.php` + Repeat Last Purchase, Admin `doctor-report.php`) |
| Tag | `v2.5.0` | In-app notification center & scheduled alerts (`notifications`, `notification_preferences`, topbar bell with 60s visibility-aware polling via `notifications-api.php`, CLI-only deduplicated `cron/daily_alerts.php`, pure-PHP `mail()`/SMTP socket mailer + test email in `settings.php`, `notification-preferences.php`, and Alerts widgets on both dashboards) |
| Tag | `v2.6.0` | Pure-SVG Insights & Analytics (`assets/js/charts.js`, `includes/analytics_helpers.php`, Admin `insights.php` with trends/top-10/donuts/heatmap/ABC/dead-stock/turnover/forecast/monthly P&L CSV, 14-day demand forecast in `reorder-suggestions.php`, date presets on all reports, and Pharmacist `pharm-performance.php`) |
| Tag | `v2.7.0` | Generic Substitutes & Better Search (`salts`/`med_salts` normalization, `substitutes-api.php` cheapest-first + savings/margin + POS auto-suggest on OOS/expired, `Ctrl+K` command palette via `LIKE` + `FULLTEXT` `search-api.php`, clinical `med-view.php`, and Cold Chain / Room Temp storage badges) |
| Tag | `v2.8.0` | Stock Control Tools (`stock_adjustments` + approval workflow in `stock-adjust.php`, rack-grouped physical `stocktake.php` with barcode scan & 1-click posting, reconciled `stock-ledger.php`, multi-location `locations`/`batch_location_stock` & zero-drift `stock-transfers.php`, pure-SVG EAN-13 `barcode-labels.php`, and 1-click expiry Return-to-Supplier in `expiryreport.php`) |
| Tag | `v2.9.0` | Supplier Financial Management (`grns`/`grn_items`/`purchase_invoices` in `grn.php` with scheme free qty & margin preview, partial/multi-invoice/advance `supplier_payments` in `supplier-payments.php`, Debit/Credit `supplier-ledger.php` with `0–30`/`31–60`/`61–90`/`90+` ageing buckets & printable statement, `purchase-price-history.php` best-supplier comparison & `> X%` price alerts, 5-star supplier ratings in `supplier-view.php`, and partial PO receiving/auto-close/email in `po-view.php`) |
| Tag | `v2.10.0` | Customer CRM & Retention (`customer-khata.php` credit limits, dues ledger, FIFO settlements, overdue list & audited Admin override; `refills.php` chronic refill schedules with `wa.me`/`sms:` deep links; `promotions.php` & `coupon-validate-api.php` supporting percent/flat/BOGO/free-item, scope & limits; auto-generated Birthday/Anniversary offers on dashboards; `family_groups` shared loyalty pool, Bronze `1x`/Silver `1.25x`/Gold `1.5x` multipliers & 12-month points expiry in `loyalty.php`; and expiring 32-char tokenised public receipts in `receipt-public.php`) |

---

## Authors & License

- **Adithya M**  
VCET, CSE — Licensed under the [MIT License](LICENSE).
