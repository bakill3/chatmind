# One-step ChatMind setup for Windows 10/11.
#
#   powershell -ExecutionPolicy Bypass -File scripts\install-windows.ps1 [-Model qwen3.5:9b] [-NoShortcut]
#
# Installs what is missing with winget (PHP, Ollama, Node.js for WhatsApp live sync),
# enables the PHP extensions ChatMind needs, downloads the model, writes .env if there
# is none, and puts a ChatMind shortcut on the desktop. Safe to run again: it skips
# whatever is already there and never touches storage/ (your database and backups).
param(
  [string]$Model = "qwen3.5:9b",
  [switch]$NoShortcut
)
$ErrorActionPreference = "Stop"
$Root = Split-Path -Parent (Split-Path -Parent $MyInvocation.MyCommand.Path)
Set-Location $Root

function Step($m) { Write-Host "  > $m" -ForegroundColor Cyan }
function Have($cmd) { [bool](Get-Command $cmd -ErrorAction SilentlyContinue) }
function Refresh-Path {
  $env:Path = [Environment]::GetEnvironmentVariable("Path", "Machine") + ";" + [Environment]::GetEnvironmentVariable("Path", "User")
}
function Winget($id) {
  if (-not (Have winget)) { throw "winget is not available. Install $id by hand and run this again." }
  winget install --id $id -e --silent --accept-package-agreements --accept-source-agreements | Out-Host
  Refresh-Path
}

Step "PHP"
if (-not (Have php)) { Winget "PHP.PHP.8.3" }
if (-not (Have php)) { throw "PHP was installed but is not on PATH yet. Open a new terminal and run this again." }
$ini = (php -r "echo php_ini_loaded_file() ?: '';")
if (-not $ini) {
  $dir = Split-Path -Parent (Get-Command php).Source
  $dev = Join-Path $dir "php.ini-development"
  if (Test-Path $dev) { $ini = Join-Path $dir "php.ini"; Copy-Item $dev $ini }
}
if ($ini) {
  $text = Get-Content $ini -Raw
  foreach ($ext in "pdo_sqlite", "sqlite3", "mbstring", "openssl", "curl", "fileinfo", "sodium") {
    $text = $text -replace "(?m)^;\s*extension\s*=\s*$ext\s*$", "extension=$ext"
  }
  $text = $text -replace "(?m)^;\s*extension_dir\s*=\s*`"ext`"", 'extension_dir = "ext"'
  Set-Content -Path $ini -Value $text -NoNewline
}
php -r "exit(extension_loaded('pdo_sqlite') && extension_loaded('mbstring') ? 0 : 1);"
if ($LASTEXITCODE -ne 0) { throw "PHP is missing pdo_sqlite or mbstring. Enable them in $ini." }

Step "Ollama"
if (-not (Have ollama)) { Winget "Ollama.Ollama" }
try { Invoke-RestMethod "http://127.0.0.1:11434/api/tags" -TimeoutSec 3 | Out-Null }
catch { Start-Process ollama -ArgumentList "serve" -WindowStyle Hidden; Start-Sleep 3 }
$tags = (Invoke-RestMethod "http://127.0.0.1:11434/api/tags").models.name
if ($tags -notcontains $Model) { Step "Downloading $Model (several GB)"; ollama pull $Model }

Step "Node.js (WhatsApp live sync)"
if (-not (Have node)) {
  try { Winget "OpenJS.NodeJS.LTS" } catch { Write-Host "    Skipped: $_ (everything except live sync still works)" -ForegroundColor Yellow }
}

Step "Configuration"
if (-not (Test-Path ".env")) {
  Copy-Item ".env.example" ".env"
  (Get-Content ".env") -replace "^LLM_MODEL=.*", "LLM_MODEL=$Model" | Set-Content ".env"
}
php bin/chatmind migrate | Out-Host

if (-not $NoShortcut) {
  Step "Desktop shortcut"
  $lnk = Join-Path ([Environment]::GetFolderPath("Desktop")) "ChatMind.lnk"
  $s = (New-Object -ComObject WScript.Shell).CreateShortcut($lnk)
  $s.TargetPath = Join-Path $Root "ChatMind.cmd"
  $s.WorkingDirectory = $Root
  $s.IconLocation = "$env:SystemRoot\System32\shell32.dll,13"
  $s.Description = "Start ChatMind and open it in the browser"
  $s.Save()
}

Write-Host ""
Write-Host "  ChatMind is ready. Double-click ChatMind on the desktop, or run ChatMind.cmd." -ForegroundColor Green
php bin/chatmind doctor
