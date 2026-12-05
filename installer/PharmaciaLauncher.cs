using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Net.Sockets;
using System.Threading;
using System.Windows.Forms;

namespace PharmaciaLauncher
{
    static class Program
    {
        private static Process _dbProcess;
        private static Process _phpProcess;
        private static string _dbAdminExe;
        private static int _dbPort = 3307;
        private static string _dbUser = "root";
        private static string _dbPass = "";
        private static int _httpPort = 8080;
        private static string _appUrl = "http://127.0.0.1:8080/";

        [STAThread]
        static int Main(string[] args)
        {
            bool headless = false;
            bool noBrowser = false;
            foreach (string a in args)
            {
                if (string.Equals(a, "--headless", StringComparison.OrdinalIgnoreCase)) headless = true;
                if (string.Equals(a, "--no-browser", StringComparison.OrdinalIgnoreCase)) noBrowser = true;
            }

            bool createdNew;
            using (Mutex mutex = new Mutex(true, "PharmaciaDBMS_Launcher_Mutex", out createdNew))
            {
                if (!createdNew)
                {
                    if (!noBrowser)
                    {
                        try { Process.Start("http://127.0.0.1:8080/"); } catch { }
                    }
                    return 0;
                }

                string baseDir = AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\');
                string appDir = Path.Combine(baseDir, "app");
                string phpDir = Path.Combine(baseDir, "runtime", "php");
                string mariaBase = Path.Combine(baseDir, "runtime", "mariadb");
                string dataDir = Path.Combine(baseDir, "data");

                if (!Directory.Exists(appDir) || !File.Exists(Path.Combine(appDir, "router.php")))
                {
                    ShowError("Pharmacia application files were not found in:\n" + appDir);
                    return 1;
                }

                string phpExe = Path.Combine(phpDir, "php.exe");
                string phpIni = Path.Combine(phpDir, "php.ini");
                if (!File.Exists(phpExe))
                {
                    ShowError("Portable PHP runtime was not found in:\n" + phpDir);
                    return 1;
                }

                LoadEnv(Path.Combine(appDir, ".env"));

                string dbBinDir = FindMariaBinDir(mariaBase);
                if (dbBinDir == null)
                {
                    ShowError("Portable MariaDB runtime was not found in:\n" + mariaBase);
                    return 1;
                }

                string dbServerExe = File.Exists(Path.Combine(dbBinDir, "mariadbd.exe"))
                    ? Path.Combine(dbBinDir, "mariadbd.exe")
                    : Path.Combine(dbBinDir, "mysqld.exe");
                _dbAdminExe = File.Exists(Path.Combine(dbBinDir, "mariadb-admin.exe"))
                    ? Path.Combine(dbBinDir, "mariadb-admin.exe")
                    : Path.Combine(dbBinDir, "mysqladmin.exe");

                try
                {
                    if (!IsPortOpen("127.0.0.1", _dbPort))
                    {
                        var dbInfo = new ProcessStartInfo
                        {
                            FileName = dbServerExe,
                            Arguments = string.Format("--datadir=\"{0}\" --port={1} --bind-address=127.0.0.1 --console", dataDir, _dbPort),
                            WorkingDirectory = dbBinDir,
                            UseShellExecute = false,
                            CreateNoWindow = true
                        };
                        _dbProcess = Process.Start(dbInfo);
                        if (!WaitForPort("127.0.0.1", _dbPort, 25000))
                        {
                            throw new Exception("MariaDB did not start on port " + _dbPort + " within 25 seconds.");
                        }
                    }

                    _httpPort = FindAvailablePort(8080, 8099);
                    _appUrl = "http://127.0.0.1:" + _httpPort + "/";

                    string iniArg = File.Exists(phpIni) ? string.Format("-c \"{0}\" ", phpIni) : "";
                    var phpInfo = new ProcessStartInfo
                    {
                        FileName = phpExe,
                        Arguments = string.Format("{0}-S 127.0.0.1:{1} \"{2}\"", iniArg, _httpPort, Path.Combine(appDir, "router.php")),
                        WorkingDirectory = appDir,
                        UseShellExecute = false,
                        CreateNoWindow = true
                    };
                    _phpProcess = Process.Start(phpInfo);
                    if (!WaitForPort("127.0.0.1", _httpPort, 15000))
                    {
                        throw new Exception("PHP web server did not start on port " + _httpPort + ".");
                    }

                    if (!noBrowser)
                    {
                        Process.Start(_appUrl);
                    }

                    if (headless)
                    {
                        Console.WriteLine("RUNNING:" + _appUrl);
                        Console.ReadLine();
                        ShutdownServices();
                        return 0;
                    }

                    Application.EnableVisualStyles();
                    Application.SetCompatibleTextRenderingDefault(false);
                    Application.Run(new StatusForm(_appUrl, _dbPort));
                    ShutdownServices();
                    return 0;
                }
                catch (Exception ex)
                {
                    ShutdownServices();
                    ShowError("Failed to start Pharmacia DBMS:\n\n" + ex.Message);
                    return 1;
                }
            }
        }

