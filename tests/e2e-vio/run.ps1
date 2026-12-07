# Runs the vio-driver end-to-end scenario against a fresh copy of the sample project.
# Needs a ZTS PHP with ext-vio and ext-parallel (see php-bin-vio/README.md). Pass -Php to choose it.
param(
    [string] $Php = 'C:\php\php.exe',
    [string] $PhpIni = '',
    [string] $Work = 'E:\ClaudeTemp\e2e-vio',
    [switch] $Visible,
    [string] $Scenario = 'happy-path'
)
$ErrorActionPreference = 'Stop'
$repo = Resolve-Path "$PSScriptRoot\..\.."
$driver = Resolve-Path "$repo\..\nativephp-vio\bin\nativephp-vio"

foreach ($old in "$Work\project", "$Work\data", "$Work\driver.log") {
    if (Test-Path $old) { Remove-Item $old -Recurse -Force }
}
New-Item -ItemType Directory -Force "$Work\project", "$Work\data" | Out-Null
Copy-Item "$repo\tests\e2e\fixtures\sample-project\*" "$Work\project" -Recurse
$env:VIO_E2E_PROJECT = "$Work\project"
# A fresh webview profile per run: localStorage (scene mode, panel layout) must not leak between runs.
# The previous run's webview processes may still hold their profile for a moment, so old ones are removed
# when possible and never reused.
Remove-Item "$Work\profiles" -Recurse -Force -ErrorAction SilentlyContinue
$env:VIO_WEBVIEW2_USER_DATA = "$Work\profiles\$([guid]::NewGuid().ToString('N').Substring(0, 8))"

$args = @()
if ($PhpIni) { $args += '-c', $PhpIni }
$args += $driver, $repo, "--scenario=$repo\tests\e2e-vio\$Scenario.php", "--data-dir=$Work\data", "--log=$Work\driver.log", '--debug'
if (-not $Visible) { $args += '--headless' }
& $Php @args
exit $LASTEXITCODE
