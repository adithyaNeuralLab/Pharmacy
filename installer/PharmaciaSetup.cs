using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.IO.Compression;
using System.Net;
using System.Net.Sockets;
using System.Reflection;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;
using Microsoft.Win32;

namespace PharmaciaSetup
{
    static class Program
    {
        public const string AppTitle = "Pharmacia DBMS v2.0.1";
        public const string UninstallRegKey = @"Software\Microsoft\Windows\CurrentVersion\Uninstall\PharmaciaDBMS";
        private const string FallbackPhpUrl = "https://windows.php.net/downloads/releases/php-8.5.13-Win32-vs17-x64.zip";
        private const string MariaUrl = "https://archive.mariadb.org/mariadb-11.4.5/winx64-packages/mariadb-11.4.5-winx64.zip";

        [STAThread]
        static int Main(string[] args)
        {
            ServicePointManager.SecurityProtocol = SecurityProtocolType.Tls12 | SecurityProtocolType.Tls11;

            bool silent = false;
            bool uninstall = false;
            bool noLaunch = false;
            bool noShortcuts = false;
            string mode = "portable";
            string customDir = null;

            foreach (string raw in args)
            {
                string a = raw.Trim();
                if (string.Equals(a, "/S", StringComparison.OrdinalIgnoreCase) ||
                    string.Equals(a, "--silent", StringComparison.OrdinalIgnoreCase))
                {
                    silent = true;
                }
                else if (string.Equals(a, "/UNINSTALL", StringComparison.OrdinalIgnoreCase) ||
                         string.Equals(a, "--uninstall", StringComparison.OrdinalIgnoreCase))
                {
                    uninstall = true;
                }
                else if (string.Equals(a, "/NO-LAUNCH", StringComparison.OrdinalIgnoreCase) ||
                         string.Equals(a, "--no-launch", StringComparison.OrdinalIgnoreCase))
                {
                    noLaunch = true;
                }
                else if (string.Equals(a, "/NO-SHORTCUTS", StringComparison.OrdinalIgnoreCase) ||
                         string.Equals(a, "--no-shortcuts", StringComparison.OrdinalIgnoreCase))
                {
                    noShortcuts = true;
                }
                else if (a.StartsWith("/MODE=", StringComparison.OrdinalIgnoreCase))
                {
                    mode = a.Substring(6).Trim().ToLowerInvariant();
                }
                else if (a.StartsWith("/DIR=", StringComparison.OrdinalIgnoreCase))
                {
                    customDir = a.Substring(5).Trim().Trim('"');
                }
            }

            if (uninstall)
            {
                return RunUninstall(customDir, silent);
            }

            if (silent)
            {
                string dir = customDir ?? DefaultDirForMode(mode);
                try
                {
                    InstallCore(mode, dir, !noLaunch, !noShortcuts, msg => Console.WriteLine(msg), pct => { });
                    Console.WriteLine("INSTALL_SUCCESS:" + dir);
                    return 0;
                }
                catch (Exception ex)
                {
                    Console.Error.WriteLine("INSTALL_FAILED:" + ex.Message);
                    return 1;
                }
            }

            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            Application.Run(new SetupForm());
            return 0;
        }

        public static string DefaultDirForMode(string mode)
        {
            if (mode == "xampp")
            {
                return @"C:\xampp\htdocs\PHARMACY";
            }
            return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Pharmacia");
        }

