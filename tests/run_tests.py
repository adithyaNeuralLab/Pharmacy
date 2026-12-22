#!/usr/bin/env python3
"""
Pharmacia DBMS - Automated Security & End-to-End Integration Test Suite.
Runs against a live PHP + MariaDB instance (configured via env vars or args).
"""

import io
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
    assert "`hsn_code`" in sql_text and "`gst_percent`" in sql_text and "`mrp`" in sql_text, "Missing GST/HSN/MRP columns in pharmacy.sql"
    assert (ROOT / "uploads" / ".htaccess").is_file(), "Missing uploads/.htaccess"
    assert (ROOT / "uploads" / "prescriptions" / ".htaccess").is_file(), "Missing uploads/prescriptions/.htaccess"
    assert (ROOT / "uploads" / "logos" / ".htaccess").is_file(), "Missing uploads/logos/.htaccess"
    js_text = (ROOT / "assets" / "js" / "app.js").read_text(encoding="utf-8")
    assert "/^[=+\\-@\\t\\r]/" in js_text, "Missing CSV formula injection sanitization in app.js"
    auth_text = (ROOT / "includes" / "auth.php").read_text(encoding="utf-8")
    assert "function csv_safe_cell" in auth_text, "Missing server-side csv_safe_cell helper in includes/auth.php"
    print(f"      Passed ({len(php_files)} PHP files linted, static security checks OK).")


def run_suite(base_url: str, db_conn_cmd: list[str]) -> None:
    def sql_scalar(query: str) -> str:
        res = subprocess.run(db_conn_cmd + ["-N", "-B", "-e", query], capture_output=True, text=True, check=True)
        return res.stdout.strip()

    # ------------------------------------------------------------------
    # 2. Router, Headers, Unauthenticated Access & SQLi Fuzzing
    # ------------------------------------------------------------------
    print("[2/5] Testing security headers, router blocks & access controls...")
    anon = requests.Session()
    for blocked in ["/.env", "/database/pharmacy.sql", "/uploads/prescriptions/.gitkeep", "/uploads/logos/.gitkeep", "/includes/auth.php", "/router.php"]:
        r = anon.get(base_url + blocked, allow_redirects=False)
        assert r.status_code == 403, f"Expected 403 for {blocked}, got {r.status_code}"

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

    # Pharmacist blocked from Admin pages (including Settings & GST Report)
    for admin_only in ["/adminmainpage.php", "/employee-view.php", "/purchase-orders.php", "/salesreport.php", "/gstreport.php", "/settings.php", "/pos1.php", "/inventory-add.php"]:
        ra = ph.get(base_url + admin_only, allow_redirects=False)
        assert ra.status_code in (302, 303), f"Pharmacist accessed admin-only {admin_only}!"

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
            run_suite(base_url, db_cmd)
        finally:
            srv.terminate()
            srv.wait(timeout=5)
    else:
        db_cmd = [mysql_exe, f"--host={db_host}", f"--port={db_port}", f"--user={db_user}"]
        if db_pass:
            db_cmd.append(f"--password={db_pass}")
        db_cmd.append(db_name)
        run_suite(base_url, db_cmd)

    return 0


if __name__ == "__main__":
    sys.exit(main())
