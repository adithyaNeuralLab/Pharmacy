<#
.SYNOPSIS
    Builds the standalone Windows installer (installer/Pharmacia-Setup.exe)
    with the Pharmacia web app and launcher embedded inside the executable.
#>
[CmdletBinding()]
param(
    [string]$OutDir = ''
)

$ErrorActionPreference = 'Stop'
if ([string]::IsNullOrWhiteSpace($OutDir)) { $OutDir = $PSScriptRoot }
$RepoRoot = Split-Path -Parent $PSScriptRoot
$Csc = 'C:\Windows\Microsoft.NET\Framework64\v4.0.30319\csc.exe'

if (-not (Test-Path $Csc)) {
    throw "Microsoft .NET Framework C# compiler not found at $Csc"
}

Add-Type -AssemblyName System.IO.Compression.FileSystem

$StageRoot = Join-Path $env:TEMP ("pharmacia_build_" + [Guid]::NewGuid().ToString('N'))
$AppStage = Join-Path $StageRoot 'app'
$PayloadZip = Join-Path ([System.IO.Path]::GetDirectoryName($StageRoot)) ("pharmacia_app_" + [Guid]::NewGuid().ToString('N') + '.zip')

try {
    New-Item -ItemType Directory -Force -Path $AppStage | Out-Null

    Write-Host '[1/4] Compiling Pharmacia-Launcher.exe...'
    $LauncherExe = Join-Path $StageRoot 'Pharmacia-Launcher.exe'
    & $Csc /nologo /target:winexe /optimize+ `
        /r:System.dll /r:System.Drawing.dll /r:System.Windows.Forms.dll `
        "/out:$LauncherExe" `
        (Join-Path $PSScriptRoot 'PharmaciaLauncher.cs')
    if ($LASTEXITCODE -ne 0) { throw 'Failed to compile PharmaciaLauncher.cs' }

    Write-Host '[2/4] Staging Pharmacia application files...'
    Get-ChildItem -Path $RepoRoot -Filter '*.php' -File | ForEach-Object {
        Copy-Item $_.FullName -Destination $AppStage -Force
    }
    foreach ($meta in @('LICENSE', 'README.md')) {
        $p = Join-Path $RepoRoot $meta
        if (Test-Path $p) { Copy-Item $p -Destination $AppStage -Force }
    }
    foreach ($dirName in @('assets', 'database', 'includes')) {
        Copy-Item (Join-Path $RepoRoot $dirName) -Destination (Join-Path $AppStage $dirName) -Recurse -Force
    }

    # Preserve uploads folder structure + .htaccess security files without user data
    $RxUploadStage = Join-Path $AppStage 'uploads\prescriptions'
    New-Item -ItemType Directory -Force -Path $RxUploadStage | Out-Null
    foreach ($secFile in @('uploads\.htaccess', 'uploads\prescriptions\.htaccess', 'uploads\prescriptions\.gitkeep')) {
        $src = Join-Path $RepoRoot $secFile
        if (Test-Path $src) {
            Copy-Item $src -Destination (Join-Path $AppStage $secFile) -Force
        }
    }

    Write-Host '[3/4] Packaging embedded payload archive...'
    [System.IO.Compression.ZipFile]::CreateFromDirectory($StageRoot, $PayloadZip, [System.IO.Compression.CompressionLevel]::Optimal, $false)

    Write-Host '[4/4] Compiling Pharmacia-Setup.exe...'
    $SetupExe = Join-Path $OutDir 'Pharmacia-Setup.exe'
    & $Csc /nologo /target:winexe /optimize+ `
        /r:System.dll /r:System.Drawing.dll /r:System.Windows.Forms.dll `
        /r:System.IO.Compression.dll /r:System.IO.Compression.FileSystem.dll /r:Microsoft.CSharp.dll `
        "/resource:$PayloadZip,PharmaciaSetup.app.zip" `
        "/out:$SetupExe" `
        (Join-Path $PSScriptRoot 'PharmaciaSetup.cs')
    if ($LASTEXITCODE -ne 0) { throw 'Failed to compile PharmaciaSetup.cs' }

    $sizeKb = [Math]::Round((Get-Item $SetupExe).Length / 1KB, 1)
    Write-Host "Built standalone installer: $SetupExe ($sizeKb KB)"
}
finally {
    if (Test-Path $StageRoot) { Remove-Item -Recurse -Force $StageRoot -ErrorAction SilentlyContinue }
    if (Test-Path $PayloadZip) { Remove-Item -Force $PayloadZip -ErrorAction SilentlyContinue }
}