        public static void InstallCore(string mode, string installDir, bool launchAfter, bool createShortcuts, Action<string> log, Action<int> progress)
        {
            if (string.IsNullOrWhiteSpace(installDir))
            {
                throw new ArgumentException("Install directory cannot be empty.");
            }
            installDir = Path.GetFullPath(installDir.Trim());
            Directory.CreateDirectory(installDir);

            progress(5);
            log("Extracting Pharmacia application files...");
            string tempZip = Path.Combine(Path.GetTempPath(), "pharmacia_payload_" + Guid.NewGuid().ToString("N") + ".zip");
            try
            {
                ExtractEmbeddedPayload(tempZip);
                if (mode == "xampp")
                {
                    string tmpExtract = Path.Combine(Path.GetTempPath(), "pharmacia_extract_" + Guid.NewGuid().ToString("N"));
                    try
                    {
                        ZipFile.ExtractToDirectory(tempZip, tmpExtract);
                        string appSrc = Path.Combine(tmpExtract, "app");
                        CopyDirectory(Directory.Exists(appSrc) ? appSrc : tmpExtract, installDir);
                    }
                    finally
                    {
                        TryDeleteDirectory(tmpExtract);
                    }
                    progress(65);
                    ConfigureXamppDatabase(installDir, log);
                    progress(85);
                    if (createShortcuts)
                    {
                        CreateUrlShortcut(GetDesktopShortcutPath(), "http://localhost/PHARMACY/", "Pharmacia DBMS");
                        CreateUrlShortcut(GetStartMenuShortcutPath(), "http://localhost/PHARMACY/", "Pharmacia DBMS");
                        RegisterUninstaller(installDir, "xampp");
                    }
                    progress(100);
                    log("Installation complete! Open http://localhost/PHARMACY/ after starting Apache & MySQL.");
                    if (launchAfter)
                    {
                        try { Process.Start("http://localhost/PHARMACY/"); } catch { }
                    }
                    return;
                }

                // Standalone Portable Mode
                ExtractZipOverwrite(tempZip, installDir);
            }
            finally
            {
                try { if (File.Exists(tempZip)) File.Delete(tempZip); } catch { }
            }

            string appDir = Path.Combine(installDir, "app");
            string runtimeDir = Path.Combine(installDir, "runtime");
            string phpDir = Path.Combine(runtimeDir, "php");
            string mariaDir = Path.Combine(runtimeDir, "mariadb");
            string dataDir = Path.Combine(installDir, "data");
            Directory.CreateDirectory(runtimeDir);

            progress(20);
            SetupPhpRuntime(phpDir, log);
            progress(50);
            SetupMariaRuntime(mariaDir, log);
            progress(75);

            int dbPort = ChooseDbPort(3307);
            InitializeAndSeedDatabase(mariaDir, dataDir, appDir, dbPort, log);
            progress(90);

            string launcherExe = Path.Combine(installDir, "Pharmacia-Launcher.exe");
            if (createShortcuts)
            {
                CreateAppShortcut(GetDesktopShortcutPath(), launcherExe, installDir, "Pharmacia DBMS (Standalone)");
                CreateAppShortcut(GetStartMenuShortcutPath(), launcherExe, installDir, "Pharmacia DBMS (Standalone)");
            }

            string selfExe = Assembly.GetExecutingAssembly().Location;
            string uninstExe = Path.Combine(installDir, "Uninstall-Pharmacia.exe");
            if (!string.Equals(selfExe, uninstExe, StringComparison.OrdinalIgnoreCase))
            {
                File.Copy(selfExe, uninstExe, true);
            }
            if (createShortcuts)
            {
                RegisterUninstaller(installDir, "portable");
            }

            progress(100);
            log("Pharmacia standalone installation complete!");

            if (launchAfter && File.Exists(launcherExe))
            {
                Process.Start(new ProcessStartInfo
                {
                    FileName = launcherExe,
                    WorkingDirectory = installDir,
                    UseShellExecute = true
                });
            }
        }

        private static void SetupPhpRuntime(string phpDir, Action<string> log)
        {
            if (File.Exists(Path.Combine(phpDir, "php.exe")))
            {
                log("PHP runtime already present, configuring php.ini...");
                ConfigurePhpIni(phpDir);
                return;
            }

            string zipPath = FindCachedZip("php.zip", "php-*.zip");
            bool downloadedTemp = false;
            if (zipPath == null)
            {
                string url = DiscoverLatestPhpUrl();
                zipPath = Path.Combine(Path.GetTempPath(), "pharmacia_php.zip");
                log("Downloading portable PHP 8.x from windows.php.net...");
                DownloadFile(url, zipPath);
                downloadedTemp = true;
            }
            else
            {
                log("Using cached PHP runtime archive: " + Path.GetFileName(zipPath));
            }

            try
            {
                Directory.CreateDirectory(phpDir);
                ExtractZipOverwrite(zipPath, phpDir);
                ConfigurePhpIni(phpDir);
            }
            finally
            {
                if (downloadedTemp) { try { File.Delete(zipPath); } catch { } }
            }
        }

