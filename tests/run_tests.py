#!/usr/bin/env python3
"""
Pharmacia DBMS - Automated Security & End-to-End Integration Test Suite.
Runs against a live PHP + MariaDB instance (configured via env vars or args).
"""

import base64
import hashlib
import hmac
import io
import json
import os
import re
import socket
import struct
import subprocess
import sys
import time
import zlib
from pathlib import Path
from urllib.parse import urljoin

import requests

ROOT = Path(__file__).resolve().parent.parent


def totp_rfc6238(secret_b32: str, timestamp: int | None = None, period: int = 30, digits: int = 6) -> str:
    """Pure-Python RFC 6238 TOTP generator matching includes/totp.php."""
    clean = re.sub(r"[^A-Z2-7]", "", secret_b32.upper())
    pad = (-len(clean)) % 8
    key = base64.b32decode(clean + ("=" * pad))
    counter = int((timestamp if timestamp is not None else time.time()) // period)
    msg = struct.pack(">Q", counter)
    digest = hmac.new(key, msg, hashlib.sha1).digest()
    offset = digest[-1] & 0x0F
    code = struct.unpack(">I", digest[offset:offset + 4])[0] & 0x7FFFFFFF
    return str(code % (10 ** digits)).zfill(digits)


def extract_csrf(html: str) -> str:
    m = re.search(r'name="csrf_token"\s+value="([a-f0-9]+)"', html)
    assert m, "CSRF token not found in HTML response"
    return m.group(1)


def make_minimal_png() -> bytes:
    """Create a valid 1x1 RGB PNG image in memory."""
    def chunk(ctype: bytes, data: bytes) -> bytes:
        c = ctype + data
        return struct.pack(">I", len(data)) + c + struct.pack(">I", zlib.crc32(c) & 0xFFFFFFFF)

    ihdr = struct.pack(">IIBBBBB", 1, 1, 8, 2, 0, 0, 0)
    idat = zlib.compress(b"\x00\xff\x00\x00")
    return b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr) + chunk(b"IDAT", idat) + chunk(b"IEND", b"")


def wait_port(host: str, port: int, timeout: float = 20.0) -> None:
    deadline = time.time() + timeout
    while time.time() < deadline:
        try:
            with socket.create_connection((host, port), timeout=1.0):
                return
        except OSError:
            time.sleep(0.25)
    raise RuntimeError(f"Timed out waiting for {host}:{port}")


def find_free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


def run_static_checks(php_exe: str) -> None:
    print("[1/5] Running PHP syntax lint across all .php files...")
    php_files = sorted(ROOT.rglob("*.php"))
    assert len(php_files) > 30, f"Unexpectedly few PHP files: {len(php_files)}"
    for f in php_files:
        res = subprocess.run([php_exe, "-l", str(f)], capture_output=True, text=True)
        assert res.returncode == 0, f"PHP lint failed for {f}: {res.stdout}\n{res.stderr}"

    sql_text = (ROOT / "database" / "pharmacy.sql").read_text(encoding="utf-8")
    assert "$2y$" in sql_text, "Expected bcrypt hashes in database/pharmacy.sql"
    assert "'admin123'" not in sql_text and "'pharma123'" not in sql_text, "Plaintext seed passwords still in pharmacy.sql!"
    assert "CREATE TABLE `settings`" in sql_text, "Missing settings table in pharmacy.sql"
    assert "CREATE TABLE `sales_payments`" in sql_text, "Missing sales_payments table in pharmacy.sql"
    assert "CREATE TABLE `audit_log`" in sql_text, "Missing audit_log table in pharmacy.sql"
    assert "CREATE TABLE `controlled_register`" in sql_text, "Missing controlled_register table in pharmacy.sql"
    assert "CREATE TABLE `doctors`" in sql_text, "Missing doctors table in pharmacy.sql"
    assert "CREATE TABLE `customer_allergies`" in sql_text, "Missing customer_allergies table in pharmacy.sql"
    assert "CREATE TABLE `notifications`" in sql_text, "Missing notifications table in pharmacy.sql"
    assert "CREATE TABLE `notification_preferences`" in sql_text, "Missing notification_preferences table in pharmacy.sql"
    assert "CREATE TABLE `salts`" in sql_text and "CREATE TABLE `med_salts`" in sql_text, "Missing salts/med_salts tables in pharmacy.sql"
    assert "`storage_category`" in sql_text and "FULLTEXT KEY `ft_meds_search`" in sql_text, "Missing storage_category or FULLTEXT index in pharmacy.sql"
    for tbl in ("stock_adjustments", "locations", "batch_location_stock", "stock_transfers", "stock_transfer_items", "stocktake_sessions", "stocktake_items", "grns", "grn_items", "purchase_invoices", "supplier_payments", "supplier_payment_allocations", "family_groups", "customer_credit_entries", "chronic_refills", "promotions", "promotion_redemptions", "invoice_share_tokens"):
        assert f"CREATE TABLE `{tbl}`" in sql_text, f"Missing {tbl} table in pharmacy.sql"
    assert (ROOT / "includes" / "stock_helpers.php").is_file(), "Missing includes/stock_helpers.php"
    assert (ROOT / "includes" / "supplier_helpers.php").is_file(), "Missing includes/supplier_helpers.php"
    assert (ROOT / "includes" / "customer_helpers.php").is_file(), "Missing includes/customer_helpers.php"
    assert "`blood_group`" in sql_text and "`known_allergies`" in sql_text and "`chronic_conditions`" in sql_text, "Missing clinical profile columns in pharmacy.sql"
    assert "`drug_schedule`" in sql_text and "'NDPS'" in sql_text, "Missing drug_schedule ENUM in pharmacy.sql"
    assert "`hsn_code`" in sql_text and "`gst_percent`" in sql_text and "`mrp`" in sql_text, "Missing GST/HSN/MRP columns in pharmacy.sql"
    assert "`totp_secret`" in sql_text and "`must_change_password`" in sql_text and "`session_token`" in sql_text, "Missing security columns in pharmacy.sql"
    assert (ROOT / "uploads" / ".htaccess").is_file(), "Missing uploads/.htaccess"
    assert (ROOT / "uploads" / "prescriptions" / ".htaccess").is_file(), "Missing uploads/prescriptions/.htaccess"
    assert (ROOT / "uploads" / "logos" / ".htaccess").is_file(), "Missing uploads/logos/.htaccess"
    assert (ROOT / "cron" / ".htaccess").is_file(), "Missing cron/.htaccess"
    cron_text = (ROOT / "cron" / "daily_alerts.php").read_text(encoding="utf-8")
    assert "PHP_SAPI !== 'cli'" in cron_text, "cron/daily_alerts.php must refuse web execution!"
    js_text = (ROOT / "assets" / "js" / "app.js").read_text(encoding="utf-8")
    assert "/^[=+\\-@\\t\\r]/" in js_text, "Missing CSV formula injection sanitization in app.js"
    assert "initSessionTimeoutMonitor" in js_text, "Missing session timeout monitor in app.js"
    assert "initNotificationCenter" in js_text and "visibilitychange" in js_text, "Missing notification polling/visibility pause in app.js"
    assert "initCommandPalette" in js_text and "initSubstitutesModal" in js_text, "Missing command palette / substitutes modal in app.js"
    charts_js = (ROOT / "assets" / "js" / "charts.js").read_text(encoding="utf-8")
    charts_js_no_ns = charts_js.replace("http://www.w3.org/2000/svg", "")
    assert "PharmaciaCharts" in charts_js and "http://" not in charts_js_no_ns and "https://" not in charts_js_no_ns, "charts.js must be self-contained without CDN links"
    assert (ROOT / "includes" / "analytics_helpers.php").is_file(), "Missing includes/analytics_helpers.php"
    auth_text = (ROOT / "includes" / "auth.php").read_text(encoding="utf-8")
    assert "function csv_safe_cell" in auth_text, "Missing server-side csv_safe_cell helper in includes/auth.php"

    # Unit-test pure-PHP TOTP RFC 6238 & server-side session inactivity timeout via PHP CLI
    cli_test = (
        "require 'includes/auth.php'; require 'includes/totp.php'; "
        "$sec = totp_generate_secret(32); $c = totp_at($sec, 1700000000); "
        "if (!totp_verify($sec, $c, 0, 1700000000)) exit(11); "
        "if (totp_verify($sec, '000000', 0, 1700000000) && $c !== '000000') exit(12); "
        "if (validate_password_policy('short1A') === null) exit(13); "
        "if (validate_password_policy('ValidPass1') !== null) exit(14); "
        "$_SESSION = ['user' => 'admin', 'role' => 'admin', 'session_timeout_seconds' => 1200, 'last_activity' => time() - 1205]; "
        "$st = enforce_session_security(null, true); "
        "if ($st['ok'] !== false || $st['reason'] !== 'timeout') exit(15); "
        "echo 'CLI_OK';"
    )
    res_cli = subprocess.run([php_exe, "-r", cli_test], cwd=str(ROOT), capture_output=True, text=True)
    assert res_cli.returncode == 0 and "CLI_OK" in res_cli.stdout, f"PHP CLI unit check failed: {res_cli.stdout} {res_cli.stderr}"
    print(f"      Passed ({len(php_files)} PHP files linted, static & CLI security checks OK).")


