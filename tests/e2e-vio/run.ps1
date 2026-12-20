# Runs the vio-driver end-to-end scenario against a fresh copy of the sample project.
# Needs a ZTS PHP with ext-vio and ext-parallel (see php-bin-vio/README.md). Pass -Php to choose it.
param(
    [string] $Php = 'C:\php\php.exe',
    [string] $PhpIni = '',
    [string] $Work = 'E:\ClaudeTemp\e2e-vio',
    [switch] $Visible,
    [string] $Scenario = 'happy-path',
    # The application to run: the repository, or the app folder `native:vio:build` assembled.
    [string] $App = ''
)
$ErrorActionPreference = 'Stop'
# A visible window would open real modal dialogs, which no script can answer.
if ($Visible -and $Scenario -eq 'native-dialogs') { throw 'native-dialogs runs headless only' }
$repo = Resolve-Path "$PSScriptRoot\..\.."
# The installed package, else a checkout next to the editor.
$appDir = if ($App) { Resolve-Path $App } else { $repo }
$driver = "$appDir\vendor\phpolygon\nativephp-vio\bin\nativephp-vio"
if (-not $App -and -not (Test-Path $driver)) { $driver = Resolve-Path "$repo\..\nativephp-vio\bin\nativephp-vio" }

foreach ($old in "$Work\project", "$Work\data", "$Work\driver.log") {
    if (Test-Path $old) { Remove-Item $old -Recurse -Force }
}
New-Item -ItemType Directory -Force "$Work\project", "$Work\data" | Out-Null
Copy-Item "$repo\tests\e2e\fixtures\sample-project\*" "$Work\project" -Recurse
$env:VIO_E2E_PROJECT = "$Work\project"
# A window under test announces itself here only, never where a real MCP client would find it.
$env:NATIVEPHP_VIO_BRIDGE_DIR = "$Work\bridge"
Remove-Item "$Work\bridge", "$Work\window-ready", "$Work\other-project" -Recurse -Force -ErrorAction SilentlyContinue
# A fresh webview profile per run: localStorage (scene mode, panel layout) must not leak between runs.
# The previous run's webview processes may still hold their profile for a moment, so old ones are removed
# when possible and never reused.
Remove-Item "$Work\profiles" -Recurse -Force -ErrorAction SilentlyContinue
$env:VIO_WEBVIEW2_USER_DATA = "$Work\profiles\$([guid]::NewGuid().ToString('N').Substring(0, 8))"

if ($Scenario -eq 'live-mcp') {
    # This script starts the window itself and drives it through the MCP stdio server.
    $args = @()
    if ($PhpIni) { $args += '-c', $PhpIni }
    $args += "$repo\tests\e2e-vio\live-mcp.php", "$repo", "$driver", $Work
    if ($PhpIni) { $args += $PhpIni }
    & $Php @args
    exit $LASTEXITCODE
}

$args = @()
if ($PhpIni) { $args += '-c', $PhpIni }
$args += $driver, $appDir,"--scenario=$repo\tests\e2e-vio\$Scenario.php", "--data-dir=$Work\data", "--log=$Work\driver.log", '--debug'
if (-not $Visible) { $args += '--headless' }
& $Php @args
exit $LASTEXITCODE