        private static void ConfigurePhpIni(string phpDir)
        {
            string prodIni = Path.Combine(phpDir, "php.ini-production");
            string targetIni = Path.Combine(phpDir, "php.ini");
            if (!File.Exists(targetIni) && File.Exists(prodIni))
            {
                File.Copy(prodIni, targetIni, true);
            }
            if (File.Exists(targetIni))
            {
                string content = File.ReadAllText(targetIni, Encoding.UTF8);
                content = Regex.Replace(content, @"^;extension_dir\s*=\s*""ext""", "extension_dir = \"ext\"", RegexOptions.Multiline);
                foreach (string ext in new[] { "mysqli", "fileinfo", "gd", "mbstring", "openssl" })
                {
                    content = Regex.Replace(content, @"^;extension=" + ext + @"\b", "extension=" + ext, RegexOptions.Multiline);
                }
                File.WriteAllText(targetIni, content, new UTF8Encoding(false));
            }
        }

        private static void SetupMariaRuntime(string mariaDir, Action<string> log)
        {
            if (FindMariaBinDir(mariaDir) != null)
            {
                log("MariaDB runtime already present.");
                return;
            }

            string zipPath = FindCachedZip("mariadb.zip", "mariadb-*.zip");
            bool downloadedTemp = false;
            if (zipPath == null)
            {
                zipPath = Path.Combine(Path.GetTempPath(), "pharmacia_mariadb.zip");
                log("Downloading portable MariaDB 11.4 LTS (~86 MB)...");
                DownloadFile(MariaUrl, zipPath);
                downloadedTemp = true;
            }
            else
            {
                log("Using cached MariaDB archive: " + Path.GetFileName(zipPath));
            }

            try
            {
                Directory.CreateDirectory(mariaDir);
                ExtractZipOverwrite(zipPath, mariaDir);
            }
            finally
            {
                if (downloadedTemp) { try { File.Delete(zipPath); } catch { } }
            }
        }