def run_suite(base_url: str, db_conn_cmd: list[str], php_exe: str = "php") -> None:
    def sql_scalar(query: str) -> str:
        res = subprocess.run(db_conn_cmd + ["-N", "-B", "-e", query], capture_output=True, text=True, check=True)
        return res.stdout.strip()

    # ------------------------------------------------------------------
    # 2. Router, Headers, Unauthenticated Access & SQLi Fuzzing
    # ------------------------------------------------------------------
    print("[2/5] Testing security headers, router blocks & access controls...")
    anon = requests.Session()
    for blocked in ["/.env", "/database/pharmacy.sql", "/uploads/prescriptions/.gitkeep", "/uploads/logos/.gitkeep", "/includes/auth.php", "/cron/daily_alerts.php", "/cron/.htaccess", "/router.php"]:
        r = anon.get(base_url + blocked, allow_redirects=False)
        assert r.status_code == 403, f"Expected 403 for {blocked}, got {r.status_code}"

    # Unauthenticated JSON endpoints must return 401
    for api_path in ["/notifications-api.php", "/search-api.php?q=Paracetamol", "/substitutes-api.php?med_id=101", "/coupon-validate-api.php?sid=1&code=SAVE10"]:
        r_api_anon = anon.get(base_url + api_path, allow_redirects=False)
        assert r_api_anon.status_code == 401, f"Unauthenticated {api_path} returned {r_api_anon.status_code}"

    r_login = anon.get(base_url + "/mainpage.php")
    assert r_login.status_code == 200
    for hdr in ["X-Frame-Options", "X-Content-Type-Options", "Content-Security-Policy", "Referrer-Policy"]:
        assert hdr in r_login.headers, f"Missing security header {hdr}"
    set_cookie = r_login.headers.get("Set-Cookie", "")
    assert "HttpOnly" in set_cookie and "SameSite=Lax" in set_cookie, f"Weak cookie flags: {set_cookie}"

    protected = [
        "/adminmainpage.php", "/pharmmainpage.php", "/pos1.php", "/pos2.php",
        "/pharm-pos1.php", "/pharm-pos2.php", "/batches.php", "/prescriptions.php",
        "/prescription-file.php?id=1", "/drug-interactions.php", "/returns.php",
        "/loyalty.php", "/purchase-orders.php", "/po-view.php?id=1",
        "/reorder-suggestions.php", "/inventory-view.php", "/employee-view.php",
        "/customer-view.php", "/supplier-view.php", "/sales-view.php",
        "/salesreport.php", "/gstreport.php", "/settings.php", "/logo-file.php",
        "/audit-log.php", "/change-password.php", "/security-2fa.php",
        "/h1-register.php", "/controlled-reconciliation.php",
        "/doctor-view.php", "/doctor-add.php", "/doctor-report.php", "/patient-history.php",
        "/notification-preferences.php", "/insights.php", "/pharm-performance.php", "/med-view.php?id=101",
        "/stock-adjust.php", "/stocktake.php", "/stock-ledger.php", "/stock-transfers.php", "/barcode-labels.php",
        "/grn.php", "/supplier-payments.php", "/supplier-ledger.php", "/purchase-price-history.php",
        "/customer-khata.php", "/refills.php", "/promotions.php",
        "/stockreport.php", "/expiryreport.php",
    ]
    for path in protected:
        r = anon.get(base_url + path, allow_redirects=False)
        assert r.status_code in (302, 303), f"Unauthenticated {path} returned {r.status_code}"
        assert "mainpage" in r.headers.get("Location", ""), f"Unexpected redirect for {path}: {r.headers.get('Location')}"

    # ------------------------------------------------------------------
    # 3. Authentication, CSRF, Rate Limit, Legacy Upgrade, Logout CSRF
    # ------------------------------------------------------------------
    print("[3/5] Testing authentication, CSRF, rate limiting & legacy upgrade...")
    # Login without CSRF must fail
    r = anon.post(base_url + "/mainpage.php", data={"uname": "admin", "pwd": "admin123", "submit": "1"}, allow_redirects=False)
    assert r.status_code == 200 and "Security check failed" in r.text

    # SQL injection attempt on login must fail
    csrf = extract_csrf(r_login.text)
    r = anon.post(base_url + "/mainpage.php", data={"csrf_token": csrf, "uname": "' OR '1'='1", "pwd": "x", "submit": "1"}, allow_redirects=False)
    assert r.status_code == 200 and "Invalid administrator" in r.text

    # Rate limit after 5 failed attempts (separate session)
    rl_sess = requests.Session()
    rl_page = rl_sess.get(base_url + "/mainpage.php")
    rl_csrf = extract_csrf(rl_page.text)
    for _ in range(5):
        rl_sess.post(base_url + "/mainpage.php", data={"csrf_token": rl_csrf, "uname": "admin", "pwd": "wrong", "submit": "1"})
    r_locked = rl_sess.post(base_url + "/mainpage.php", data={"csrf_token": rl_csrf, "uname": "admin", "pwd": "admin123", "submit": "1"})
    assert "Too many failed sign-in attempts" in r_locked.text, "Rate limit did not trigger!"

    # Admin login succeeds
    admin = requests.Session()
    p = admin.get(base_url + "/mainpage.php")
    r = admin.post(base_url + "/mainpage.php", data={"csrf_token": extract_csrf(p.text), "uname": "admin", "pwd": "admin123", "submit": "1"})
    assert r.status_code == 200 and "Admin Dashboard" in r.text

    # Logout via GET must NOT destroy session
    admin.get(base_url + "/logout.php")
    r_still = admin.get(base_url + "/adminmainpage.php", allow_redirects=False)
    assert r_still.status_code == 200, "GET logout.php should not log out!"

    # Logout via POST + CSRF works
    logout_csrf = extract_csrf(r_still.text)
    admin.post(base_url + "/logout.php", data={"csrf_token": logout_csrf})
    r_after = admin.get(base_url + "/adminmainpage.php", allow_redirects=False)
    assert r_after.status_code in (302, 303), "POST logout failed to clear session!"

    # Re-login as Admin
    p = admin.get(base_url + "/mainpage.php")
    admin.post(base_url + "/mainpage.php", data={"csrf_token": extract_csrf(p.text), "uname": "admin", "pwd": "admin123", "submit": "1"})

    # ------------------------------------------------------------------
    # 4. Admin CRUD, XSS Escaping, Legacy Upgrade, Upload Security, POS & FEFO
    # ------------------------------------------------------------------
    print("[4/5] Testing CRUD, XSS escaping, upload security, PO, FEFO & POS...")
    # Add Medicine with XSS payload in name
    p = admin.get(base_url + "/inventory-add.php")
    xss_name = 'TestMed <script>alert(1)</script>'
    r = admin.post(base_url + "/inventory-add.php", data={
        "csrf_token": extract_csrf(p.text),
        "medid": "901",
        "medname": xss_name,
        "barcode": "8909990009011",
        "cat": "Tablet",
        "qty": "10",
        "sp": "50.00",
        "loc": "Rack Z-9",
        "min_stock": "20",
        "reorder_qty": "40",
        "composition": "TestComp 10mg",
        "contraindications": "None",
        "add": "1",
    })
    assert r.status_code == 200
    assert "<script>alert(1)</script>" not in r.text, "Unescaped XSS in inventory-view.php!"
    assert "&lt;script&gt;alert(1)&lt;/script&gt;" in r.text

    # Add two batches for med 901 (early & late) to verify FEFO
    p = admin.get(base_url + "/batches.php")
    csrf_b = extract_csrf(p.text)
    admin.post(base_url + "/batches.php", data={
        "csrf_token": csrf_b, "med_id": "901", "sup_id": "201",
        "batch_no": "BCH-901-LATE", "mfg_date": "2026-01-01", "exp_date": "2028-12-31",
        "batch_qty": "10", "unit_cost": "25.00", "add_batch": "1"
    })
    p = admin.get(base_url + "/batches.php")
    admin.post(base_url + "/batches.php", data={
        "csrf_token": extract_csrf(p.text), "med_id": "901", "sup_id": "201",
        "batch_no": "BCH-901-EARLY", "mfg_date": "2026-01-01", "exp_date": "2027-06-01",
        "batch_qty": "5", "unit_cost": "25.00", "add_batch": "1"
    })
    assert sql_scalar("SELECT med_qty FROM meds WHERE med_id = 901") == "25"

    # Employee add: enforce min password length, duplicate username rollback, and legacy plaintext upgrade
    p = admin.get(base_url + "/employee-add.php")
    r_short = admin.post(base_url + "/employee-add.php", data={
        "csrf_token": extract_csrf(p.text),
        "eid": "99", "etype": "Pharmacist", "efname": "Short", "elname": "Pwd",
        "ebdate": "1995-01-01", "eage": "30", "esex": "Male", "ejdate": "2026-01-01",
        "esal": "30000", "ephno": "9999999999", "e_mail": "short@test.local", "eadd": "Addr",
        "e_username": "shortuser", "e_pass": "123", "add": "1",
    })
    assert "at least 6 characters" in r_short.text
    assert sql_scalar("SELECT COUNT(*) FROM employee WHERE e_id = 99") == "0"

    # Duplicate username must roll back employee insert cleanly
    p = admin.get(base_url + "/employee-add.php")
    r_dup = admin.post(base_url + "/employee-add.php", data={
        "csrf_token": extract_csrf(p.text),
        "eid": "99", "etype": "Pharmacist", "efname": "Dup", "elname": "User",
        "ebdate": "1995-01-01", "eage": "30", "esex": "Male", "ejdate": "2026-01-01",
        "esal": "30000", "ephno": "9999999999", "e_mail": "dup@test.local", "eadd": "Addr",
        "e_username": "pharmacist", "e_pass": "secret123", "add": "1",
    })
    assert "already exist" in r_dup.text
    assert sql_scalar("SELECT COUNT(*) FROM employee WHERE e_id = 99") == "0"

    # Valid new employee
    p = admin.get(base_url + "/employee-add.php")
    admin.post(base_url + "/employee-add.php", data={
        "csrf_token": extract_csrf(p.text),
        "eid": "99", "etype": "Pharmacist", "efname": "Temp", "elname": "Pharm",
        "ebdate": "1995-01-01", "eage": "30", "esex": "Male", "ejdate": "2026-01-01",
        "esal": "30000", "ephno": "9999999999", "e_mail": "temp@test.local", "eadd": "Addr",
        "e_username": "temppharm", "e_pass": "tempPass123", "add": "1",
    })
    stored_hash = sql_scalar("SELECT e_pass FROM emplogin WHERE e_id = 99")
    assert stored_hash.startswith("$2y$"), f"Employee password not hashed: {stored_hash}"

    # Legacy plaintext upgrade test
    sql_scalar("UPDATE emplogin SET e_pass = 'legacyPass1' WHERE e_id = 99")
    temp_ph = requests.Session()
    lp = temp_ph.get(base_url + "/mainpage1.php")
    r_leg = temp_ph.post(base_url + "/mainpage1.php", data={
        "csrf_token": extract_csrf(lp.text), "uname": "temppharm", "pwd": "legacyPass1", "submit": "1"
    })
    assert "Pharmacist Dashboard" in r_leg.text
    upgraded_hash = sql_scalar("SELECT e_pass FROM emplogin WHERE e_id = 99")
    assert upgraded_hash.startswith("$2y$"), "Legacy plaintext password was not upgraded on login!"

    # Prescription upload security: reject fake .jpg containing PHP code
    p = admin.get(base_url + "/prescriptions.php")
    r_bad_rx = admin.post(
        base_url + "/prescriptions.php",
        data={"csrf_token": extract_csrf(p.text), "c_id": "401", "doctor_name": "Dr. Test", "rx_date": "2026-12-05", "add_rx": "1"},
        files={"rx_file": ("shell.jpg", b"<?php echo 'pwned'; ?>", "image/jpeg")},
    )
    assert "does not match" in r_bad_rx.text or "invalid" in r_bad_rx.text.lower(), "Fake PHP-in-JPG upload was not rejected!"

    # Valid PNG upload + authenticated download
    p = admin.get(base_url + "/prescriptions.php")
    r_good_rx = admin.post(
        base_url + "/prescriptions.php",
        data={"csrf_token": extract_csrf(p.text), "c_id": "401", "doctor_name": "Dr. Valid", "rx_date": "2026-12-05", "notes": "Test Rx", "add_rx": "1"},
        files={"rx_file": ("rx.png", make_minimal_png(), "image/png")},
    )
    assert "uploaded and queued" in r_good_rx.text
    rx_id = sql_scalar("SELECT MAX(rx_id) FROM prescriptions")
    r_dl_anon = anon.get(base_url + f"/prescription-file.php?id={rx_id}", allow_redirects=False)
    assert r_dl_anon.status_code in (302, 303), "Unauthenticated prescription download should redirect!"
    r_dl_auth = admin.get(base_url + f"/prescription-file.php?id={rx_id}")
    assert r_dl_auth.status_code == 200 and r_dl_auth.headers.get("Content-Type") == "image/png"
    assert r_dl_auth.headers.get("X-Content-Type-Options") == "nosniff"

    # Admin POS + FEFO + Loyalty Checkout + Finalized Lock
    p = admin.get(base_url + "/pos1.php?new=1")
    r_start = admin.post(base_url + "/pos1.php", data={"csrf_token": extract_csrf(p.text), "cid": "401", "custadd": "1"})
    assert "Started new order #" in r_start.text
    sale_id = sql_scalar("SELECT MAX(sale_id) FROM sales")
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {sale_id}") == "Draft"

    # Add 7 units of med 901 -> should take 5 from BCH-901-EARLY and 2 from BCH-901-LATE (FEFO!)
    p = admin.get(base_url + f"/pos1.php?sid={sale_id}")
    r_add = admin.post(base_url + f"/pos1.php?sid={sale_id}", data={
        "csrf_token": extract_csrf(p.text), "sid": sale_id, "medid": "901", "med": "901", "mcqty": "7", "add": "1"
    })
    assert "BCH-901-EARLY" in r_add.text and "BCH-901-LATE" in r_add.text
    assert sql_scalar("SELECT batch_qty FROM med_batches WHERE batch_no = 'BCH-901-EARLY'") == "0"
    assert sql_scalar("SELECT batch_qty FROM med_batches WHERE batch_no = 'BCH-901-LATE'") == "8"

    # Verify pos2.php shows Draft checkout + loyalty form even though total_amt > 0!
    p2 = admin.get(base_url + f"/pos2.php?sid={sale_id}")
    assert "Complete Order &amp; Award Points" in p2.text, "pos2.php prematurely marked Draft order as finalized!"

    pts_before = int(sql_scalar("SELECT loyalty_points FROM customer WHERE c_id = 401"))
    r_fin = admin.post(base_url + f"/pos2.php?sid={sale_id}", data={
        "csrf_token": extract_csrf(p2.text), "redeem_points": "50", "custadd": "1"
    })
    assert "finalized!" in r_fin.text
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {sale_id}") == "Finalized"
    # 7 * 50 = 350; -50 redeem = 300; earned = 30; net points = pts_before - 50 + 30
    pts_after = int(sql_scalar("SELECT loyalty_points FROM customer WHERE c_id = 401"))
    assert pts_after == pts_before - 50 + 30, f"Unexpected loyalty balance: {pts_before} -> {pts_after}"

    # Attempt mutating finalized sale via pos1.php and pos-delete.php must be blocked!
    p_lock = admin.get(base_url + f"/pos1.php?sid={sale_id}")
    r_mut = admin.post(base_url + f"/pos1.php?sid={sale_id}", data={
        "csrf_token": extract_csrf(p_lock.text), "sid": sale_id, "medid": "901", "med": "901", "mcqty": "1", "add": "1"
    })
    assert "finalized and locked" in r_mut.text
    r_del = admin.post(base_url + "/pos-delete.php", data={
        "csrf_token": extract_csrf(p_lock.text), "slid": sale_id, "mid": "901", "return": "pos1"
    })
    assert "Cannot remove items from a finalized invoice" in r_del.text

    # Purchase Orders & Receiving + Lock
    p = admin.get(base_url + "/reorder-suggestions.php")
    assert "Export CSV" in p.text
    p = admin.get(base_url + "/purchase-orders.php")
    r_po = admin.post(base_url + "/purchase-orders.php", data={
        "csrf_token": extract_csrf(p.text), "sup_id": "201", "order_date": "2026-12-05", "expected_date": "2026-12-10", "notes": "Test PO", "create_po": "1"
    })
    po_id = sql_scalar("SELECT MAX(po_id) FROM purchase_orders")
    p = admin.get(base_url + f"/po-view.php?id={po_id}")
    admin.post(base_url + f"/po-view.php?id={po_id}", data={
        "csrf_token": extract_csrf(p.text), "med_id": "901", "ordered_qty": "20", "unit_cost": "22.00", "add_item": "1"
    })
    p = admin.get(base_url + f"/po-view.php?id={po_id}")
    r_recv = admin.post(base_url + f"/po-view.php?id={po_id}", data={
        "csrf_token": extract_csrf(p.text), "receive_po": "1"
    })
    assert "received!" in r_recv.text
    assert sql_scalar(f"SELECT status FROM purchase_orders WHERE po_id = {po_id}") == "Received"

    # Adding item to Received PO must fail
    r_po_mut = admin.post(base_url + f"/po-view.php?id={po_id}", data={
        "csrf_token": extract_csrf(r_recv.text), "med_id": "901", "ordered_qty": "5", "unit_cost": "22.00", "add_item": "1"
    })
    assert "Draft or Ordered" in r_po_mut.text

    # Sales Report & SQLi / Date validation
    p = admin.get(base_url + "/salesreport.php")
    r_bad_date = admin.post(base_url + "/salesreport.php", data={"start": "not-a-date", "end": "2026-12-05", "submit": "1"})
    assert "valid start and end dates" in r_bad_date.text

    # ------------------------------------------------------------------
    # 4b. Pharmacy Settings (Admin CRUD + Logo Validation), GST Math (5/12/18%),
    #     Bill Discount + Round-Off, Split Payments & GST Summary Report
    # ------------------------------------------------------------------
    print("[4b/6] Testing Pharmacy Settings, GST math (5/12/18%), split payments & GSTR-1 report...")
    p_set = admin.get(base_url + "/settings.php")
    assert p_set.status_code == 200 and "Pharmacy Settings" in p_set.text

    # Reject invalid GSTIN
    r_bad_gstin = admin.post(base_url + "/settings.php", data={
        "csrf_token": extract_csrf(p_set.text),
        "pharmacy_name": "Pharmacia Care Center",
        "pharmacy_address": "101 Health Ave, Mangalore",
        "pharmacy_phone": "+91 90000 11111",
        "gstin": "INVALID-GSTIN",
        "dl_no_20": "KA-20-99001",
        "dl_no_21": "KA-21-99002",
        "invoice_footer": "Thank you for visiting Pharmacia Care Center!",
        "currency_symbol": "₹",
        "low_stock_threshold": "40",
        "expiry_alert_days": "120",
        "save_settings": "1",
    })
    assert "Invalid GSTIN format" in r_bad_gstin.text, "Invalid GSTIN was not rejected!"

    # Reject fake PHP-in-PNG logo upload
    p_set = admin.get(base_url + "/settings.php")
    r_bad_logo = admin.post(
        base_url + "/settings.php",
        data={
            "csrf_token": extract_csrf(p_set.text),
            "pharmacy_name": "Pharmacia Care Center",
            "pharmacy_address": "101 Health Ave, Mangalore",
            "pharmacy_phone": "+91 90000 11111",
            "gstin": "29AABCP1234F1Z5",
            "dl_no_20": "KA-20-99001",
            "dl_no_21": "KA-21-99002",
            "invoice_footer": "Thank you for visiting Pharmacia Care Center!",
            "currency_symbol": "₹",
            "low_stock_threshold": "40",
            "expiry_alert_days": "120",
            "save_settings": "1",
        },
        files={"pharmacy_logo": ("evil.png", b"<?php echo 'hack'; ?>", "image/png")},
    )
    assert "does not match" in r_bad_logo.text or "invalid" in r_bad_logo.text.lower(), "Fake logo upload was not rejected!"

    # Save valid settings + valid PNG logo
    p_set = admin.get(base_url + "/settings.php")
    r_save_set = admin.post(
        base_url + "/settings.php",
        data={
            "csrf_token": extract_csrf(p_set.text),
            "pharmacy_name": "Pharmacia Care Center",
            "pharmacy_address": "101 Health Ave, Mangalore",
            "pharmacy_phone": "+91 90000 11111",
            "gstin": "29AABCP1234F1Z5",
            "dl_no_20": "KA-20-99001",
            "dl_no_21": "KA-21-99002",
            "invoice_footer": "Thank you for visiting Pharmacia Care Center!",
            "currency_symbol": "₹",
            "low_stock_threshold": "40",
            "expiry_alert_days": "120",
            "save_settings": "1",
        },
        files={"pharmacy_logo": ("logo.png", make_minimal_png(), "image/png")},
    )
    assert "saved successfully" in r_save_set.text
    r_logo_auth = admin.get(base_url + "/logo-file.php")
    assert r_logo_auth.status_code == 200 and r_logo_auth.headers.get("Content-Type") == "image/png"
    assert r_logo_auth.headers.get("X-Content-Type-Options") == "nosniff"

    # Add 3 medicines at 5%, 12%, and 18% GST with exact tax-inclusive MRP prices
    gst_test_meds = [
        ("905", "GST5 Med", "8909990009059", "105.00", "105.00", "30049005", "5"),
        ("912", "GST12 Med", "8909990009127", "112.00", "112.00", "30049012", "12"),
        ("918", "GST18 Med", "8909990009189", "118.00", "118.00", "30049018", "18"),
    ]
    for mid, mname, mbar, msp, mmrp, mhsn, mgst in gst_test_meds:
        p_inv = admin.get(base_url + "/inventory-add.php")
        r_inv = admin.post(base_url + "/inventory-add.php", data={
            "csrf_token": extract_csrf(p_inv.text),
            "medid": mid, "medname": mname, "barcode": mbar, "cat": "Tablet",
            "qty": "50", "sp": msp, "mrp": mmrp, "hsn_code": mhsn, "gst_percent": mgst,
            "loc": "Rack G-1", "min_stock": "10", "reorder_qty": "25",
            "composition": f"Test {mgst}%", "contraindications": "", "add": "1",
        })
        assert r_inv.status_code == 200 and mname in r_inv.text

    # Create a POS sale with all three GST slabs (5%, 12%, 18%)
    p_pos = admin.get(base_url + "/pos1.php?new=1")
    admin.post(base_url + "/pos1.php", data={"csrf_token": extract_csrf(p_pos.text), "cid": "402", "custadd": "1"})
    gst_sid = sql_scalar("SELECT MAX(sale_id) FROM sales")
    for mid in ("905", "912", "918"):
        p_pos = admin.get(base_url + f"/pos1.php?sid={gst_sid}")
        admin.post(base_url + f"/pos1.php?sid={gst_sid}", data={
            "csrf_token": extract_csrf(p_pos.text), "sid": gst_sid,
            "medid": mid, "med": mid, "mcqty": "1", "add": "1",
        })

    # Verify exact per-line tax-inclusive GST math (5%, 12%, 18%)
    # 5%:  105.00 -> taxable 100.00, cgst 2.50, sgst 2.50
    # 12%: 112.00 -> taxable 100.00, cgst 6.00, sgst 6.00
    # 18%: 118.00 -> taxable 100.00, cgst 9.00, sgst 9.00
    assert sql_scalar(f"SELECT CONCAT(taxable_amt,'|',cgst_amt,'|',sgst_amt) FROM sales_items WHERE sale_id={gst_sid} AND med_id=905") == "100.00|2.50|2.50"
    assert sql_scalar(f"SELECT CONCAT(taxable_amt,'|',cgst_amt,'|',sgst_amt) FROM sales_items WHERE sale_id={gst_sid} AND med_id=912") == "100.00|6.00|6.00"
    assert sql_scalar(f"SELECT CONCAT(taxable_amt,'|',cgst_amt,'|',sgst_amt) FROM sales_items WHERE sale_id={gst_sid} AND med_id=918") == "100.00|9.00|9.00"
    assert sql_scalar(f"SELECT CONCAT(subtotal_amt,'|',taxable_amt,'|',cgst_amt,'|',sgst_amt,'|',total_amt) FROM sales WHERE sale_id={gst_sid}") == "335.00|300.00|17.50|17.50|335.00"

    # Split payment mismatch must be rejected and invoice must stay Draft
    p_gst2 = admin.get(base_url + f"/pos2.php?sid={gst_sid}")
    r_mismatch = admin.post(base_url + f"/pos2.php?sid={gst_sid}", data={
        "csrf_token": extract_csrf(p_gst2.text),
        "bill_discount_type": "amount",
        "bill_discount_value": "4.40",
        "redeem_points": "0",
        "payment_mode[]": ["Cash", "UPI"],
        "payment_amount[]": ["100.00", "100.00"],
        "payment_ref[]": ["", "UTR-MISMATCH"],
        "custadd": "1",
    })
    assert "must exactly equal the invoice total" in r_mismatch.text, "Mismatched split payment was not rejected!"
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id={gst_sid}") == "Draft"

    # Finalize with bill discount ₹4.40 -> net before round 330.60 -> round-off +0.40 -> grand total 331.00
    # Split payments: Cash 131.00 + UPI 150.00 + Card 50.00 == 331.00
    r_split_ok = admin.post(base_url + f"/pos2.php?sid={gst_sid}", data={
        "csrf_token": extract_csrf(r_mismatch.text),
        "bill_discount_type": "amount",
        "bill_discount_value": "4.40",
        "redeem_points": "0",
        "payment_mode[]": ["Cash", "UPI", "Card"],
        "payment_amount[]": ["131.00", "150.00", "50.00"],
        "payment_ref[]": ["", "UTR-TEST-99", "VISA-4242"],
        "custadd": "1",
    })
    assert "finalized!" in r_split_ok.text
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id={gst_sid}") == "Finalized"
    assert sql_scalar(f"SELECT CONCAT(bill_discount_amt,'|',round_off,'|',total_amt) FROM sales WHERE sale_id={gst_sid}") == "4.40|0.40|331.00"
    assert sql_scalar(f"SELECT FORMAT(SUM(amount), 2) FROM sales_payments WHERE sale_id={gst_sid}") == "331.00"
    assert sql_scalar(f"SELECT COUNT(*) FROM sales_payments WHERE sale_id={gst_sid}") == "3"

    # Verify printable invoice renders settings header, GSTIN, DL numbers, HSN, GST summary, payments & amount in words
    for expected_text in [
        "Pharmacia Care Center", "29AABCP1234F1Z5", "KA-20-99001", "KA-21-99002",
        "30049005", "30049012", "30049018", "GST Summary by Tax Rate",
        "UTR-TEST-99", "VISA-4242", "Rupees Three Hundred Thirty One Only",
    ]:
        assert expected_text in r_split_ok.text, f"Missing '{expected_text}' in finalized GST tax invoice!"

    # Finalized invoice immutability check on pos2.php
    r_refin = admin.post(base_url + f"/pos2.php?sid={gst_sid}", data={
        "csrf_token": extract_csrf(r_split_ok.text),
        "bill_discount_type": "percent", "bill_discount_value": "50",
        "redeem_points": "0", "payment_mode[]": ["Cash"], "payment_amount[]": ["100.00"], "payment_ref[]": [""],
        "custadd": "1",
    })
    assert "already finalized and immutable" in r_refin.text
    assert sql_scalar(f"SELECT total_amt FROM sales WHERE sale_id={gst_sid}") == "331.00"

    # GST Summary Report & CSV export
    today_iso = time.strftime("%Y-%m-%d")
    r_gst_rep = admin.get(base_url + f"/gstreport.php?start={today_iso}&end={today_iso}")
    assert r_gst_rep.status_code == 200 and "GSTR-1 Style Summary by Tax Rate" in r_gst_rep.text
    assert "30049005" in r_gst_rep.text and "30049012" in r_gst_rep.text and "30049018" in r_gst_rep.text
    r_gst_csv = admin.get(base_url + f"/gstreport.php?export=csv&start={today_iso}&end={today_iso}")
    assert r_gst_csv.status_code == 200 and "text/csv" in r_gst_csv.headers.get("Content-Type", "")
    assert "GSTR-1 SUMMARY BY TAX RATE" in r_gst_csv.text and "29AABCP1234F1Z5" in r_gst_csv.text
    r_gst_bad = admin.post(base_url + "/gstreport.php", data={"start": "invalid", "end": today_iso, "submit": "1"})
    assert "valid start and end dates" in r_gst_bad.text

    # ------------------------------------------------------------------
    # 5. Pharmacist RBAC & IDOR Protection
    # ------------------------------------------------------------------
    print("[5/5] Testing Pharmacist RBAC, IDOR isolation & reports...")
    ph = requests.Session()
    p = ph.get(base_url + "/mainpage1.php")
    r = ph.post(base_url + "/mainpage1.php", data={"csrf_token": extract_csrf(p.text), "uname": "pharmacist", "pwd": "pharma123", "submit": "1"})
    assert "Pharmacist Dashboard" in r.text

    # Pharmacist blocked from Admin pages (including Settings, GST Report, Audit Log, Admin 2FA, Doctors, Doctor Sales Report, Insights, Stocktake & Supplier Finance)
    for admin_only in ["/adminmainpage.php", "/employee-view.php", "/purchase-orders.php", "/salesreport.php", "/gstreport.php", "/settings.php", "/audit-log.php", "/security-2fa.php", "/pos1.php", "/inventory-add.php", "/doctor-view.php", "/doctor-add.php", "/doctor-update.php?id=1", "/doctor-report.php", "/insights.php", "/stocktake.php", "/grn.php", "/supplier-payments.php", "/supplier-ledger.php", "/purchase-price-history.php", "/promotions.php"]:
        ra = ph.get(base_url + admin_only, allow_redirects=False)
        assert ra.status_code in (302, 303), f"Pharmacist accessed admin-only {admin_only}!"

    # Pharmacist CAN access Patient Medication History (shared clinical read/repeat page)
    r_ph_hist = ph.get(base_url + "/patient-history.php?cid=401")
    assert r_ph_hist.status_code == 200 and "Patient Medication History" in r_ph_hist.text and "Kavya Nair" in r_ph_hist.text

    # Pharmacist POST to settings.php must also be blocked
    ra_post_set = ph.post(base_url + "/settings.php", data={"pharmacy_name": "Hacked", "save_settings": "1"}, allow_redirects=False)
    assert ra_post_set.status_code in (302, 303), "Pharmacist was able to POST to settings.php!"
    assert sql_scalar("SELECT setting_value FROM settings WHERE setting_key='pharmacy_name'") == "Pharmacia Care Center"

    # Pharmacist cannot tamper with Admin's sale_id
    p_ph = ph.get(base_url + "/pharm-pos1.php?new=1")
    r_idor = ph.post(base_url + f"/pharm-pos1.php?sid={sale_id}", data={
        "csrf_token": extract_csrf(p_ph.text), "sid": sale_id, "medid": "101", "med": "101", "mcqty": "1", "add": "1"
    })
    assert "not found in your active counter workspace" in r_idor.text
    r_idor_del = ph.post(base_url + "/pharm-pos-delete.php", data={
        "csrf_token": extract_csrf(p_ph.text), "slid": sale_id, "mid": "901", "return": "pos1"
    })
    assert "Cannot remove items" in r_idor_del.text

    # Pharmacist cannot record Supplier return
    p_ret = ph.get(base_url + "/returns.php")
    r_sup_ret = ph.post(base_url + "/returns.php", data={
        "csrf_token": extract_csrf(p_ret.text), "return_type": "Supplier", "med_id": "101", "return_qty": "1",
        "refund_amount": "10", "reason": "test", "add_return": "1"
    })
    assert "Only Administrators" in r_sup_ret.text

    # Pharmacist SQLi fuzzing in Inventory Lookup & Customer Directory
    for sqli in ["' OR '1'='1", "x%' UNION SELECT 1,2,3,4,5,6-- -"]:
        ri = ph.post(base_url + "/pharm-inventory.php", data={"valuetosearch": sqli, "search": "1"})
        assert ri.status_code == 200 and "Fatal error" not in ri.text
        rc = ph.post(base_url + "/pharm-customer-view.php", data={"valuetosearch": sqli, "search": "1"})
        assert rc.status_code == 200 and "Fatal error" not in rc.text

    # Pharmacist creates & finalizes own sale
    p_ph = ph.get(base_url + "/pharm-pos1.php?new=1")
    ph.post(base_url + "/pharm-pos1.php", data={"csrf_token": extract_csrf(p_ph.text), "cid": "402", "custadd": "1"})
    ph_sid = sql_scalar("SELECT MAX(sale_id) FROM sales")
    p_ph = ph.get(base_url + f"/pharm-pos1.php?sid={ph_sid}")
    ph.post(base_url + f"/pharm-pos1.php?sid={ph_sid}", data={
        "csrf_token": extract_csrf(p_ph.text), "sid": ph_sid, "medid": "101", "med": "101", "mcqty": "2", "add": "1"
    })
    p_ph2 = ph.get(base_url + f"/pharm-pos2.php?sid={ph_sid}")
    assert "Complete Order &amp; Award Points" in p_ph2.text
    r_ph_fin = ph.post(base_url + f"/pharm-pos2.php?sid={ph_sid}", data={
        "csrf_token": extract_csrf(p_ph2.text), "redeem_points": "0", "custadd": "1"
    })
    assert "finalized!" in r_ph_fin.text

    # ------------------------------------------------------------------
    # 6. Audit Trail, Password Policy, Temp Password Reset, Session Timeout & Admin 2FA
    # ------------------------------------------------------------------
    print("[6/6] Testing audit trail, password policy, temp reset, session timeout & 2FA...")

    # Trigger medicine price update to verify medicine_update + price_change audit rows
    p_upd = admin.get(base_url + "/inventory-update.php?id=905")
    admin.post(base_url + "/inventory-update.php?id=905", data={
        "csrf_token": extract_csrf(p_upd.text),
        "medid": "905", "medname": "GST5 Med", "barcode": "8909990009059", "cat": "Tablet",
        "qty": "49", "sp": "106.00", "mrp": "106.00", "hsn_code": "30049005", "gst_percent": "5",
        "loc": "Rack G-1", "min_stock": "10", "reorder_qty": "25",
        "composition": "Test 5%", "contraindications": "", "update": "1",
    })

    # Verify audit_log rows were created across core actions
    for expected_action in ["login_success", "login_failed", "logout", "medicine_create", "medicine_update", "price_change", "pos_finalize", "settings_update", "po_status_change", "employee_create"]:
        cnt = int(sql_scalar(f"SELECT COUNT(*) FROM audit_log WHERE action = '{expected_action}'"))
        assert cnt >= 1, f"Expected at least 1 audit_log row for action '{expected_action}', found {cnt}!"

    # Admin can open audit-log.php, filter, and export CSV
    r_aud = admin.get(base_url + "/audit-log.php?action=price_change")
    assert r_aud.status_code == 200 and "price_change" in r_aud.text and "View Diff" in r_aud.text
    r_aud_csv = admin.get(base_url + "/audit-log.php?export=csv&action=price_change")
    assert r_aud_csv.status_code == 200 and "text/csv" in r_aud_csv.headers.get("Content-Type", "")
    assert "price_change" in r_aud_csv.text

    # Password policy enforcement on change-password.php (Pharmacist temppharm)
    p_cp = temp_ph.get(base_url + "/change-password.php")
    assert p_cp.status_code == 200
    for weak_pwd, expected_err in [
        ("Ab1", "at least 8 characters"),
        ("lowercase123", "uppercase"),
        ("UPPERCASE123", "lowercase"),
        ("NoDigitsHere", "digit"),
    ]:
        r_weak = temp_ph.post(base_url + "/change-password.php", data={
            "csrf_token": extract_csrf(p_cp.text),
            "current_password": "legacyPass1",
            "new_password": weak_pwd,
            "confirm_password": weak_pwd,
            "change_password": "1",
        })
        assert expected_err in r_weak.text, f"Weak password '{weak_pwd}' was not rejected with '{expected_err}'!"
        p_cp = r_weak

    # Valid strong password succeeds
    r_strong = temp_ph.post(base_url + "/change-password.php", data={
        "csrf_token": extract_csrf(p_cp.text),
        "current_password": "legacyPass1",
        "new_password": "StrongPass99",
        "confirm_password": "StrongPass99",
        "change_password": "1",
    })
    assert "updated successfully" in r_strong.text
    assert int(sql_scalar("SELECT COUNT(*) FROM audit_log WHERE action = 'password_change' AND user_id = 99")) >= 1

    # Admin one-time temporary password reset forces change on next login
    p_ev = admin.get(base_url + "/employee-view.php")
    r_rst = admin.post(base_url + "/employee-view.php", data={
        "csrf_token": extract_csrf(p_ev.text),
        "emp_id": "99",
        "reset_temp_password": "1",
    })
    assert "One-Time Temporary Password Issued" in r_rst.text
    m_tmp = re.search(r"<code>temppharm</code>\):\s*<code[^>]*>([^<]+)</code>", r_rst.text)
    assert m_tmp, "Could not extract one-time temporary password from banner!"
    temp_pwd_val = m_tmp.group(1).strip()

    forced_ph = requests.Session()
    p_fl = forced_ph.get(base_url + "/mainpage1.php")
    r_fl = forced_ph.post(base_url + "/mainpage1.php", data={
        "csrf_token": extract_csrf(p_fl.text),
        "uname": "temppharm",
        "pwd": temp_pwd_val,
        "submit": "1",
    })
    assert "Temporary Password Active" in r_fl.text, "Temp password login did not force change-password.php!"
    # Trying to bypass to dashboard must redirect back to change-password.php
    r_bypass = forced_ph.get(base_url + "/pharmmainpage.php", allow_redirects=False)
    assert r_bypass.status_code in (302, 303) and "change-password.php" in r_bypass.headers.get("Location", "")
    # Changing to a new strong password unlocks access
    r_unlock = forced_ph.post(base_url + "/change-password.php", data={
        "csrf_token": extract_csrf(r_fl.text),
        "current_password": temp_pwd_val,
        "new_password": "UnlockedPass2026",
        "confirm_password": "UnlockedPass2026",
        "change_password": "1",
    })
    assert "Pharmacist Dashboard" in r_unlock.text

    # Session timeout configuration, keepalive ping, and single-active-session enforcement
    p_set2 = admin.get(base_url + "/settings.php")
    r_set2 = admin.post(base_url + "/settings.php", data={
        "csrf_token": extract_csrf(p_set2.text),
        "pharmacy_name": "Pharmacia Care Center",
        "pharmacy_address": "101 Health Ave, Mangalore",
        "pharmacy_phone": "+91 90000 11111",
        "gstin": "29AABCP1234F1Z5",
        "dl_no_20": "KA-20-99001",
        "dl_no_21": "KA-21-99002",
        "invoice_footer": "Thank you for visiting Pharmacia Care Center!",
        "currency_symbol": "₹",
        "low_stock_threshold": "40",
        "expiry_alert_days": "120",
        "session_timeout_minutes": "15",
        "single_active_session": "1",
        "save_settings": "1",
    })
    assert 'data-session-timeout="900"' in r_set2.text
    r_ka = admin.post(base_url + "/session-keepalive.php", data={"csrf_token": extract_csrf(r_set2.text)})
    assert r_ka.status_code == 200 and r_ka.json().get("timeout_seconds") == 900
    r_ka_anon = anon.post(base_url + "/session-keepalive.php", data={"csrf_token": "x"})
    assert r_ka_anon.status_code == 401

    # Single active session: second login as temppharm revokes forced_ph
    second_ph = requests.Session()
    p_s2 = second_ph.get(base_url + "/mainpage1.php")
    r_s2 = second_ph.post(base_url + "/mainpage1.php", data={
        "csrf_token": extract_csrf(p_s2.text),
        "uname": "temppharm",
        "pwd": "UnlockedPass2026",
        "submit": "1",
    })
    assert "Pharmacist Dashboard" in r_s2.text
    r_kicked = forced_ph.get(base_url + "/pharmmainpage.php", allow_redirects=False)
    assert r_kicked.status_code in (302, 303) and "mainpage1.php" in r_kicked.headers.get("Location", ""), "Single-active-session did not revoke prior session!"

    # Restore default timeout=20, single_active_session=0
    p_set3 = admin.get(base_url + "/settings.php")
    admin.post(base_url + "/settings.php", data={
        "csrf_token": extract_csrf(p_set3.text),
        "pharmacy_name": "Pharmacia Care Center",
        "pharmacy_address": "101 Health Ave, Mangalore",
        "pharmacy_phone": "+91 90000 11111",
        "gstin": "29AABCP1234F1Z5",
        "dl_no_20": "KA-20-99001",
        "dl_no_21": "KA-21-99002",
        "invoice_footer": "Thank you for visiting Pharmacia Care Center!",
        "currency_symbol": "₹",
        "low_stock_threshold": "40",
        "expiry_alert_days": "120",
        "session_timeout_minutes": "20",
        "save_settings": "1",
    })

    # Admin TOTP 2FA (RFC 6238): setup, wrong code fails, valid code & backup code succeed, disable
    p_2fa = admin.get(base_url + "/security-2fa.php")
    assert p_2fa.status_code == 200 and "otpauth://totp/" in p_2fa.text
    m_sec = re.search(r'data-totp-secret="([A-Z2-7]+)"', p_2fa.text)
    assert m_sec, "TOTP secret not rendered on security-2fa.php"
    totp_secret = m_sec.group(1)

    # Wrong code during setup must fail
    wrong_setup = "000000" if totp_rfc6238(totp_secret) != "000000" else "999999"
    r_2fa_bad = admin.post(base_url + "/security-2fa.php", data={
        "csrf_token": extract_csrf(p_2fa.text),
        "totp_code": wrong_setup,
        "current_password": "admin123",
        "enable_2fa": "1",
    })
    assert "Invalid 6-digit verification code" in r_2fa_bad.text

    # Valid RFC 6238 code enables 2FA and returns 8 backup codes
    r_2fa_ok = admin.post(base_url + "/security-2fa.php", data={
        "csrf_token": extract_csrf(r_2fa_bad.text),
        "totp_code": totp_rfc6238(totp_secret),
        "current_password": "admin123",
        "enable_2fa": "1",
    })
    assert "Save Your 8 Single-Use Backup Codes" in r_2fa_ok.text
    backup_codes = re.findall(r'class="backup-code-chip">([A-Z0-9]{4}-[A-Z0-9]{4})</code>', r_2fa_ok.text)
    assert len(backup_codes) == 8, f"Expected 8 backup codes, got {len(backup_codes)}"

    # Fresh Admin login with 2FA enabled
    admin2fa = requests.Session()
    p_a1 = admin2fa.get(base_url + "/mainpage.php")
    r_a1 = admin2fa.post(base_url + "/mainpage.php", data={
        "csrf_token": extract_csrf(p_a1.text),
        "uname": "admin",
        "pwd": "admin123",
        "submit": "1",
    })
    assert "Two-Factor Verification" in r_a1.text
    # Cannot access dashboard before passing 2FA
    r_pre2fa = admin2fa.get(base_url + "/adminmainpage.php", allow_redirects=False)
    assert r_pre2fa.status_code in (302, 303), "Admin bypassed 2FA verification!"

    # Wrong 2FA code MUST fail
    wrong_login = "000000" if totp_rfc6238(totp_secret) != "000000" else "999999"
    r_2fa_fail = admin2fa.post(base_url + "/mainpage.php", data={
        "csrf_token": extract_csrf(r_a1.text),
        "totp_code": wrong_login,
        "verify_2fa": "1",
    })
    assert "Invalid verification code" in r_2fa_fail.text
    r_still_blocked = admin2fa.get(base_url + "/adminmainpage.php", allow_redirects=False)
    assert r_still_blocked.status_code in (302, 303), "Wrong 2FA code granted access!"

    # Valid TOTP code grants access
    r_2fa_pass = admin2fa.post(base_url + "/mainpage.php", data={
        "csrf_token": extract_csrf(r_2fa_fail.text),
        "totp_code": totp_rfc6238(totp_secret),
        "verify_2fa": "1",
    })
    assert "Admin Dashboard" in r_2fa_pass.text

    # Backup code login consumes 1 code (leaving 7/8)
    admin_bk = requests.Session()
    p_bk1 = admin_bk.get(base_url + "/mainpage.php")
    r_bk1 = admin_bk.post(base_url + "/mainpage.php", data={
        "csrf_token": extract_csrf(p_bk1.text),
        "uname": "admin",
        "pwd": "admin123",
        "submit": "1",
    })
    r_bk2 = admin_bk.post(base_url + "/mainpage.php", data={
        "csrf_token": extract_csrf(r_bk1.text),
        "totp_code": backup_codes[0],
        "verify_2fa": "1",
    })
    assert "Admin Dashboard" in r_bk2.text
    p_2fa_status = admin_bk.get(base_url + "/security-2fa.php")
    assert "7 / 8 backup codes left" in p_2fa_status.text

    # Disable 2FA cleanly so demo account remains password-only
    r_dis = admin_bk.post(base_url + "/security-2fa.php", data={
        "csrf_token": extract_csrf(p_2fa_status.text),
        "totp_code": totp_rfc6238(totp_secret),
        "current_password": "admin123",
        "disable_2fa": "1",
    })
    assert "disabled" in r_dis.text.lower()

    # ------------------------------------------------------------------
    # 7. Controlled-Drug Compliance (Schedules, Rx Block, H1 Register & Reconciliation)
    # ------------------------------------------------------------------
    print("[7/7] Testing controlled-drug schedules, Rx block, H1 register & daily reconciliation...")

    # Add an H1 scheduled drug WITHOUT ticking requires_rx -> must auto-enable requires_rx = 1
    p_cadd = admin.get(base_url + "/inventory-add.php")
    r_cadd = admin.post(base_url + "/inventory-add.php", data={
        "csrf_token": extract_csrf(p_cadd.text),
        "medid": "920", "medname": "Cefixime 200mg H1", "barcode": "8909990009202", "cat": "Tablet",
        "qty": "0", "sp": "112.00", "mrp": "112.00", "hsn_code": "30042099", "gst_percent": "12",
        "drug_schedule": "H1", "loc": "Vault H1-1", "min_stock": "10", "reorder_qty": "30",
        "composition": "Cefixime 200mg", "contraindications": "Cephalosporin allergy", "add": "1",
    })
    assert r_cadd.status_code == 200 and "Cefixime 200mg H1" in r_cadd.text
    assert sql_scalar("SELECT CONCAT(drug_schedule, '|', requires_rx) FROM meds WHERE med_id = 920") == "H1|1"

    # Add a batch of 20 units so batch stock == system stock (20)
    p_cb = admin.get(base_url + "/batches.php")
    admin.post(base_url + "/batches.php", data={
        "csrf_token": extract_csrf(p_cb.text), "med_id": "920", "sup_id": "201",
        "batch_no": "BCH-920-H1", "mfg_date": "2026-01-01", "exp_date": "2028-12-31",
        "batch_qty": "20", "unit_cost": "70.00", "add_batch": "1",
    })
    assert sql_scalar("SELECT med_qty FROM meds WHERE med_id = 920") == "20"

    # Attempt selling scheduled H1 drug WITHOUT verified Rx -> MUST BE BLOCKED!
    p_cp1 = admin.get(base_url + "/pos1.php?new=1")
    admin.post(base_url + "/pos1.php", data={"csrf_token": extract_csrf(p_cp1.text), "cid": "401", "custadd": "1"})
    ctrl_sid = sql_scalar("SELECT MAX(sale_id) FROM sales")
    p_cp1 = admin.get(base_url + f"/pos1.php?sid={ctrl_sid}")
    r_cart_h1 = admin.post(base_url + f"/pos1.php?sid={ctrl_sid}", data={
        "csrf_token": extract_csrf(p_cp1.text), "sid": ctrl_sid,
        "medid": "920", "med": "920", "mcqty": "2", "add": "1",
    })
    assert "Compliance Block" in r_cart_h1.text and "H1" in r_cart_h1.text

    p_cp2 = admin.get(base_url + f"/pos2.php?sid={ctrl_sid}")
    r_no_rx = admin.post(base_url + f"/pos2.php?sid={ctrl_sid}", data={
        "csrf_token": extract_csrf(p_cp2.text), "redeem_points": "0", "custadd": "1",
    })
    assert "requires a Verified prescription" in r_no_rx.text, "Scheduled H1 drug checkout was NOT blocked without verified Rx!"
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {ctrl_sid}") == "Draft"

    # Upload & Verify a prescription for Customer 401 with doctor_reg_no
    p_rx = admin.get(base_url + "/prescriptions.php")
    admin.post(base_url + "/prescriptions.php", data={
        "csrf_token": extract_csrf(p_rx.text), "c_id": "401",
        "doctor_name": "Dr. Arvind Kini", "doctor_reg_no": "KMC-77441",
        "rx_date": today_iso, "notes": "Cefixime 200mg BD x 5 days", "add_rx": "1",
    })
    new_rx_id = sql_scalar("SELECT MAX(rx_id) FROM prescriptions")
    p_rx = admin.get(base_url + "/prescriptions.php")
    admin.post(base_url + "/prescriptions.php", data={
        "csrf_token": extract_csrf(p_rx.text), "rx_id": new_rx_id, "rx_action": "Verified",
    })

    # With Verified Rx linked, missing H1 patient address / doctor reg no -> MUST BE BLOCKED!
    p_cp2 = admin.get(base_url + f"/pos2.php?sid={ctrl_sid}")
    r_missing_h1 = admin.post(base_url + f"/pos2.php?sid={ctrl_sid}", data={
        "csrf_token": extract_csrf(p_cp2.text),
        "rx_id": new_rx_id,
        "ctrl_patient_name": "Kavya Nair",
        "ctrl_patient_age": "29",
        "ctrl_patient_address": "",
        "ctrl_doctor_name": "Dr. Arvind Kini",
        "ctrl_doctor_reg_no": "",
        "redeem_points": "0",
        "custadd": "1",
    })
    assert "Schedule H1/X/NDPS dispensing requires" in r_missing_h1.text
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {ctrl_sid}") == "Draft"

    # Complete checkout with Verified Rx + full statutory H1 register details -> SUCCEEDS & logs register row!
    r_ctrl_ok = admin.post(base_url + f"/pos2.php?sid={ctrl_sid}", data={
        "csrf_token": extract_csrf(r_missing_h1.text),
        "rx_id": new_rx_id,
        "ctrl_patient_name": "Kavya Nair",
        "ctrl_patient_age": "29",
        "ctrl_patient_address": "12 Temple Road, Puttur",
        "ctrl_doctor_name": "Dr. Arvind Kini",
        "ctrl_doctor_reg_no": "KMC-77441",
        "redeem_points": "0",
        "custadd": "1",
    })
    assert "finalized!" in r_ctrl_ok.text
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {ctrl_sid}") == "Finalized"
    assert sql_scalar(f"SELECT CONCAT(med_id,'|',drug_schedule,'|',qty_dispensed,'|',doctor_reg_no,'|',balance_after) FROM controlled_register WHERE sale_id = {ctrl_sid}") == "920|H1|2|KMC-77441|18"

    # Both Admin and Pharmacist can read statutory h1-register.php & CSV export
    r_h1_adm = admin.get(base_url + f"/h1-register.php?start={today_iso}&end={today_iso}")
    assert r_h1_adm.status_code == 200 and "KMC-77441" in r_h1_adm.text and "Cefixime 200mg H1" in r_h1_adm.text
    r_h1_ph = ph.get(base_url + f"/h1-register.php?start={today_iso}&end={today_iso}")
    assert r_h1_ph.status_code == 200 and "KMC-77441" in r_h1_ph.text
    r_h1_csv = admin.get(base_url + f"/h1-register.php?export=csv&start={today_iso}&end={today_iso}")
    assert r_h1_csv.status_code == 200 and "text/csv" in r_h1_csv.headers.get("Content-Type", "") and "KMC-77441" in r_h1_csv.text

    # Daily reconciliation shows Matched first, then highlights Mismatch when system stock diverges
    r_rec_ok = admin.get(base_url + f"/controlled-reconciliation.php?date={today_iso}")
    assert r_rec_ok.status_code == 200 and "Cefixime 200mg H1" in r_rec_ok.text
    sql_scalar("UPDATE meds SET med_qty = med_qty - 2 WHERE med_id = 920")
    r_rec_mis = admin.get(base_url + f"/controlled-reconciliation.php?date={today_iso}")
    assert "recon-mismatch-row" in r_rec_mis.text and "Mismatch (-2)" in r_rec_mis.text
    sql_scalar("UPDATE meds SET med_qty = med_qty + 2 WHERE med_id = 920")

    # ------------------------------------------------------------------
    # 8. Doctor & Patient Clinical Profiles, Allergy Blocking/Override,
    #    Patient Medication History + Repeat Purchase & Doctor Sales Report
    # ------------------------------------------------------------------
    print("[8/8] Testing doctors directory, clinical profiles, allergy override audit, patient history & doctor report...")

    # Admin adds a new Doctor with 5% referral commission
    p_dadd = admin.get(base_url + "/doctor-add.php")
    assert p_dadd.status_code == 200
    r_dadd = admin.post(base_url + "/doctor-add.php", data={
        "csrf_token": extract_csrf(p_dadd.text),
        "name": "Dr. Meenakshi Rao",
        "registration_no": "KMC-88123",
        "specialization": "Internal Medicine",
        "phone": "+91 98450 88123",
        "clinic": "Rao Polyclinic",
        "commission_percent": "5.00",
        "add": "1",
    })
    assert "added to directory" in r_dadd.text and "Dr. Meenakshi Rao" in r_dadd.text
    new_doc_id = sql_scalar("SELECT doctor_id FROM doctors WHERE registration_no = 'KMC-88123'")
    assert new_doc_id.isdigit()

    # Prescriptions form displays searchable doctor dropdown containing Dr. Meenakshi Rao
    p_rx_doc = admin.get(base_url + "/prescriptions.php")
    assert "Dr. Meenakshi Rao" in p_rx_doc.text and "KMC-88123" in p_rx_doc.text

    # Upload & Verify a prescription for Customer 401 (Kavya Nair — Severe Amoxicillin allergy) linked to Dr. Meenakshi Rao
    admin.post(base_url + "/prescriptions.php", data={
        "csrf_token": extract_csrf(p_rx_doc.text),
        "c_id": "401",
        "doctor_id": new_doc_id,
        "doctor_name": "Dr. Meenakshi Rao",
        "doctor_reg_no": "KMC-88123",
        "rx_date": today_iso,
        "notes": "Supervised Amoxicillin desensitization test",
        "add_rx": "1",
    })
    doc_rx_id = sql_scalar("SELECT MAX(rx_id) FROM prescriptions")
    p_rx_doc = admin.get(base_url + "/prescriptions.php")
    admin.post(base_url + "/prescriptions.php", data={
        "csrf_token": extract_csrf(p_rx_doc.text),
        "rx_id": doc_rx_id,
        "rx_action": "Verified",
    })

    # Start POS order for Customer 401 linked to doc_rx_id and add Med 102 (Amoxicillin 250mg — matches Kavya's Severe Amoxicillin allergy!)
    p_al1 = admin.get(base_url + "/pos1.php?new=1")
    admin.post(base_url + "/pos1.php", data={
        "csrf_token": extract_csrf(p_al1.text),
        "cid": "401",
        "rx_id": doc_rx_id,
        "custadd": "1",
    })
    allergy_sid = sql_scalar("SELECT MAX(sale_id) FROM sales")
    p_al1 = admin.get(base_url + f"/pos1.php?sid={allergy_sid}")
    r_al_cart = admin.post(base_url + f"/pos1.php?sid={allergy_sid}", data={
        "csrf_token": extract_csrf(p_al1.text),
        "sid": allergy_sid,
        "medid": "102",
        "med": "102",
        "mcqty": "1",
        "add": "1",
    })
    assert "Allergy Alert" in r_al_cart.text and "allergy-warning-dialog" in r_al_cart.text, "Allergy warning modal did not trigger in POS!"

    # Attempt checkout WITHOUT allergy override reason -> MUST BE BLOCKED!
    p_al2 = admin.get(base_url + f"/pos2.php?sid={allergy_sid}")
    assert "allergy-override-dialog" in p_al2.text
    r_al_blk = admin.post(base_url + f"/pos2.php?sid={allergy_sid}", data={
        "csrf_token": extract_csrf(p_al2.text),
        "redeem_points": "0",
        "custadd": "1",
    })
    assert "Patient allergy conflict detected" in r_al_blk.text, "Checkout without allergy override reason was NOT blocked!"
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {allergy_sid}") == "Draft"

    # Finalize WITH explicit allergy override confirmation + reason -> SUCCEEDS & logs audit_log!
    override_reason = "Physician approved supervised desensitization dose"
    r_al_ok = admin.post(base_url + f"/pos2.php?sid={allergy_sid}", data={
        "csrf_token": extract_csrf(r_al_blk.text),
        "redeem_points": "0",
        "allergy_override_confirmed": "1",
        "allergy_override_reason": override_reason,
        "custadd": "1",
    })
    assert "finalized!" in r_al_ok.text
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {allergy_sid}") == "Finalized"
    override_audit_cnt = int(sql_scalar(
        f"SELECT COUNT(*) FROM audit_log WHERE action = 'allergy_override' AND entity_id = '{allergy_sid}' AND new_value LIKE '%desensitization%'"
    ))
    assert override_audit_cnt == 1, f"Expected 1 allergy_override audit row for sale {allergy_sid}, got {override_audit_cnt}"

    # Patient Medication History displays clinical profile, allergies & Repeat Last Purchase loads cart into POS
    r_hist = admin.get(base_url + "/patient-history.php?cid=401")
    assert r_hist.status_code == 200 and "Kavya Nair" in r_hist.text and "O+" in r_hist.text and "Amoxicillin" in r_hist.text
    r_repeat = admin.post(base_url + "/patient-history.php?cid=401", data={
        "csrf_token": extract_csrf(r_hist.text),
        "cid": "401",
        "repeat_last_purchase": "1",
    })
    assert "Loaded" in r_repeat.text and "new POS Order #" in r_repeat.text
    repeat_sid = sql_scalar("SELECT MAX(sale_id) FROM sales")
    assert int(repeat_sid) > int(allergy_sid)
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {repeat_sid}") == "Draft"
    assert int(sql_scalar(f"SELECT COUNT(*) FROM sales_items WHERE sale_id = {repeat_sid}")) >= 1

    # Doctor-wise sales report shows Dr. Meenakshi Rao, linked invoice & formula-safe CSV export
    r_doc_rep = admin.get(base_url + f"/doctor-report.php?start={today_iso}&end={today_iso}")
    assert r_doc_rep.status_code == 200 and "Dr. Meenakshi Rao" in r_doc_rep.text and f"#{allergy_sid}" in r_doc_rep.text
    r_doc_csv = admin.get(base_url + f"/doctor-report.php?export=csv&start={today_iso}&end={today_iso}")
    assert r_doc_csv.status_code == 200 and "text/csv" in r_doc_csv.headers.get("Content-Type", "") and "Dr. Meenakshi Rao" in r_doc_csv.text

    # Pharmacist cannot POST to doctor-delete.php (RBAC)
    r_ph_del_doc = ph.post(base_url + "/doctor-delete.php", data={"id": new_doc_id}, allow_redirects=False)
    assert r_ph_del_doc.status_code in (302, 303), "Pharmacist was able to POST to doctor-delete.php!"
    assert sql_scalar(f"SELECT COUNT(*) FROM doctors WHERE doctor_id = {new_doc_id}") == "1"

    # ------------------------------------------------------------------
    # 9. In-App Notification Center, Scheduled CLI Cron Alerts, Deduplication,
    #    Web Block on Cron, Preferences, Dashboard Alerts Widget & Email Settings
    # ------------------------------------------------------------------
    print("[9/9] Testing notification center, CLI daily_alerts deduplication, cron web block & preferences...")

    # Web access to cron/daily_alerts.php must be 403 even for authenticated Admin
    r_cron_web = admin.get(base_url + "/cron/daily_alerts.php", allow_redirects=False)
    assert r_cron_web.status_code == 403, f"Authenticated Admin accessed /cron/daily_alerts.php ({r_cron_web.status_code})!"

    # Seed conditions so all daily alert categories trigger cleanly
    sql_scalar(
        "INSERT INTO purchase_orders (sup_id, order_date, expected_date, status, total_cost, notes, created_by) "
        "VALUES (201, DATE_SUB(CURDATE(), INTERVAL 10 DAY), DATE_SUB(CURDATE(), INTERVAL 3 DAY), 'Ordered', 500.00, 'Overdue PO test', 'admin')"
    )
    sql_scalar(
        "INSERT INTO med_batches (med_id, sup_id, batch_no, mfg_date, exp_date, batch_qty, unit_cost) "
        "VALUES (101, 201, 'BCH-TEST-EXPIRED', DATE_SUB(CURDATE(), INTERVAL 400 DAY), DATE_SUB(CURDATE(), INTERVAL 10 DAY), 5, 10.00)"
    )
    sql_scalar(
        "INSERT INTO med_batches (med_id, sup_id, batch_no, mfg_date, exp_date, batch_qty, unit_cost) "
        "VALUES (101, 201, 'BCH-TEST-NEAR20', DATE_SUB(CURDATE(), INTERVAL 300 DAY), DATE_ADD(CURDATE(), INTERVAL 20 DAY), 8, 10.00)"
    )
    sql_scalar(
        "INSERT INTO prescriptions (c_id, doctor_name, rx_date, notes, status, created_at) "
        "VALUES (403, 'Dr. Delayed', DATE_SUB(CURDATE(), INTERVAL 2 DAY), 'Pending > 24h test', 'Pending', DATE_SUB(NOW(), INTERVAL 36 HOUR))"
    )

    # 1st CLI cron run creates deduplicated notifications
    cron_cmd = [php_exe, str(ROOT / "cron" / "daily_alerts.php"), "--no-email", "--json"]
    res_cron1 = subprocess.run(cron_cmd, cwd=str(ROOT), capture_output=True, text=True)
    assert res_cron1.returncode == 0, f"cron/daily_alerts.php failed: {res_cron1.stdout}\n{res_cron1.stderr}"
    cron1_data = json.loads(res_cron1.stdout)
    assert cron1_data["created"] > 0, f"Expected cron run 1 to create notifications: {cron1_data}"
    for req_type in ("low_stock", "near_expiry", "expired_stock", "po_overdue", "rx_pending"):
        assert cron1_data["by_type"].get(req_type, 0) >= 1, f"Missing expected alert type '{req_type}': {cron1_data}"

    notif_count_after_1 = int(sql_scalar("SELECT COUNT(*) FROM notifications"))

    # 2nd CLI cron run on the same day MUST create 0 duplicates!
    res_cron2 = subprocess.run(cron_cmd, cwd=str(ROOT), capture_output=True, text=True)
    assert res_cron2.returncode == 0, f"cron/daily_alerts.php 2nd run failed: {res_cron2.stdout}\n{res_cron2.stderr}"
    cron2_data = json.loads(res_cron2.stdout)
    assert cron2_data["created"] == 0, f"Duplicate notifications created on 2nd run! {cron2_data}"
    assert cron2_data["skipped_duplicate"] > 0, f"Expected skipped_duplicate > 0 on 2nd run: {cron2_data}"
    assert int(sql_scalar("SELECT COUNT(*) FROM notifications")) == notif_count_after_1

    # Notifications JSON API (Admin vs Pharmacist RBAC & IDOR isolation)
    r_adm_api = admin.get(base_url + "/notifications-api.php")
    assert r_adm_api.status_code == 200
    adm_api = r_adm_api.json()
    assert adm_api["ok"] is True and adm_api["unread_count"] > 0
    po_notifs = [n for n in adm_api["notifications"] if n["type"] == "po_overdue"]
    assert len(po_notifs) >= 1, "Admin did not receive po_overdue notification"
    admin_po_notif_id = po_notifs[0]["id"]

    r_ph_api = ph.get(base_url + "/notifications-api.php")
    assert r_ph_api.status_code == 200
    ph_api = r_ph_api.json()
    assert all(n["type"] != "po_overdue" for n in ph_api["notifications"]), "Pharmacist saw Admin-only po_overdue alert!"

    # Pharmacist cannot mark Admin-only notification as read (IDOR check)
    p_ph_dash = ph.get(base_url + "/pharmmainpage.php")
    assert "notif-bell-btn" in p_ph_dash.text and 'aria-label="Alerts widget"' in p_ph_dash.text
    r_ph_idor = ph.post(base_url + "/notifications-api.php", data={
        "csrf_token": extract_csrf(p_ph_dash.text),
        "action": "mark_read",
        "id": str(admin_po_notif_id),
    })
    assert r_ph_idor.status_code == 200 and r_ph_idor.json().get("updated") is False, "Pharmacist marked Admin-only notification read!"

    # Admin marks single notification read, then marks all read
    p_adm_dash = admin.get(base_url + "/adminmainpage.php")
    assert "notif-bell-btn" in p_adm_dash.text and 'aria-label="Alerts widget"' in p_adm_dash.text
    adm_csrf_dash = extract_csrf(p_adm_dash.text)
    unread_before = adm_api["unread_count"]
    r_mr1 = admin.post(base_url + "/notifications-api.php", data={
        "csrf_token": adm_csrf_dash,
        "action": "mark_read",
        "id": str(admin_po_notif_id),
    })
    assert r_mr1.status_code == 200 and r_mr1.json()["updated"] is True
    assert r_mr1.json()["unread_count"] == unread_before - 1

    r_mr_all = admin.post(base_url + "/notifications-api.php", data={
        "csrf_token": adm_csrf_dash,
        "action": "mark_all_read",
    })
    assert r_mr_all.status_code == 200 and r_mr_all.json()["unread_count"] == 0

    # Notification preferences page (Admin & Pharmacist)
    p_pref = admin.get(base_url + "/notification-preferences.php")
    assert p_pref.status_code == 200 and "Notification Delivery Preferences" in p_pref.text
    r_pref_save = admin.post(base_url + "/notification-preferences.php", data={
        "csrf_token": extract_csrf(p_pref.text),
        "in_app[low_stock]": "1",
        "in_app[near_expiry]": "1",
        "in_app[expired_stock]": "1",
        "in_app[po_overdue]": "1",
        "in_app[rx_pending]": "1",
        "email[low_stock]": "1",
        "email[expired_stock]": "1",
        "save_preferences": "1",
    })
    assert "Notification preferences saved" in r_pref_save.text
    assert sql_scalar("SELECT in_app_enabled FROM notification_preferences WHERE user_role='admin' AND alert_type='refill_due' LIMIT 1") == "0"
    assert sql_scalar("SELECT email_enabled FROM notification_preferences WHERE user_role='admin' AND alert_type='po_overdue' LIMIT 1") == "0"

    p_ph_pref = ph.get(base_url + "/notification-preferences.php")
    assert p_ph_pref.status_code == 200 and "po_overdue" not in p_ph_pref.text

    # Settings page renders Email/SMTP configuration + Send Test Email validation
    p_set_mail = admin.get(base_url + "/settings.php")
    assert "Send Test Email" in p_set_mail.text and "smtp_host" in p_set_mail.text
    r_bad_test_mail = admin.post(base_url + "/settings.php", data={
        "csrf_token": extract_csrf(p_set_mail.text),
        "test_email_to": "not-an-email",
        "send_test_email": "1",
    })
    assert "valid recipient email" in r_bad_test_mail.text

    # ------------------------------------------------------------------
    # 10. Insights & Analytics (Pure-SVG Charts, ABC, Dead Stock, Forecasting,
    #     Monthly P&L, Date Presets on All Reports & Pharmacist Performance View)
    # ------------------------------------------------------------------
    print("[10/10] Testing Insights analytics math, forecasting, date presets & Pharmacist My Performance...")

    # Admin Insights page loads with all pure-SVG chart containers, inventory analytics & P&L
    r_ins = admin.get(base_url + f"/insights.php?start={today_iso}&end={today_iso}")
    assert r_ins.status_code == 200
    for expected_id in [
        "assets/js/charts.js", "chart-sales-trend", "chart-top-selling", "chart-top-profit",
        "chart-category-donut", "chart-payment-donut", "chart-customer-donut", "chart-hour-heatmap",
        "ABC Inventory Revenue Analysis", "Demand Forecasting", "Monthly Profit &amp; Loss Summary",
        "Dead / Slow-Moving Stock", 'data-date-preset="today"', 'data-date-preset="7d"',
        'data-date-preset="30d"', 'data-date-preset="fy"',
    ]:
        assert expected_id in r_ins.text, f"Missing '{expected_id}' on insights.php!"

    # Monthly P&L CSV export
    r_pnl_csv = admin.get(base_url + f"/insights.php?export=pnl_csv&start={today_iso}&end={today_iso}")
    assert r_pnl_csv.status_code == 200 and "text/csv" in r_pnl_csv.headers.get("Content-Type", "")
    assert "Gross Profit" in r_pnl_csv.text and "COGS (Batch Cost)" in r_pnl_csv.text

    # Verify analytics SQL math directly against DB via PHP CLI
    analytics_cli = (
        "require 'config.php'; require 'includes/analytics_helpers.php'; "
        "$fy1 = get_date_range_presets('2026-02-15')[3]['start']; "
        "$fy2 = get_date_range_presets('2026-06-15')[3]['start']; "
        "if ($fy1 !== '2025-04-01' || $fy2 !== '2026-04-01') exit(21); "
        "$start = date('Y-m-d', strtotime('-30 days')); $end = date('Y-m-d'); "
        "$pnl = analytics_compute_monthly_pnl($conn, $start, $end); "
        "$dbRev = (float)$conn->query(\"SELECT COALESCE(SUM(total_amt),0) AS r FROM sales WHERE status='Finalized' AND s_date >= '$start' AND s_date <= '$end'\")->fetch_assoc()['r']; "
        "if (abs($pnl['totals']['gross_revenue'] - $dbRev) > 0.02) exit(22); "
        "$abc = analytics_compute_abc_analysis($conn, $start, $end); "
        "$medTotal = (int)$conn->query('SELECT COUNT(*) AS c FROM meds')->fetch_assoc()['c']; "
        "if (($abc['summary']['A']['skus'] + $abc['summary']['B']['skus'] + $abc['summary']['C']['skus']) !== $medTotal) exit(23); "
        "$fc = analytics_compute_demand_forecasts($conn, 14); "
        "if (!isset($fc[101]) || $fc[101]['forecast_14d'] < 1) exit(24); "
        "$ds = analytics_compute_dead_stock($conn, 60); "
        "if (!is_array($ds['items']) || $ds['total_value_locked'] < 0) exit(25); "
        "echo 'ANALYTICS_MATH_OK';"
    )
    res_ana = subprocess.run([php_exe, "-r", analytics_cli], cwd=str(ROOT), capture_output=True, text=True)
    assert res_ana.returncode == 0 and "ANALYTICS_MATH_OK" in res_ana.stdout, f"Analytics math check failed: {res_ana.stdout} {res_ana.stderr}"

    # Reorder suggestions displays integrated "Forecast need for next 14 days" column
    r_reord = admin.get(base_url + "/reorder-suggestions.php")
    assert r_reord.status_code == 200 and "Forecast need for next 14 days" in r_reord.text

    # Date-range presets (Today, 7d, 30d, This FY) present on all report pages
    for rep_path in ["/salesreport.php", "/gstreport.php", "/doctor-report.php", "/h1-register.php", "/audit-log.php", "/insights.php"]:
        r_rep = admin.get(base_url + rep_path)
        assert r_rep.status_code == 200 and 'data-date-preset="fy"' in r_rep.text, f"Missing date presets on {rep_path}"

    # Pharmacist gets limited "My Performance" view (no P&L/COGS/ABC leak) & Admin is redirected from pharmacist-only page
    r_ph_perf = ph.get(base_url + "/pharm-performance.php")
    assert r_ph_perf.status_code == 200 and "My Performance" in r_ph_perf.text and "pharm-chart-trend" in r_ph_perf.text
    assert 'data-date-preset="fy"' in r_ph_perf.text
    assert "COGS" not in r_ph_perf.text and "ABC Inventory" not in r_ph_perf.text
    r_adm_phperf = admin.get(base_url + "/pharm-performance.php", allow_redirects=False)
    assert r_adm_phperf.status_code in (302, 303), "Admin should redirect from pharmacist-only pharm-performance.php"

    # ------------------------------------------------------------------
    # 11. Generic Substitutes (Salts Normalization), Clinical med-view.php,
    #     Cold Chain Badge & Global Ctrl+K Search API (RBAC + SQLi Safety)
    # ------------------------------------------------------------------
    print("[11/11] Testing salt normalization, substitute ordering/savings, med-view.php & Ctrl+K search API...")

    # Add 3 test medicines: expensive same-salt substitute (930), out-of-stock same-salt (931), different-strength Cold Chain (932)
    sub_meds = [
        ("930", "Crocin Advance 500", "50", "22.00", "Paracetamol 500mg", "Room Temp", "Store below 25C"),
        ("931", "Calpol 500 OOS", "0", "12.00", "Paracetamol 500mg", "Room Temp", "Store below 25C"),
        ("932", "Dolo 650 ColdTest", "50", "16.00", "Paracetamol 650mg", "Cold Chain", "Refrigerate 2C-8C"),
    ]
    for mid, mname, mqty, msp, mcomp, mstor, mstcond in sub_meds:
        p_ia = admin.get(base_url + "/inventory-add.php")
        r_ia = admin.post(base_url + "/inventory-add.php", data={
            "csrf_token": extract_csrf(p_ia.text),
            "medid": mid, "medname": mname, "barcode": f"890999000{mid}0", "cat": "Tablet",
            "qty": mqty, "sp": msp, "mrp": msp, "hsn_code": "30049099", "gst_percent": "12",
            "loc": "Rack S-1", "min_stock": "10", "reorder_qty": "50",
            "composition": mcomp, "contraindications": "Hepatic failure",
            "dosage_form": "Film-Coated Tablet", "pack_size": "Strip of 15",
            "manufacturer": "TestLabs Pharma", "storage_category": mstor,
            "storage_conditions": mstcond, "uses": "Fever and mild pain relief",
            "side_effects": "Rare mild nausea", "pregnancy_lactation_notes": "Safe at standard dose",
            "drug_schedule": "OTC", "add": "1",
        })
        assert r_ia.status_code == 200 and mname in r_ia.text

    # Verify normalized med_salts entries were auto-created
    assert int(sql_scalar("SELECT COUNT(*) FROM med_salts WHERE med_id IN (101, 111, 930, 931, 932)")) == 5

    # Substitute query correctness for Med 101 (Paracetamol 500mg, ₹18.50):
    # Must return in-stock same-salt+strength sorted cheapest first: Dolo 500 (₹15.00) -> Crocin Advance 500 (₹22.00)
    # Must EXCLUDE Calpol 500 OOS (qty 0) and Dolo 650 ColdTest (different strength 650mg)
    r_sub_adm = admin.get(base_url + "/substitutes-api.php?med_id=101")
    assert r_sub_adm.status_code == 200
    sub_data = r_sub_adm.json()
    assert sub_data["ok"] is True
    sub_names = [s["med_name"] for s in sub_data["substitutes"]]
    assert sub_names == ["Dolo 500 Tablet", "Crocin Advance 500"], f"Unexpected substitutes ordering/filtering: {sub_names}"
    assert abs(sub_data["substitutes"][0]["savings_amount"] - 3.5) < 0.01
    assert sub_data["substitutes"][0]["margin_pct"] is not None

    # Pharmacist sees substitutes & customer savings, but NOT pharmacy unit_cost/margin_pct
    r_sub_ph = ph.get(base_url + "/substitutes-api.php?med_id=101")
    assert r_sub_ph.status_code == 200
    sub_ph = r_sub_ph.json()
    assert [s["med_name"] for s in sub_ph["substitutes"]] == ["Dolo 500 Tablet", "Crocin Advance 500"]
    assert sub_ph["substitutes"][0]["margin_pct"] is None and sub_ph["substitutes"][0]["unit_cost"] is None

    # Medicine detail page med-view.php renders clinical monograph, Cold Chain badge, batches, interactions & substitutes
    r_mv_cold = admin.get(base_url + "/med-view.php?id=932")
    assert r_mv_cold.status_code == 200
    for txt_chk in ["Cold Chain", "Refrigerate 2C-8C", "Film-Coated Tablet", "Strip of 15", "TestLabs Pharma", "Fever and mild pain relief", "Rare mild nausea", "Safe at standard dose", "med-sales-trend-chart"]:
        assert txt_chk in r_mv_cold.text, f"Missing '{txt_chk}' on med-view.php?id=932"

    r_mv_101 = ph.get(base_url + "/med-view.php?id=101")
    assert r_mv_101.status_code == 200 and "Dolo 500 Tablet" in r_mv_101.text and "Ibuprofen 400mg" in r_mv_101.text

    # Global Quick-Search API (Ctrl+K): Admin searches across medicines, customers, invoices & suppliers
    r_sq_med = admin.get(base_url + "/search-api.php?q=Paracetamol")
    assert r_sq_med.status_code == 200 and any(g["key"] == "medicines" for g in r_sq_med.json()["groups"])
    r_sq_cust = admin.get(base_url + "/search-api.php?q=Kavya")
    assert r_sq_cust.status_code == 200 and any(g["key"] == "customers" for g in r_sq_cust.json()["groups"])
    r_sq_sup = admin.get(base_url + "/search-api.php?q=MedCore")
    assert r_sq_sup.status_code == 200 and any(g["key"] == "suppliers" for g in r_sq_sup.json()["groups"])
    r_sq_inv = admin.get(base_url + f"/search-api.php?q={sale_id}")
    assert r_sq_inv.status_code == 200 and any(g["key"] == "invoices" for g in r_sq_inv.json()["groups"])

    # Pharmacist RBAC/IDOR on search-api.php: no suppliers, and cannot find Admin's invoice
    r_ph_sup = ph.get(base_url + "/search-api.php?q=MedCore")
    assert r_ph_sup.status_code == 200 and all(g["key"] != "suppliers" for g in r_ph_sup.json()["groups"]), "Pharmacist saw Suppliers in global search!"
    r_ph_inv = ph.get(base_url + f"/search-api.php?q={sale_id}")
    ph_inv_titles = [it["title"] for g in r_ph_inv.json()["groups"] if g["key"] == "invoices" for it in g["items"]]
    assert all(f"#{sale_id} " not in t for t in ph_inv_titles), "Pharmacist saw Admin's invoice in global search!"

    # SQL Injection fuzzing against search-api.php
    for sqli_payload in ["' OR '1'='1", '%" UNION SELECT 1,2,3,4,5,6,7,8,9-- -', '+(-~*<>@"test', "'; DROP TABLE meds; --"]:
        r_sqli = admin.get(base_url + "/search-api.php", params={"q": sqli_payload})
        assert r_sqli.status_code == 200, f"SQLi payload caused HTTP {r_sqli.status_code}: {sqli_payload}"
        sqli_json = r_sqli.json()
        assert sqli_json["ok"] is True
        if sqli_payload == "' OR '1'='1":
            assert sqli_json["groups"] == [], f"SQLi payload returned unexpected rows: {sqli_json}"

    # ------------------------------------------------------------------
    # 12. Stock Control Tools: Adjustments Approval Flow, Stocktake,
    #     Stock Ledger Balance == meds.med_qty, Multi-Location Transfers
    #     Keeping Total Stock Constant, EAN-13 SVG Labels & Expiry Returns
    # ------------------------------------------------------------------
    print("[12/12] Testing stock adjustments approval flow, stocktake, stock ledger, transfers & EAN-13 labels...")

    bch_101b_id = sql_scalar("SELECT batch_id FROM med_batches WHERE med_id = 101 AND batch_no = 'BCH-101B' LIMIT 1")
    med101_qty_before = int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101"))
    bch101b_qty_before = int(sql_scalar(f"SELECT batch_qty FROM med_batches WHERE batch_id = {bch_101b_id}"))

    # 1. Pharmacist submits a 'damage' adjustment request for 3 units -> MUST stay Pending & NOT change stock!
    p_ph_adj = ph.get(base_url + "/stock-adjust.php")
    assert p_ph_adj.status_code == 200
    r_ph_req = ph.post(base_url + "/stock-adjust.php", data={
        "csrf_token": extract_csrf(p_ph_adj.text),
        "med_id": "101",
        "batch_id": bch_101b_id,
        "location_id": "1",
        "reason_code": "damage",
        "qty": "3",
        "notes": "Broken blister strip during dispensing",
        "submit_adjustment": "1",
    })
    assert "submitted for Administrator approval" in r_ph_req.text
    pending_adj_id = sql_scalar("SELECT MAX(adj_id) FROM stock_adjustments")
    assert sql_scalar(f"SELECT status FROM stock_adjustments WHERE adj_id = {pending_adj_id}") == "Pending"
    assert int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101")) == med101_qty_before
    assert int(sql_scalar(f"SELECT batch_qty FROM med_batches WHERE batch_id = {bch_101b_id}")) == bch101b_qty_before

    # Pharmacist CANNOT approve their own request
    r_ph_app = ph.post(base_url + "/stock-adjust.php", data={
        "csrf_token": extract_csrf(r_ph_req.text),
        "adj_id": pending_adj_id,
        "approve_adj": "1",
    })
    assert "Only Administrators can approve" in r_ph_app.text
    assert sql_scalar(f"SELECT status FROM stock_adjustments WHERE adj_id = {pending_adj_id}") == "Pending"

    # Admin approves request -> updates med_batches, batch_location_stock & meds.med_qty and logs audit_log!
    p_adm_adj = admin.get(base_url + "/stock-adjust.php")
    r_adm_app = admin.post(base_url + "/stock-adjust.php", data={
        "csrf_token": extract_csrf(p_adm_adj.text),
        "adj_id": pending_adj_id,
        "approve_adj": "1",
    })
    assert "Approved adjustment #" in r_adm_app.text
    assert sql_scalar(f"SELECT status FROM stock_adjustments WHERE adj_id = {pending_adj_id}") == "Approved"
    assert int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101")) == med101_qty_before - 3
    assert int(sql_scalar(f"SELECT batch_qty FROM med_batches WHERE batch_id = {bch_101b_id}")) == bch101b_qty_before - 3
    assert int(sql_scalar(f"SELECT COUNT(*) FROM audit_log WHERE action = 'stock_adjustment_approved' AND entity_id = '{pending_adj_id}'")) == 1

    # 2. Multi-location stock transfer keeps total stock strictly constant
    med101_before_tr = int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101"))
    bch_before_tr = int(sql_scalar(f"SELECT batch_qty FROM med_batches WHERE batch_id = {bch_101b_id}"))
    loc_sum_before = int(sql_scalar(f"SELECT COALESCE(SUM(qty), 0) FROM batch_location_stock WHERE batch_id = {bch_101b_id}"))
    main_loc_before = int(sql_scalar(f"SELECT COALESCE(qty, 0) FROM batch_location_stock WHERE batch_id = {bch_101b_id} AND location_id = 1"))

    p_tr = admin.get(base_url + "/stock-transfers.php")
    assert p_tr.status_code == 200
    r_tr = admin.post(base_url + "/stock-transfers.php", data={
        "csrf_token": extract_csrf(p_tr.text),
        "batch_id": bch_101b_id,
        "from_location_id": "1",
        "to_location_id": "2",
        "qty": "10",
        "notes": "Move reserve stock to Back Store",
        "create_transfer": "1",
    })
    assert "total stock unchanged" in r_tr.text
    assert int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101")) == med101_before_tr
    assert int(sql_scalar(f"SELECT batch_qty FROM med_batches WHERE batch_id = {bch_101b_id}")) == bch_before_tr
    assert int(sql_scalar(f"SELECT COALESCE(SUM(qty), 0) FROM batch_location_stock WHERE batch_id = {bch_101b_id}")) == loc_sum_before
    assert int(sql_scalar(f"SELECT qty FROM batch_location_stock WHERE batch_id = {bch_101b_id} AND location_id = 1")) == main_loc_before - 10
    assert int(sql_scalar(f"SELECT qty FROM batch_location_stock WHERE batch_id = {bch_101b_id} AND location_id = 2")) == 10

    # 3. Stock Ledger running balance equals meds.med_qty (verified via CLI helper + HTTP + CSV)
    ledger_cli = (
        "require 'config.php'; require 'includes/stock_helpers.php'; "
        "foreach ([101, 102, 111, 901] as $mid) { "
        "  $l = build_stock_ledger($conn, $mid); "
        "  $dbQty = (int)$conn->query(\"SELECT med_qty FROM meds WHERE med_id = $mid\")->fetch_assoc()['med_qty']; "
        "  if ($l['closing_balance'] !== $dbQty) exit(31); "
        "} "
        "$ean = normalize_ean13_code('8901010001015', 101); "
        "$svg = generate_ean13_svg('8901010001015', 101); "
        "if ($ean !== '8901010001013' || strpos($svg, '<svg') === false || strpos($svg, $ean) === false) exit(32); "
        "echo 'STOCK_LEDGER_OK';"
    )
    res_led = subprocess.run([php_exe, "-r", ledger_cli], cwd=str(ROOT), capture_output=True, text=True)
    assert res_led.returncode == 0 and "STOCK_LEDGER_OK" in res_led.stdout, f"Ledger/EAN13 check failed: {res_led.stdout} {res_led.stderr}"

    r_led_page = admin.get(base_url + "/stock-ledger.php?med_id=101")
    assert r_led_page.status_code == 200 and "Reconciled (Exact Match)" in r_led_page.text and "Adjustment" in r_led_page.text and "Transfer" in r_led_page.text
    r_led_csv = admin.get(base_url + "/stock-ledger.php?med_id=101&export=csv")
    assert r_led_csv.status_code == 200 and "text/csv" in r_led_csv.headers.get("Content-Type", "")

    # 4. Physical Stocktake session -> save variance -> 1-click Post Adjustments
    p_st = admin.get(base_url + "/stocktake.php")
    r_st_new = admin.post(base_url + "/stocktake.php", data={
        "csrf_token": extract_csrf(p_st.text),
        "title": "Test Rack A-1 Count",
        "rack_filter": "Rack A-1",
        "create_session": "1",
    })
    assert "Created Stocktake Session #" in r_st_new.text
    st_sess_id = sql_scalar("SELECT MAX(session_id) FROM stocktake_sessions")
    st_item_id = sql_scalar(f"SELECT item_id FROM stocktake_items WHERE session_id = {st_sess_id} AND batch_id = {bch_101b_id} LIMIT 1")
    sys_qty_item = int(sql_scalar(f"SELECT system_qty FROM stocktake_items WHERE item_id = {st_item_id}"))
    med101_pre_st = int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101"))

    r_st_save = admin.post(base_url + f"/stocktake.php?session_id={st_sess_id}", data={
        "csrf_token": extract_csrf(r_st_new.text),
        "session_id": st_sess_id,
        f"counted[{st_item_id}]": str(max(0, sys_qty_item - 2)),
        "save_counts": "1",
    })
    assert "Saved counted quantities" in r_st_save.text
    r_st_post = admin.post(base_url + f"/stocktake.php?session_id={st_sess_id}", data={
        "csrf_token": extract_csrf(r_st_save.text),
        "session_id": st_sess_id,
        "post_session": "1",
    })
    assert "posted!" in r_st_post.text
    assert sql_scalar(f"SELECT status FROM stocktake_sessions WHERE session_id = {st_sess_id}") == "Posted"
    assert int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101")) == med101_pre_st - 2

    # 5. Pure-SVG EAN-13 Barcode Labels & Expiry Return-to-Supplier Suggestions
    r_lbl = ph.get(base_url + "/barcode-labels.php")
    assert r_lbl.status_code == 200 and 'class="ean13-svg"' in r_lbl.text
    r_exp = admin.get(base_url + "/expiryreport.php?days=180")
    assert r_exp.status_code == 200 and "Return to Supplier Suggestions" in r_exp.text and "Return to Supplier" in r_exp.text

    # ------------------------------------------------------------------
    # 13. Supplier Financial Management: Partial PO Receiving & Auto-Close,
    #     GRN + Free Scheme Qty -> med_batches, Partial/Advance Payments,
    #     Supplier Ledger & Ageing Buckets, Price Alerts & Supplier Ratings
    # ------------------------------------------------------------------
    print("[13/13] Testing GRN, partial PO receiving, supplier payments, ledger ageing, price alerts & ratings...")

    # Pharmacist POST to supplier-payments.php must be blocked (RBAC)
    pay_cnt_before = int(sql_scalar("SELECT COUNT(*) FROM supplier_payments"))
    r_ph_pay = ph.post(base_url + "/supplier-payments.php", data={
        "sup_id": "201", "payment_date": today_iso, "payment_mode": "Cash", "amount": "50.00", "record_payment": "1",
    }, allow_redirects=False)
    assert r_ph_pay.status_code in (302, 303), "Pharmacist was able to POST to supplier-payments.php!"
    assert int(sql_scalar("SELECT COUNT(*) FROM supplier_payments")) == pay_cnt_before

    # Create a new PO for Supplier 201 (MedCore) with 40 units of Med 101 at ₹11.00
    p_po_new = admin.get(base_url + "/purchase-orders.php")
    r_po_new = admin.post(base_url + "/purchase-orders.php", data={
        "csrf_token": extract_csrf(p_po_new.text),
        "sup_id": "201",
        "expected_date": "2027-01-15",
        "notes": "Supplier Finance E2E PO",
        "med_id[]": ["101"],
        "ordered_qty[]": ["40"],
        "unit_cost[]": ["11.00"],
        "create_po": "1",
    })
    assert r_po_new.status_code == 200
    fin_po_id = sql_scalar("SELECT MAX(po_id) FROM purchase_orders")
    fin_poi_id = sql_scalar(f"SELECT po_item_id FROM purchase_order_items WHERE po_id = {fin_po_id} LIMIT 1")
    med101_pre_po = int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101"))

    # Partial receive 15 units directly on po-view.php -> status becomes 'Partially Received'
    p_pov = admin.get(base_url + f"/po-view.php?id={fin_po_id}")
    assert p_pov.status_code == 200 and "Email to Supplier" in p_pov.text and "Receive via GRN + Bill" in p_pov.text
    r_pov_part = admin.post(base_url + f"/po-view.php?id={fin_po_id}", data={
        "csrf_token": extract_csrf(p_pov.text),
        f"receive_qty[{fin_poi_id}]": "15",
        "receive_po": "1",
    })
    assert r_pov_part.status_code == 200
    assert sql_scalar(f"SELECT status FROM purchase_orders WHERE po_id = {fin_po_id}") == "Partially Received"
    assert int(sql_scalar(f"SELECT received_qty FROM purchase_order_items WHERE po_item_id = {fin_poi_id}")) == 15
    assert int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101")) == med101_pre_po + 15

    # Receive remaining 25 units via GRN + Purchase Invoice with 2 rejected & 5 free (scheme) at ₹13.00 (+18.2% vs ₹11.00)
    # Taxable = 25 * 13.00 = 325.00; GST 12% = 39.00; Freight = 50.00 -> Grand Total = 414.00
    # Shelf batch qty added = 25 accepted + 5 free = 30 (rejected 2 excluded from stock)
    p_grn = admin.get(base_url + f"/grn.php?po_id={fin_po_id}")
    assert p_grn.status_code == 200
    r_grn = admin.post(base_url + f"/grn.php?po_id={fin_po_id}", data={
        "csrf_token": extract_csrf(p_grn.text),
        "sup_id": "201",
        "po_id": fin_po_id,
        "supplier_bill_no": "MC-BILL-TEST-01",
        "bill_date": today_iso,
        "due_date": "2027-02-15",
        "bill_discount": "0.00",
        "freight_amt": "50.00",
        "notes": "Final PO delivery via GRN",
        "med_id[]": ["101"],
        "po_item_id[]": [fin_poi_id],
        "batch_no[]": ["BCH-GRN-TEST"],
        "mfg_date[]": ["2026-01-15"],
        "exp_date[]": ["2028-12-31"],
        "accepted_qty[]": ["25"],
        "rejected_qty[]": ["2"],
        "free_qty[]": ["5"],
        "purchase_rate[]": ["13.00"],
        "mrp[]": ["18.50"],
        "gst_percent[]": ["12"],
        "save_grn": "1",
    })
    assert r_grn.status_code == 200 and "MC-BILL-TEST-01" in r_grn.text
    assert sql_scalar(f"SELECT status FROM purchase_orders WHERE po_id = {fin_po_id}") == "Received", "PO did not auto-close to Received after full GRN!"
    assert int(sql_scalar("SELECT batch_qty FROM med_batches WHERE med_id = 101 AND batch_no = 'BCH-GRN-TEST'")) == 30
    assert int(sql_scalar("SELECT med_qty FROM meds WHERE med_id = 101")) == med101_pre_po + 15 + 30
    fin_inv_id = sql_scalar("SELECT invoice_id FROM purchase_invoices WHERE supplier_bill_no = 'MC-BILL-TEST-01' LIMIT 1")
    assert sql_scalar(f"SELECT CONCAT(total_amt,'|',paid_amt,'|',status) FROM purchase_invoices WHERE invoice_id = {fin_inv_id}") == "414.00|0.00|Unpaid"

    # Partial Payment #1: ₹200.00 allocated to MC-BILL-TEST-01 -> Partial (paid 200.00, balance 214.00)
    p_sp = admin.get(base_url + "/supplier-payments.php?sup_id=201")
    assert p_sp.status_code == 200 and "MC-BILL-TEST-01" in p_sp.text
    r_sp1 = admin.post(base_url + "/supplier-payments.php", data={
        "csrf_token": extract_csrf(p_sp.text),
        "sup_id": "201",
        "payment_date": today_iso,
        "payment_mode": "UPI",
        "reference_no": "UTR-SUP-PART1",
        "amount": "200.00",
        f"alloc[{fin_inv_id}]": "200.00",
        "notes": "Part settlement 1",
        "record_payment": "1",
    })
    assert "recorded." in r_sp1.text
    assert sql_scalar(f"SELECT CONCAT(paid_amt,'|',status) FROM purchase_invoices WHERE invoice_id = {fin_inv_id}") == "200.00|Partial"

    # Payment #2 (Settlement + Advance): ₹300.00 with ₹214.00 allocated to MC-BILL-TEST-01 -> Paid + ₹86.00 advance!
    r_sp2 = admin.post(base_url + "/supplier-payments.php", data={
        "csrf_token": extract_csrf(r_sp1.text),
        "sup_id": "201",
        "payment_date": today_iso,
        "payment_mode": "Bank",
        "reference_no": "NEFT-SUP-ADV2",
        "amount": "300.00",
        f"alloc[{fin_inv_id}]": "214.00",
        "notes": "Final settlement + advance",
        "record_payment": "1",
    })
    assert "Unallocated advance credit" in r_sp2.text
    assert sql_scalar(f"SELECT CONCAT(paid_amt,'|',status) FROM purchase_invoices WHERE invoice_id = {fin_inv_id}") == "414.00|Paid"
    assert sql_scalar("SELECT CONCAT(unallocated_amt,'|',is_advance) FROM supplier_payments WHERE reference_no = 'NEFT-SUP-ADV2' LIMIT 1") == "86.00|1"

    # Verify Supplier Ledger running balance math & overdue ageing buckets via PHP CLI + HTTP + CSV
    sup_led_cli = (
        "require 'config.php'; require 'includes/supplier_helpers.php'; "
        "$l = build_supplier_ledger($conn, 201); "
        "$calc = round($l['totals']['total_credit'] - $l['totals']['total_debit'], 2); "
        "if (abs($calc - $l['totals']['net_outstanding']) > 0.01) exit(41); "
        "$last = end($l['entries']); "
        "if (abs($last['balance'] - $l['totals']['net_outstanding']) > 0.01) exit(42); "
        "if ($l['totals']['advance_balance'] < 86.0) exit(43); "
        "if ($l['ageing']['0_30'] <= 0) exit(44); "
        "echo 'SUP_LEDGER_OK';"
    )
    res_sled = subprocess.run([php_exe, "-r", sup_led_cli], cwd=str(ROOT), capture_output=True, text=True)
    assert res_sled.returncode == 0 and "SUP_LEDGER_OK" in res_sled.stdout, f"Supplier ledger check failed: {res_sled.stdout} {res_sled.stderr}"

    r_sled = admin.get(base_url + "/supplier-ledger.php?sup_id=201")
    assert r_sled.status_code == 200 and "Overdue Ageing Buckets" in r_sled.text and "MC-BILL-TEST-01" in r_sled.text
    r_sled_csv = admin.get(base_url + "/supplier-ledger.php?sup_id=201&export=csv")
    assert r_sled_csv.status_code == 200 and "text/csv" in r_sled_csv.headers.get("Content-Type", "") and "MC-BILL-TEST-01" in r_sled_csv.text

    # Purchase Price Intelligence shows Best Supplier comparison + triggers >10% price-increase alert on Med 101
    r_pi = admin.get(base_url + "/purchase-price-history.php?threshold=10")
    assert r_pi.status_code == 200 and "Best Supplier Comparison" in r_pi.text and "Paracetamol 500mg" in r_pi.text and "+18.2%" in r_pi.text

    # Supplier list displays objective star rating & payable summary
    r_sv = admin.get(base_url + "/supplier-view.php")
    assert r_sv.status_code == 200 and "/ 5.0" in r_sv.text and "supplier-ledger.php?sup_id=201" in r_sv.text

    # ------------------------------------------------------------------
    # 14. Customer CRM Extensions: Khata Credit Limit Enforcement & Override,
    #     Chronic Refill Reminders (WhatsApp/SMS), Coupons & Promotions Rules,
    #     Birthday/Anniversary Auto-Coupons, Family Pooled Loyalty & Multipliers,
    #     12-Month Points Expiry & Expiring Public Receipt Tokens
    # ------------------------------------------------------------------
    print("[14/14] Testing Khata credit limits, refills, coupons, birthday offers, family loyalty, expiry & public receipts...")

    # 1. Credit Limit Enforcement (Khata): set Customer 403 credit limit to ₹100
    sql_scalar("UPDATE customer SET credit_limit = 100.00, credit_due_days = 15 WHERE c_id = 403")

    # Pharmacist attempts ₹185 Credit sale for Customer 403 -> BLOCKED (cannot override!)
    p_kh_ph = ph.get(base_url + "/pharm-pos1.php?new=1")
    ph.post(base_url + "/pharm-pos1.php", data={"csrf_token": extract_csrf(p_kh_ph.text), "cid": "403", "custadd": "1"})
    kh_ph_sid = sql_scalar("SELECT MAX(sale_id) FROM sales")
    p_kh_ph = ph.get(base_url + f"/pharm-pos1.php?sid={kh_ph_sid}")
    ph.post(base_url + f"/pharm-pos1.php?sid={kh_ph_sid}", data={
        "csrf_token": extract_csrf(p_kh_ph.text), "sid": kh_ph_sid, "medid": "101", "med": "101", "mcqty": "10", "add": "1"
    })
    p_kh_ph2 = ph.get(base_url + f"/pharm-pos2.php?sid={kh_ph_sid}")
    r_kh_ph_blk = ph.post(base_url + f"/pharm-pos2.php?sid={kh_ph_sid}", data={
        "csrf_token": extract_csrf(p_kh_ph2.text),
        "redeem_points": "0",
        "payment_mode[]": ["Credit"],
        "payment_amount[]": ["185.00"],
        "payment_ref[]": ["KHATA-PH"],
        "credit_override_confirmed": "1",
        "credit_override_reason": "Pharmacist trying to override",
        "custadd": "1",
    })
    assert "exceeds customer credit limit" in r_kh_ph_blk.text and "Only an Administrator" in r_kh_ph_blk.text
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {kh_ph_sid}") == "Draft"

    # Admin attempts ₹185 Credit sale WITHOUT override -> BLOCKED; WITH override + chronic refill -> SUCCEEDS & audit-logged!
    p_kh_ad = admin.get(base_url + "/pos1.php?new=1")
    admin.post(base_url + "/pos1.php", data={"csrf_token": extract_csrf(p_kh_ad.text), "cid": "403", "custadd": "1"})
    kh_ad_sid = sql_scalar("SELECT MAX(sale_id) FROM sales")
    p_kh_ad = admin.get(base_url + f"/pos1.php?sid={kh_ad_sid}")
    admin.post(base_url + f"/pos1.php?sid={kh_ad_sid}", data={
        "csrf_token": extract_csrf(p_kh_ad.text), "sid": kh_ad_sid, "medid": "101", "med": "101", "mcqty": "10", "add": "1"
    })
    p_kh_ad2 = admin.get(base_url + f"/pos2.php?sid={kh_ad_sid}")
    r_kh_ad_blk = admin.post(base_url + f"/pos2.php?sid={kh_ad_sid}", data={
        "csrf_token": extract_csrf(p_kh_ad2.text),
        "redeem_points": "0",
        "payment_mode[]": ["Credit"],
        "payment_amount[]": ["185.00"],
        "payment_ref[]": [""],
        "custadd": "1",
    })
    assert "exceeds customer credit limit" in r_kh_ad_blk.text
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {kh_ad_sid}") == "Draft"

    r_kh_ad_ok = admin.post(base_url + f"/pos2.php?sid={kh_ad_sid}", data={
        "csrf_token": extract_csrf(r_kh_ad_blk.text),
        "redeem_points": "0",
        "payment_mode[]": ["Credit"],
        "payment_amount[]": ["185.00"],
        "payment_ref[]": ["KHATA-OVR"],
        "credit_override_confirmed": "1",
        "credit_override_reason": "Trusted regular patient approved by owner",
        "refill_enabled": "1",
        "refill_interval_days": "30",
        "refill_notes": "Monthly chronic refill",
        "custadd": "1",
    })
    assert "finalized!" in r_kh_ad_ok.text
    assert sql_scalar(f"SELECT status FROM sales WHERE sale_id = {kh_ad_sid}") == "Finalized"
    assert int(sql_scalar(f"SELECT COUNT(*) FROM audit_log WHERE action = 'credit_limit_override' AND entity_id = '{kh_ad_sid}'")) == 1
    assert sql_scalar(f"SELECT CONCAT(entry_type,'|',amount,'|',status) FROM customer_credit_entries WHERE sale_id = {kh_ad_sid} LIMIT 1") == "Charge|185.00|Unpaid"
    assert int(sql_scalar(f"SELECT COUNT(*) FROM chronic_refills WHERE sale_id = {kh_ad_sid} AND interval_days = 30")) == 1

    # Receive partial Khata payment (₹85.00) -> remaining due ₹100.00 & Charge becomes Partial
    p_kh_pg = admin.get(base_url + "/customer-khata.php?cid=403")
    assert p_kh_pg.status_code == 200 and "185.00" in p_kh_pg.text
    r_kh_pay = admin.post(base_url + "/customer-khata.php?cid=403", data={
        "csrf_token": extract_csrf(p_kh_pg.text),
        "cid": "403",
        "amount": "85.00",
        "payment_mode": "UPI",
        "reference_no": "UTR-KHATA-85",
        "notes": "Part khata settlement",
        "receive_khata_payment": "1",
    })
    assert "Remaining khata due:" in r_kh_pay.text and "100.00" in r_kh_pay.text
    assert sql_scalar(f"SELECT CONCAT(paid_amt,'|',status) FROM customer_credit_entries WHERE sale_id = {kh_ad_sid} LIMIT 1") == "85.00|Partial"

    # 2. Chronic Refills "Refills Due This Week" with WhatsApp & SMS deep links
    r_ref = ph.get(base_url + "/refills.php?days=7")
    assert r_ref.status_code == 200 and "Refills Due This Week" in r_ref.text and "https://wa.me/" in r_ref.text and "sms:" in r_ref.text

    # 3. Coupons & Promotions rules (min cart, scope, per-customer limit, BOGO, free_item, invoice display)
    p_pr = admin.get(base_url + "/promotions.php")
    assert p_pr.status_code == 200
    r_pr_new = admin.post(base_url + "/promotions.php", data={
        "csrf_token": extract_csrf(p_pr.text),
        "code": "ONCE20",
        "name": "One-Time ₹20 Off Tablets (Min ₹50)",
        "promo_type": "flat",
        "discount_value": "20.00",
        "min_cart_value": "50.00",
        "scope_type": "category",
        "scope_value": "Tablet",
        "free_med_id": "0",
        "free_qty": "1",
        "valid_from": today_iso,
        "valid_to": "2027-12-31",
        "max_uses": "10",
        "per_customer_limit": "1",
        "create_promo": "1",
    })
    assert 'Promotion coupon "ONCE20" created' in r_pr_new.text

    # Create draft sale for Customer 401 with 1x Med 101 (₹18.50 < ₹50 min cart) -> ONCE20 must fail min cart check!
    p_cp = admin.get(base_url + "/pos1.php?new=1")
    admin.post(base_url + "/pos1.php", data={"csrf_token": extract_csrf(p_cp.text), "cid": "401", "custadd": "1"})
    cp_sid = sql_scalar("SELECT MAX(sale_id) FROM sales")
    p_cp = admin.get(base_url + f"/pos1.php?sid={cp_sid}")
    admin.post(base_url + f"/pos1.php?sid={cp_sid}", data={
        "csrf_token": extract_csrf(p_cp.text), "sid": cp_sid, "medid": "101", "med": "101", "mcqty": "1", "add": "1"
    })
    r_cp_low = admin.get(base_url + f"/coupon-validate-api.php?sid={cp_sid}&code=ONCE20").json()
    assert r_cp_low["ok"] is False and "minimum cart value" in r_cp_low["error"]

    # Add 3 more Med 101 (total 4x ₹18.50 = ₹74.00) -> ONCE20 valid (-₹20.00 -> net ₹54.00)
    p_cp = admin.get(base_url + f"/pos1.php?sid={cp_sid}")
    admin.post(base_url + f"/pos1.php?sid={cp_sid}", data={
        "csrf_token": extract_csrf(p_cp.text), "sid": cp_sid, "medid": "101", "med": "101", "mcqty": "3", "add": "1"
    })
    r_cp_ok_api = admin.get(base_url + f"/coupon-validate-api.php?sid={cp_sid}&code=ONCE20").json()
    assert r_cp_ok_api["ok"] is True and abs(r_cp_ok_api["discount_amt"] - 20.0) < 0.01

    p_cp2 = admin.get(base_url + f"/pos2.php?sid={cp_sid}")
    r_cp_fin = admin.post(base_url + f"/pos2.php?sid={cp_sid}", data={
        "csrf_token": extract_csrf(p_cp2.text),
        "promo_code": "ONCE20",
        "redeem_points": "0",
        "payment_mode[]": ["Cash"],
        "payment_amount[]": ["54.00"],
        "payment_ref[]": [""],
        "custadd": "1",
    })
    assert "finalized!" in r_cp_fin.text and "ONCE20" in r_cp_fin.text and "Applied Offer:" in r_cp_fin.text
    assert sql_scalar(f"SELECT CONCAT(promo_code,'|',promo_discount_amt,'|',total_amt) FROM sales WHERE sale_id = {cp_sid}") == "ONCE20|20.00|54.00"

    # Reusing ONCE20 for the same customer (per_customer_limit=1) MUST be rejected!
    p_cp_rep = admin.get(base_url + "/pos1.php?new=1")
    admin.post(base_url + "/pos1.php", data={"csrf_token": extract_csrf(p_cp_rep.text), "cid": "401", "custadd": "1"})
    cp_sid2 = sql_scalar("SELECT MAX(sale_id) FROM sales")
    p_cp_rep = admin.get(base_url + f"/pos1.php?sid={cp_sid2}")
    admin.post(base_url + f"/pos1.php?sid={cp_sid2}", data={
        "csrf_token": extract_csrf(p_cp_rep.text), "sid": cp_sid2, "medid": "101", "med": "101", "mcqty": "4", "add": "1"
    })
    r_cp_lim = admin.get(base_url + f"/coupon-validate-api.php?sid={cp_sid2}&code=ONCE20").json()
    assert r_cp_lim["ok"] is False and "maximum allowed times" in r_cp_lim["error"]

    # 4. Birthday Auto-Generated One-Time Coupon shown on dashboard & locked to target customer
    today_mmdd = time.strftime("%m-%d")
    today_yyyy = time.strftime("%Y")
    sql_scalar(f"UPDATE customer SET date_of_birth = '1990-{today_mmdd}' WHERE c_id = 403")
    r_dash_bday = admin.get(base_url + "/adminmainpage.php")
    bday_code = f"BDAY-403-{today_yyyy}"
    assert bday_code in r_dash_bday.text, f"Auto-generated birthday coupon {bday_code} not shown on dashboard!"
    # Customer 401 cannot use Customer 403's personal birthday coupon
    r_bday_other = admin.get(base_url + f"/coupon-validate-api.php?sid={cp_sid2}&code={bday_code}").json()
    assert r_bday_other["ok"] is False and "assigned to another customer" in r_bday_other["error"]

    # 5. Family Pooled Loyalty, Tier Earn Multipliers (1x / 1.25x / 1.5x) & 12-Month Points Expiry
    crm_cli = (
        "require 'config.php'; require 'includes/customer_helpers.php'; "
        "if (calculate_loyalty_earn_points(200.0, 50)['points'] !== 20) exit(51); "
        "if (calculate_loyalty_earn_points(200.0, 200)['points'] !== 25) exit(52); "
        "if (calculate_loyalty_earn_points(200.0, 600)['points'] !== 30) exit(53); "
        "$conn->query(\"INSERT INTO family_groups (family_name, head_c_id) VALUES ('Nair-Kulkarni Household', 401)\"); "
        "$fid = (int)$conn->insert_id; "
        "$conn->query(\"UPDATE customer SET family_id = $fid WHERE c_id IN (401, 402)\"); "
        "$ctx = get_customer_loyalty_context($conn, 401, false); "
        "$sumBoth = (int)$conn->query('SELECT SUM(loyalty_points) AS s FROM customer WHERE c_id IN (401,402)')->fetch_assoc()['s']; "
        "if ($ctx['pooled_points'] !== $sumBoth || count($ctx['member_ids']) !== 2) exit(54); "
        "$before403 = (int)$conn->query('SELECT loyalty_points FROM customer WHERE c_id = 403')->fetch_assoc()['loyalty_points']; "
        "$conn->query('UPDATE customer SET loyalty_points = loyalty_points + 40 WHERE c_id = 403'); "
        "$conn->query(\"INSERT INTO loyalty_transactions (c_id, tx_type, points, remaining_points, expires_at, is_expired, description) VALUES (403, 'Earn', 40, 40, DATE_SUB(CURDATE(), INTERVAL 5 DAY), 0, 'Old 12m lot')\"); "
        "$expCnt = expire_old_loyalty_points($conn); "
        "$after403 = (int)$conn->query('SELECT loyalty_points FROM customer WHERE c_id = 403')->fetch_assoc()['loyalty_points']; "
        "if ($expCnt < 40 || $after403 !== $before403) exit(55); "
        "echo 'CRM_LOYALTY_OK';"
    )
    res_crm = subprocess.run([php_exe, "-r", crm_cli], cwd=str(ROOT), capture_output=True, text=True)
    assert res_crm.returncode == 0 and "CRM_LOYALTY_OK" in res_crm.stdout, f"CRM loyalty/expiry check failed: {res_crm.stdout} {res_crm.stderr}"

    r_loy_pg = admin.get(base_url + "/loyalty.php")
    assert r_loy_pg.status_code == 200 and "Points Expiring Soon" in r_loy_pg.text and "Nair-Kulkarni Household" in r_loy_pg.text

    # 6. Public Shareable Invoice Receipt Token (32-char random, unguessable, cannot be reused after expiry)
    p_sh = admin.get(base_url + f"/pos2.php?sid={cp_sid}")
    r_sh_gen = admin.post(base_url + f"/pos2.php?sid={cp_sid}", data={
        "csrf_token": extract_csrf(p_sh.text),
        "share_expiry_hours": "24",
        "generate_share_token": "1",
    })
    assert "Shareable receipt link generated" in r_sh_gen.text
    share_tok = sql_scalar(f"SELECT token FROM invoice_share_tokens WHERE sale_id = {cp_sid} ORDER BY token_id DESC LIMIT 1")
    assert re.fullmatch(r"[a-f0-9]{32}", share_tok), f"Expected 32-char hex token, got: {share_tok}"

    # Unauthenticated access with valid token succeeds (200) & displays receipt without login
    r_pub_ok = anon.get(base_url + f"/receipt-public.php?token={share_tok}")
    assert r_pub_ok.status_code == 200 and f"TAX INVOICE #{cp_sid}" in r_pub_ok.text and "ONCE20" in r_pub_ok.text

    # Guessed / invalid token returns 404 and leaks no invoice data
    bad_tok = ("b" if share_tok[0] != "b" else "c") + share_tok[1:]
    r_pub_bad = anon.get(base_url + f"/receipt-public.php?token={bad_tok}")
    assert r_pub_bad.status_code == 404 and f"TAX INVOICE #{cp_sid}" not in r_pub_bad.text

    # Expire the token -> returns 410 Gone and CANNOT be reused after expiry!
    sql_scalar(f"UPDATE invoice_share_tokens SET expires_at = DATE_SUB(NOW(), INTERVAL 5 MINUTE) WHERE token = '{share_tok}'")
    r_pub_exp = anon.get(base_url + f"/receipt-public.php?token={share_tok}")
    assert r_pub_exp.status_code == 410 and "Receipt Link Expired" in r_pub_exp.text and f"TAX INVOICE #{cp_sid}" not in r_pub_exp.text

    print("ALL SECURITY & INTEGRATION TESTS PASSED!")