        private static void LoadEnv(string envPath)
        {
            if (!File.Exists(envPath)) return;
            foreach (string raw in File.ReadAllLines(envPath))
            {
                string line = raw.Trim();
                if (line.Length == 0 || line.StartsWith("#")) continue;
                int eq = line.IndexOf('=');
                if (eq <= 0) continue;
                string key = line.Substring(0, eq).Trim();
                string val = line.Substring(eq + 1).Trim().Trim('"', '\'');
                if (key == "DB_PORT")
                {
                    int p;
                    if (int.TryParse(val, out p) && p > 0) _dbPort = p;
                }
                else if (key == "DB_USER" && val.Length > 0) _dbUser = val;
                else if (key == "DB_PASS") _dbPass = val;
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
                string candidate = Path.Combine(sub, "bin");
                if (File.Exists(Path.Combine(candidate, "mariadbd.exe")) ||
                    File.Exists(Path.Combine(candidate, "mysqld.exe")))
                {
                    return candidate;
                }
            }
            return null;
        }

        private static bool IsPortOpen(string host, int port)
        {
            try
            {
                using (var client = new TcpClient())
                {
                    var res = client.BeginConnect(host, port, null, null);
                    bool ok = res.AsyncWaitHandle.WaitOne(300);
                    if (!ok) return false;
                    client.EndConnect(res);
                    return true;
                }
            }
            catch
            {
                return false;
            }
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

        private static int FindAvailablePort(int start, int end)
        {
            for (int p = start; p <= end; p++)
            {
                if (!IsPortOpen("127.0.0.1", p)) return p;
            }
            return start;
        }

        private static void ShutdownServices()
        {
            try
            {
                if (_phpProcess != null && !_phpProcess.HasExited)
                {
                    _phpProcess.Kill();
                    _phpProcess.WaitForExit(3000);
                }
            }
            catch { }

            try
            {
                if (_dbProcess != null && !_dbProcess.HasExited)
                {
                    if (!string.IsNullOrEmpty(_dbAdminExe) && File.Exists(_dbAdminExe))
                    {
                        string passArg = string.IsNullOrEmpty(_dbPass) ? "" : string.Format(" --password=\"{0}\"", _dbPass);
                        var adm = Process.Start(new ProcessStartInfo
                        {
                            FileName = _dbAdminExe,
                            Arguments = string.Format("--host=127.0.0.1 --port={0} --user={1}{2} shutdown", _dbPort, _dbUser, passArg),
                            UseShellExecute = false,
                            CreateNoWindow = true
                        });
                        if (adm != null) adm.WaitForExit(5000);
                    }
                    if (!_dbProcess.WaitForExit(5000) && !_dbProcess.HasExited)
                    {
                        _dbProcess.Kill();
                    }
                }
            }
            catch { }
        }

        private static void ShowError(string msg)
        {
            MessageBox.Show(msg, "Pharmacia DBMS Launcher", MessageBoxButtons.OK, MessageBoxIcon.Error);
        }
    }

    sealed class StatusForm : Form
    {
        private readonly string _url;

        public StatusForm(string url, int dbPort)
        {
            _url = url;
            Text = "Pharmacia DBMS Server";
            ClientSize = new Size(440, 240);
            FormBorderStyle = FormBorderStyle.FixedDialog;
            MaximizeBox = false;
            StartPosition = FormStartPosition.CenterScreen;
            BackColor = Color.White;

            var title = new Label
            {
                Text = "Pharmacia DBMS is Running",
                Font = new Font("Segoe UI", 13F, FontStyle.Bold),
                ForeColor = Color.FromArgb(15, 23, 42),
                Location = new Point(22, 20),
                AutoSize = true
            };

            var info = new Label
            {
                Text = string.Format(
                    "Web Portal: {0}\nDatabase: MariaDB on 127.0.0.1:{1}\n\nDemo Admin: admin / admin123\nDemo Pharmacist: pharmacist / pharma123",
                    url, dbPort),
                Font = new Font("Segoe UI", 9.5F),
                ForeColor = Color.FromArgb(51, 65, 85),
                Location = new Point(22, 56),
                Size = new Size(396, 100)
            };

            var openBtn = new Button
            {
                Text = "Open in Browser",
                Font = new Font("Segoe UI", 9.5F, FontStyle.Bold),
                BackColor = Color.FromArgb(13, 148, 136),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Location = new Point(22, 174),
                Size = new Size(165, 36)
            };
            openBtn.FlatAppearance.BorderSize = 0;
            openBtn.Click += (s, e) => { try { Process.Start(_url); } catch { } };

            var stopBtn = new Button
            {
                Text = "Stop Server && Exit",
                Font = new Font("Segoe UI", 9.5F),
                BackColor = Color.FromArgb(241, 245, 249),
                ForeColor = Color.FromArgb(15, 23, 42),
                FlatStyle = FlatStyle.Flat,
                Location = new Point(202, 174),
                Size = new Size(165, 36)
            };
            stopBtn.Click += (s, e) => Close();

            Controls.Add(title);
            Controls.Add(info);
            Controls.Add(openBtn);
            Controls.Add(stopBtn);
        }
    }
}