        private static void InitializeAndSeedDatabase(string mariaDir, string dataDir, string appDir, int dbPort, Action<string> log)
        {
            string binDir = FindMariaBinDir(mariaDir);
            if (binDir == null)
            {
                throw new Exception("Could not locate MariaDB bin directory in " + mariaDir);
            }

            string installDbExe = File.Exists(Path.Combine(binDir, "mariadb-install-db.exe"))
                ? Path.Combine(binDir, "mariadb-install-db.exe")
                : Path.Combine(binDir, "mysql_install_db.exe");
            string serverExe = File.Exists(Path.Combine(binDir, "mariadbd.exe"))
                ? Path.Combine(binDir, "mariadbd.exe")
                : Path.Combine(binDir, "mysqld.exe");
            string clientExe = File.Exists(Path.Combine(binDir, "mariadb.exe"))
                ? Path.Combine(binDir, "mariadb.exe")
                : Path.Combine(binDir, "mysql.exe");
            string adminExe = File.Exists(Path.Combine(binDir, "mariadb-admin.exe"))
                ? Path.Combine(binDir, "mariadb-admin.exe")
                : Path.Combine(binDir, "mysqladmin.exe");

            bool freshInit = !Directory.Exists(Path.Combine(dataDir, "mysql"));
            if (freshInit)
            {
                log("Initializing MariaDB data directory...");
                Directory.CreateDirectory(dataDir);
                RunProcessChecked(installDbExe, string.Format("--datadir=\"{0}\"", dataDir), binDir, "MariaDB initialization");
            }

            string sqlPath = Path.Combine(appDir, "database", "pharmacy.sql");
            if (freshInit && File.Exists(sqlPath))
            {
                log("Starting temporary MariaDB on port " + dbPort + " to import pharmacy.sql...");
                var srv = Process.Start(new ProcessStartInfo
                {
                    FileName = serverExe,
                    Arguments = string.Format("--datadir=\"{0}\" --port={1} --bind-address=127.0.0.1 --console", dataDir, dbPort),
                    WorkingDirectory = binDir,
                    UseShellExecute = false,
                    CreateNoWindow = true
                });

                try
                {
                    if (!WaitForPort("127.0.0.1", dbPort, 25000))
                    {
                        throw new Exception("MariaDB did not start for initial schema import.");
                    }

                    log("Importing database schema and seed data...");
                    var cliInfo = new ProcessStartInfo
                    {
                        FileName = clientExe,
                        Arguments = string.Format("--host=127.0.0.1 --port={0} --user=root --default-character-set=utf8mb4", dbPort),
                        WorkingDirectory = binDir,
                        UseShellExecute = false,
                        RedirectStandardInput = true,
                        RedirectStandardError = true,
                        CreateNoWindow = true
                    };
                    using (var cli = Process.Start(cliInfo))
                    {
                        string sqlText = File.ReadAllText(sqlPath, Encoding.UTF8);
                        cli.StandardInput.Write(sqlText);
                        cli.StandardInput.Close();
                        string err = cli.StandardError.ReadToEnd();
                        cli.WaitForExit();
                        if (cli.ExitCode != 0)
                        {
                            throw new Exception("SQL import failed: " + err);
                        }
                    }
                }
                finally
                {
                    try
                    {
                        var adm = Process.Start(new ProcessStartInfo
                        {
                            FileName = adminExe,
                            Arguments = string.Format("--host=127.0.0.1 --port={0} --user=root shutdown", dbPort),
                            UseShellExecute = false,
                            CreateNoWindow = true
                        });
                        if (adm != null) adm.WaitForExit(8000);
                        if (srv != null && !srv.WaitForExit(5000) && !srv.HasExited) srv.Kill();
                    }
                    catch { }
                }
            }

            string envContent = string.Format(
                "DB_HOST=127.0.0.1\r\nDB_PORT={0}\r\nDB_USER=root\r\nDB_PASS=\r\nDB_NAME=pharmacy\r\n",
                dbPort
            );
            File.WriteAllText(Path.Combine(appDir, ".env"), envContent, new UTF8Encoding(false));
        }

        private static void ConfigureXamppDatabase(string installDir, Action<string> log)
        {
            string xamppMysql = @"C:\xampp\mysql\bin\mysql.exe";
            string sqlPath = Path.Combine(installDir, "database", "pharmacy.sql");
            if (File.Exists(xamppMysql) && File.Exists(sqlPath) && IsPortOpen("127.0.0.1", 3306))
            {
                log("Detected running XAMPP MySQL on port 3306. Importing pharmacy.sql...");
                var cli = Process.Start(new ProcessStartInfo
                {
                    FileName = xamppMysql,
                    Arguments = "--host=127.0.0.1 --port=3306 --user=root --default-character-set=utf8mb4",
                    UseShellExecute = false,
                    RedirectStandardInput = true,
                    CreateNoWindow = true
                });
                cli.StandardInput.Write(File.ReadAllText(sqlPath, Encoding.UTF8));
                cli.StandardInput.Close();
                cli.WaitForExit();
            }
            else
            {
                log("Note: Start Apache & MySQL in XAMPP and import database/pharmacy.sql in phpMyAdmin if not already imported.");
            }
        }

