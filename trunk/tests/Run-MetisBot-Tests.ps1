param(
    [Parameter(Mandatory = $false)]
    [string]$PluginRoot = (Split-Path -Parent $PSScriptRoot)
)

$ErrorActionPreference = 'Stop'
$TestFile = Join-Path $PluginRoot 'tests\run.php'
if (-not (Test-Path -LiteralPath $TestFile)) {
    throw "MetisBot test runner not found: $TestFile"
}

$Php = Get-Command php -ErrorAction SilentlyContinue
if (-not $Php) {
    throw 'php CLI was not found in PATH.'
}

$Node = Get-Command node -ErrorAction SilentlyContinue
if (-not $Node) {
    throw 'node was not found in PATH. The full MetisBot regression gate requires JavaScript tests.'
}

& $Php.Source $TestFile
if ($LASTEXITCODE -ne 0) {
    exit $LASTEXITCODE
}