def main() -> int:
    php_exe = os.environ.get("TEST_PHP_EXE") or "php"
    run_static_checks(php_exe)

    base_url = os.environ.get("TEST_BASE_URL")
    db_host = os.environ.get("DB_HOST", "127.0.0.1")
    db_port = os.environ.get("DB_PORT", "3306")
    db_user = os.environ.get("DB_USER", "root")
    db_pass = os.environ.get("DB_PASS", "")
    db_name = os.environ.get("DB_NAME", "pharmacy")
    mysql_exe = os.environ.get("TEST_MYSQL_EXE", "mysql")

    if not base_url:
        print("TEST_BASE_URL not provided; starting temporary PHP built-in server...")
        port = find_free_port()
        base_url = f"http://127.0.0.1:{port}"
        php_ini = os.environ.get("TEST_PHP_INI")
        cmd = [php_exe]
        if php_ini:
            cmd += ["-c", php_ini]
        cmd += ["-S", f"127.0.0.1:{port}", str(ROOT / "router.php")]
        srv = subprocess.Popen(cmd, cwd=str(ROOT), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            wait_port("127.0.0.1", port)
            db_cmd = [mysql_exe, f"--host={db_host}", f"--port={db_port}", f"--user={db_user}"]
            if db_pass:
                db_cmd.append(f"--password={db_pass}")
            db_cmd.append(db_name)
            run_suite(base_url, db_cmd, php_exe)
        finally:
            srv.terminate()
            srv.wait(timeout=5)
    else:
        db_cmd = [mysql_exe, f"--host={db_host}", f"--port={db_port}", f"--user={db_user}"]
        if db_pass:
            db_cmd.append(f"--password={db_pass}")
        db_cmd.append(db_name)
        run_suite(base_url, db_cmd, php_exe)

    return 0


if __name__ == "__main__":
    sys.exit(main())