        private static int RunUninstall(string customDir, bool silent)
        {
            string dir = customDir;
            if (string.IsNullOrWhiteSpace(dir))
            {
                using (var key = Registry.CurrentUser.OpenSubKey(UninstallRegKey))
                {
                    if (key != null) dir = key.GetValue("InstallLocation") as string;
                }
            }
            if (string.IsNullOrWhiteSpace(dir))
            {
                dir = DefaultDirForMode("portable");
            }

            if (!silent)
            {
                var ans = MessageBox.Show(
                    "Remove Pharmacia DBMS from:\n" + dir + "?",
                    "Uninstall Pharmacia DBMS",
                    MessageBoxButtons.YesNo,
                    MessageBoxIcon.Question
                );
                if (ans != DialogResult.Yes) return 0;
            }

            try
            {
                foreach (var p in Process.GetProcessesByName("Pharmacia-Launcher")) { try { p.Kill(); } catch { } }
            }
            catch { }

            try { if (File.Exists(GetDesktopShortcutPath())) File.Delete(GetDesktopShortcutPath()); } catch { }
            try { if (File.Exists(GetStartMenuShortcutPath())) File.Delete(GetStartMenuShortcutPath()); } catch { }
            try { Registry.CurrentUser.DeleteSubKeyTree(UninstallRegKey, false); } catch { }

            if (Directory.Exists(dir))
            {
                string selfExe = Path.GetFullPath(Assembly.GetExecutingAssembly().Location);
                string fullDir = Path.GetFullPath(dir);
                if (selfExe.StartsWith(fullDir, StringComparison.OrdinalIgnoreCase))
                {
                    Process.Start(new ProcessStartInfo
                    {
                        FileName = "cmd.exe",
                        Arguments = string.Format("/c ping 127.0.0.1 -n 3 > nul & rmdir /s /q \"{0}\"", fullDir),
                        UseShellExecute = false,
                        CreateNoWindow = true
                    });
                }
                else
                {
                    TryDeleteDirectory(fullDir);
                }
            }

            if (!silent)
            {
                MessageBox.Show("Pharmacia DBMS has been uninstalled.", "Uninstall Complete", MessageBoxButtons.OK, MessageBoxIcon.Information);
            }
            return 0;
        }

        private static string DiscoverLatestPhpUrl()
        {
            try
            {
                using (var wc = new WebClient())
                {
                    wc.Headers.Add("User-Agent", "PharmaciaSetup/2.0");
                    string html = wc.DownloadString("https://windows.php.net/downloads/releases/");
                    var matches = Regex.Matches(html, @"php-8\.\d+\.\d+-Win32-vs1[67]-x64\.zip");
                    if (matches.Count > 0)
                    {
                        return "https://windows.php.net/downloads/releases/" + matches[matches.Count - 1].Value;
                    }
                }
            }
            catch { }
            return FallbackPhpUrl;
        }

        private static void DownloadFile(string url, string dest)
        {
            using (var wc = new WebClient())
            {
                wc.Headers.Add("User-Agent", "PharmaciaSetup/2.0");
                wc.DownloadFile(url, dest);
            }
        }

        private static string FindCachedZip(string exactName, string pattern)
        {
            string exeDir = Path.GetDirectoryName(Assembly.GetExecutingAssembly().Location) ?? ".";
            string[] dirs = { exeDir, Path.Combine(exeDir, "cache"), Path.Combine(exeDir, "runtime") };
            foreach (string d in dirs)
            {
                if (!Directory.Exists(d)) continue;
                string exact = Path.Combine(d, exactName);
                if (File.Exists(exact)) return exact;
                string[] found = Directory.GetFiles(d, pattern);
                if (found.Length > 0) return found[0];
            }
            return null;
        }

        private static void ExtractEmbeddedPayload(string destZipPath)
        {
            var asm = Assembly.GetExecutingAssembly();
            string resName = null;
            foreach (string name in asm.GetManifestResourceNames())
            {
                if (name.EndsWith("app.zip", StringComparison.OrdinalIgnoreCase))
                {
                    resName = name;
                    break;
                }
            }
            if (resName == null)
            {
                throw new Exception("Embedded application payload (app.zip) is missing from installer.");
            }
            using (Stream s = asm.GetManifestResourceStream(resName))
            using (FileStream fs = File.Create(destZipPath))
            {
                s.CopyTo(fs);
            }
        }

