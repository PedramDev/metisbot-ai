# Builds the installable plugin ZIP (for WordPress.org SVN and for upload from the MetisBot panel).
#
#   pwsh -File tools\Build-PluginZip.ps1 [-Php C:\wamp64\bin\php\php8.3.14\php.exe] [-AllowDirty]
#
# - Refuses to build from uncommitted trunk/ changes unless -AllowDirty.
# - Verifies trunk/metisbot-ai-manifest.json against the files (SHA-256 of exact bytes).
# - Packs trunk/ without tests/ as metisbot-ai/ into dist/metisbot-ai-<version>.zip and writes .sha256.
param(
    [string]$Php = 'C:\wamp64\bin\php\php8.3.14\php.exe',
    [switch]$AllowDirty
)
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$trunk = Join-Path $repo 'trunk'

if (-not $AllowDirty) {
    $dirty = git -C $repo status --porcelain -- trunk
    if ($dirty) { throw "trunk/ has uncommitted changes; commit first or pass -AllowDirty." }
}

$manifestPath = Join-Path $trunk 'metisbot-ai-manifest.json'
$manifest = Get-Content $manifestPath -Raw | ConvertFrom-Json
$version = [string]$manifest.version
$header = Select-String -Path (Join-Path $trunk 'metisbot-ai.php') -Pattern '^\s*\*\s*Version:\s*(\S+)' | Select-Object -First 1
if (-not $header -or $header.Matches[0].Groups[1].Value -ne $version) { throw "Manifest version $version does not match the plugin header." }

$bad = @()
foreach ($p in $manifest.files.PSObject.Properties) {
    $file = Join-Path $trunk $p.Name
    if (-not (Test-Path $file)) { $bad += "missing $($p.Name)"; continue }
    $hash = (Get-FileHash -Algorithm SHA256 $file).Hash.ToLowerInvariant()
    if ($hash -ne $p.Value) { $bad += "changed $($p.Name)" }
}
$shipped = Get-ChildItem $trunk -Recurse -File | Where-Object { $_.FullName -notmatch '[\\/]tests[\\/]' -and $_.Name -ne 'metisbot-ai-manifest.json' } |
    ForEach-Object { $_.FullName.Substring($trunk.Length + 1).Replace('\', '/') }
foreach ($f in $shipped) { if (-not $manifest.files.PSObject.Properties[$f]) { $bad += "unlisted $f" } }
if ($bad.Count) { throw "Manifest check failed:`n$($bad -join "`n")" }

$stage = Join-Path ([IO.Path]::GetTempPath()) ("metisbot-ai-build-" + [guid]::NewGuid().ToString('N'))
$pluginDir = Join-Path $stage 'metisbot-ai'
New-Item -ItemType Directory -Force $pluginDir | Out-Null
try {
    foreach ($f in $shipped + 'metisbot-ai-manifest.json') {
        $dst = Join-Path $pluginDir $f
        New-Item -ItemType Directory -Force (Split-Path -Parent $dst) | Out-Null
        Copy-Item (Join-Path $trunk $f) $dst
    }
    $dist = Join-Path $repo 'dist'
    New-Item -ItemType Directory -Force $dist | Out-Null
    $zip = Join-Path $dist "metisbot-ai-$version.zip"
    if (Test-Path $zip) { Remove-Item $zip }
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [IO.Compression.ZipFile]::CreateFromDirectory($stage, $zip, [IO.Compression.CompressionLevel]::Optimal, $false)
    # ZipFile on Windows writes backslashes on older runtimes; normalize entry names to forward slashes.
    $archive = [IO.Compression.ZipFile]::Open($zip, 'Update')
    try {
        foreach ($entry in @($archive.Entries)) {
            if ($entry.FullName.Contains('\')) {
                $new = $archive.CreateEntry($entry.FullName.Replace('\', '/'))
                $in = $entry.Open(); $out = $new.Open(); $in.CopyTo($out); $in.Dispose(); $out.Dispose(); $entry.Delete()
            }
        }
    } finally { $archive.Dispose() }
    $sha = (Get-FileHash -Algorithm SHA256 $zip).Hash.ToLowerInvariant()
    "$sha  metisbot-ai-$version.zip" | Set-Content -NoNewline -Encoding ascii "$zip.sha256"
    & $Php -l (Join-Path $pluginDir 'metisbot-ai.php') | Out-Null
    "RESULT=PASS version=$version files=$($shipped.Count + 1) zip=$zip sha256=$sha"
} finally {
    Remove-Item -Recurse -Force $stage -ErrorAction SilentlyContinue
}
