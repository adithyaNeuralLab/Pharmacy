# Pharmacia DBMS — Standalone Windows Installer

This folder contains the standalone Windows installation executable (`Pharmacia-Setup.exe`), its source code, and the reproducible build script.

## Quick Installation (End Users)

1. Download **`Pharmacia-Setup.exe`** from this `installer/` folder.
2. Double-click **`Pharmacia-Setup.exe`**.
3. Choose an installation mode:
   - **Standalone Portable Edition (Recommended)** — Installs to `%LOCALAPPDATA%\Pharmacia`, automatically downloads and configures portable **PHP 8.x** + **MariaDB 11.4 LTS**, initializes and imports `database/pharmacy.sql`, and creates a **Pharmacia DBMS** Desktop & Start Menu shortcut plus an uninstaller (`Uninstall-Pharmacia.exe`). No XAMPP/WAMP required.
   - **XAMPP / Existing Web Server** — Extracts the application directly into `C:\xampp\htdocs\PHARMACY` (or a custom webroot) and imports `database/pharmacy.sql` if XAMPP MySQL is running.
4. Launch **Pharmacia DBMS** from your Desktop shortcut and sign in:
   - **Admin**: `admin` / `admin123`
   - **Pharmacist**: `pharmacist` / `pharma123`

## Silent / Automated CLI Flags

```powershell
# Standalone portable install (silent, without auto-launching browser)
.\Pharmacia-Setup.exe /S /MODE=portable /DIR="C:\Pharmacia" /NO-LAUNCH

# Uninstall
.\Pharmacia-Setup.exe /UNINSTALL /S /DIR="C:\Pharmacia"
```

> **Offline Cache Tip**: If installing on an air-gapped machine, place `php.zip` (PHP 8.x Win64 Thread-Safe ZIP) and `mariadb.zip` (MariaDB 11.4 Win64 ZIP) in the same folder as `Pharmacia-Setup.exe` and it will use them automatically without internet access.

## Rebuilding the Installer from Source

Requires Windows with .NET Framework 4.x (`csc.exe`, built into Windows 10/11) and PowerShell:

```powershell
powershell -ExecutionPolicy Bypass -File .\installer\build-installer.ps1
```