        private static void ExtractZipOverwrite(string zipPath, string destDir)
        {
            using (ZipArchive archive = ZipFile.OpenRead(zipPath))
            {
                string fullDest = Path.GetFullPath(destDir);
                if (!fullDest.EndsWith(Path.DirectorySeparatorChar.ToString()))
                {
                    fullDest += Path.DirectorySeparatorChar;
                }
                foreach (ZipArchiveEntry entry in archive.Entries)
                {
                    string target = Path.GetFullPath(Path.Combine(fullDest, entry.FullName));
                    if (!target.StartsWith(fullDest, StringComparison.OrdinalIgnoreCase))
                    {
                        throw new IOException("Blocked unsafe ZIP path entry: " + entry.FullName);
                    }
                    if (string.IsNullOrEmpty(entry.Name))
                    {
                        Directory.CreateDirectory(target);
                    }
                    else
                    {
                        Directory.CreateDirectory(Path.GetDirectoryName(target));
                        entry.ExtractToFile(target, true);
                    }
                }
            }
        }

        private static void CopyDirectory(string sourceDir, string destDir)
        {
            Directory.CreateDirectory(destDir);
            foreach (string file in Directory.GetFiles(sourceDir))
            {
                File.Copy(file, Path.Combine(destDir, Path.GetFileName(file)), true);
            }
            foreach (string sub in Directory.GetDirectories(sourceDir))
            {
                CopyDirectory(sub, Path.Combine(destDir, Path.GetFileName(sub)));
            }
        }

        private static string FindMariaBinDir(string mariaBase)
        {
            if (!Directory.Exists(mariaBase)) return null;
            if (File.Exists(Path.Combine(mariaBase, "bin", "mariadbd.exe")) ||
                File.Exists(Path.Combine(mariaBase, "bin", "mysqld.exe")))
            {
                return Path.Combine(mariaBase, "bin");
            }
            foreach (string sub in Directory.GetDirectories(mariaBase))
            {
                string c = Path.Combine(sub, "bin");
                if (File.Exists(Path.Combine(c, "mariadbd.exe")) ||
                    File.Exists(Path.Combine(c, "mysqld.exe")))
                {
                    return c;
                }
            }
            return null;
        }

        private static int ChooseDbPort(int preferred)
        {
            for (int p = preferred; p < preferred + 20; p++)
            {
                if (!IsPortOpen("127.0.0.1", p)) return p;
            }
            return preferred;
        }

        private static bool IsPortOpen(string host, int port)
        {
            try
            {
                using (var client = new TcpClient())
                {
                    var res = client.BeginConnect(host, port, null, null);
                    bool ok = res.AsyncWaitHandle.WaitOne(250);
                    if (!ok) return false;
                    client.EndConnect(res);
                    return true;
                }
            }
            catch { return false; }
        }

        private static bool WaitForPort(string host, int port, int timeoutMs)
        {
            int elapsed = 0;
            while (elapsed < timeoutMs)
            {
                if (IsPortOpen(host, port)) return true;
                Thread.Sleep(250);
                elapsed += 250;
            }
            return false;
        }

        private static void RunProcessChecked(string exe, string args, string workDir, string label)
        {
            var info = new ProcessStartInfo
            {
                FileName = exe,
                Arguments = args,
                WorkingDirectory = workDir,
                UseShellExecute = false,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                CreateNoWindow = true
            };
            using (var p = Process.Start(info))
            {
                string stdout = p.StandardOutput.ReadToEnd();
                string stderr = p.StandardError.ReadToEnd();
                p.WaitForExit();
                if (p.ExitCode != 0)
                {
                    throw new Exception(label + " failed (" + p.ExitCode + "): " + stderr + " " + stdout);
                }
            }
        }

        private static string GetDesktopShortcutPath()
        {
            string basePath = Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory);
            return Path.Combine(basePath, "Pharmacia DBMS.lnk");
        }

        private static string GetStartMenuShortcutPath()
        {
            string programs = Environment.GetFolderPath(Environment.SpecialFolder.Programs);
            string dir = Path.Combine(programs, "Pharmacia DBMS");
            Directory.CreateDirectory(dir);
            return Path.Combine(dir, "Pharmacia DBMS.lnk");
        }

        private static void CreateAppShortcut(string lnkPath, string targetExe, string workDir, string description)
        {
            try
            {
                Type shellType = Type.GetTypeFromProgID("WScript.Shell");
                if (shellType == null) return;
                dynamic shell = Activator.CreateInstance(shellType);
                dynamic sc = shell.CreateShortcut(lnkPath);
                sc.TargetPath = targetExe;
                sc.WorkingDirectory = workDir;
                sc.Description = description;
                sc.Save();
            }
            catch { }
        }

        private static void CreateUrlShortcut(string lnkPath, string url, string description)
        {
            try
            {
                string urlFile = Path.ChangeExtension(lnkPath, ".url");
                File.WriteAllText(urlFile, "[InternetShortcut]\r\nURL=" + url + "\r\n", Encoding.ASCII);
            }
            catch { }
        }

        private static void RegisterUninstaller(string installDir, string mode)
        {
            try
            {
                using (var key = Registry.CurrentUser.CreateSubKey(UninstallRegKey))
                {
                    if (key == null) return;
                    string uninstExe = mode == "portable"
                        ? Path.Combine(installDir, "Uninstall-Pharmacia.exe")
                        : Assembly.GetExecutingAssembly().Location;
                    key.SetValue("DisplayName", AppTitle);
                    key.SetValue("Publisher", "Adithya M (VCET CSE)");
                    key.SetValue("DisplayVersion", "2.0.1");
                    key.SetValue("InstallLocation", installDir);
                    key.SetValue("UninstallString", string.Format("\"{0}\" /UNINSTALL /DIR=\"{1}\"", uninstExe, installDir));
                    key.SetValue("NoModify", 1, RegistryValueKind.DWord);
                    key.SetValue("NoRepair", 1, RegistryValueKind.DWord);
                }
            }
            catch { }
        }

        private static void TryDeleteDirectory(string path)
        {
            try { if (Directory.Exists(path)) Directory.Delete(path, true); } catch { }
        }
    }

    sealed class SetupForm : Form
    {
        private readonly RadioButton _rbPortable;
        private readonly RadioButton _rbXampp;
        private readonly TextBox _txtDir;
        private readonly CheckBox _chkLaunch;
        private readonly ProgressBar _progress;
        private readonly TextBox _logBox;
        private readonly Button _btnInstall;
        private readonly Button _btnBrowse;

        public SetupForm()
        {
            Text = "Setup — " + Program.AppTitle;
            ClientSize = new Size(560, 440);
            FormBorderStyle = FormBorderStyle.FixedDialog;
            MaximizeBox = false;
            StartPosition = FormStartPosition.CenterScreen;
            BackColor = Color.White;

            var header = new Panel { Dock = DockStyle.Top, Height = 74, BackColor = Color.FromArgb(13, 148, 136) };
            header.Controls.Add(new Label
            {
                Text = "Pharmacia DBMS Installer",
                Font = new Font("Segoe UI", 15F, FontStyle.Bold),
                ForeColor = Color.White,
                Location = new Point(20, 12),
                AutoSize = true
            });
            header.Controls.Add(new Label
            {
                Text = "Standalone Windows Installation Wizard (PHP 8 + MariaDB)",
                Font = new Font("Segoe UI", 9.5F),
                ForeColor = Color.FromArgb(204, 251, 241),
                Location = new Point(22, 42),
                AutoSize = true
            });
            Controls.Add(header);

            _rbPortable = new RadioButton
            {
                Text = "Standalone Portable Edition (Recommended — installs PHP + MariaDB automatically)",
                Font = new Font("Segoe UI", 9.5F, FontStyle.Bold),
                Location = new Point(22, 90),
                AutoSize = true,
                Checked = true
            };
            _rbXampp = new RadioButton
            {
                Text = "XAMPP / Existing Web Server (copies files into htdocs)",
                Font = new Font("Segoe UI", 9.5F),
                Location = new Point(22, 116),
                AutoSize = true
            };
            _rbPortable.CheckedChanged += (s, e) => { if (_rbPortable.Checked) _txtDir.Text = Program.DefaultDirForMode("portable"); };
            _rbXampp.CheckedChanged += (s, e) => { if (_rbXampp.Checked) _txtDir.Text = Program.DefaultDirForMode("xampp"); };
            Controls.Add(_rbPortable);
            Controls.Add(_rbXampp);

            Controls.Add(new Label
            {
                Text = "Installation Folder:",
                Font = new Font("Segoe UI", 9F, FontStyle.Bold),
                Location = new Point(22, 152),
                AutoSize = true
            });

            _txtDir = new TextBox
            {
                Text = Program.DefaultDirForMode("portable"),
                Font = new Font("Segoe UI", 9.5F),
                Location = new Point(22, 174),
                Size = new Size(430, 25)
            };
            _btnBrowse = new Button
            {
                Text = "Browse...",
                Location = new Point(460, 173),
                Size = new Size(78, 27)
            };
            _btnBrowse.Click += (s, e) =>
            {
                using (var dlg = new FolderBrowserDialog { SelectedPath = _txtDir.Text })
                {
                    if (dlg.ShowDialog() == DialogResult.OK) _txtDir.Text = dlg.SelectedPath;
                }
            };
            Controls.Add(_txtDir);
            Controls.Add(_btnBrowse);

            _chkLaunch = new CheckBox
            {
                Text = "Launch Pharmacia DBMS after installation",
                Font = new Font("Segoe UI", 9.5F),
                Location = new Point(22, 210),
                AutoSize = true,
                Checked = true
            };
            Controls.Add(_chkLaunch);

            _progress = new ProgressBar { Location = new Point(22, 242), Size = new Size(516, 20) };
            Controls.Add(_progress);

            _logBox = new TextBox
            {
                Multiline = true,
                ReadOnly = true,
                ScrollBars = ScrollBars.Vertical,
                Font = new Font("Consolas", 8.5F),
                Location = new Point(22, 272),
                Size = new Size(516, 108),
                BackColor = Color.FromArgb(248, 250, 252)
            };
            Controls.Add(_logBox);

            _btnInstall = new Button
            {
                Text = "Install Pharmacia",
                Font = new Font("Segoe UI", 9.5F, FontStyle.Bold),
                BackColor = Color.FromArgb(13, 148, 136),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Location = new Point(388, 392),
                Size = new Size(150, 34)
            };
            _btnInstall.FlatAppearance.BorderSize = 0;
            _btnInstall.Click += OnInstallClick;
            Controls.Add(_btnInstall);
        }

        private async void OnInstallClick(object sender, EventArgs e)
        {
            string mode = _rbXampp.Checked ? "xampp" : "portable";
            string dir = _txtDir.Text.Trim();
            bool launch = _chkLaunch.Checked;

            _btnInstall.Enabled = false;
            _btnBrowse.Enabled = false;
            _rbPortable.Enabled = false;
            _rbXampp.Enabled = false;
            _logBox.Clear();

            try
            {
                await Task.Run(() =>
                {
                    Program.InstallCore(
                        mode,
                        dir,
                        launch,
                        true,
                        msg => BeginInvoke((Action)(() => _logBox.AppendText(msg + Environment.NewLine))),
                        pct => BeginInvoke((Action)(() => _progress.Value = Math.Max(0, Math.Min(100, pct))))
                    );
                });
                MessageBox.Show("Pharmacia DBMS has been installed successfully!", "Installation Complete", MessageBoxButtons.OK, MessageBoxIcon.Information);
                Close();
            }
            catch (Exception ex)
            {
                MessageBox.Show("Installation failed:\n\n" + ex.Message, "Setup Error", MessageBoxButtons.OK, MessageBoxIcon.Error);
                _btnInstall.Enabled = true;
                _btnBrowse.Enabled = true;
                _rbPortable.Enabled = true;
                _rbXampp.Enabled = true;
            }
        }
    }
}
