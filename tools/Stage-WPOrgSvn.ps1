# Stages a release into a local checkout of the WordPress.org SVN repository. It never commits and never talks to the network.
#
#   pwsh -File tools\Stage-WPOrgSvn.ps1 -SvnDir C:\svn\metisbot-ai [-Zip dist\metisbot-ai-2.3.1.zip] [-IncludeAssets]
#
# - -SvnDir must be a working copy of https://plugins.svn.wordpress.org/<slug>/ (it has .svn, trunk/, tags/).
# - Mirrors the built ZIP (tools\Build-PluginZip.ps1) into trunk/: same files, same bytes, nothing from tests/.
#   Files that are no longer in the ZIP are deleted from trunk/; .svn folders are never touched.
# - With -IncludeAssets copies the banners, icons and screenshots from assets/ into the SVN assets/ folder.
#   Placeholder images (the files shipped with the repository) are refused.
# - Refuses when tags/<version> already exists: a released version can never be changed.
# - Prints the commit and tag steps for TortoiseSVN and for the svn command line. The owner runs them.
param(
    [Parameter(Mandatory)][string]$SvnDir,
    [string]$Zip,
    [switch]$IncludeAssets
)
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot

if (-not (Test-Path (Join-Path $SvnDir '.svn'))) { throw "$SvnDir is not an SVN working copy (no .svn folder). Check out https://plugins.svn.wordpress.org/<slug>/ first." }
$trunk = Join-Path $SvnDir 'trunk'
$tags = Join-Path $SvnDir 'tags'
$svnAssets = Join-Path $SvnDir 'assets'
foreach ($d in $trunk, $tags, $svnAssets) { New-Item -ItemType Directory -Force $d | Out-Null }

if (-not $Zip) {
    $Zip = Get-ChildItem (Join-Path $repo 'dist') -Filter 'metisbot-ai-*.zip' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime -Descending | Select-Object -First 1 -ExpandProperty FullName
    if (-not $Zip) { throw 'No ZIP in dist\. Run tools\Build-PluginZip.ps1 first.' }
}
$shaFile = "$Zip.sha256"
if (Test-Path $shaFile) {
    $expected = ((Get-Content $shaFile -Raw).Trim() -split '\s+')[0]
    $actual = (Get-FileHash -Algorithm SHA256 $Zip).Hash.ToLowerInvariant()
    if ($expected -ne $actual) { throw "ZIP checksum does not match $shaFile." }
}

$stage = Join-Path ([IO.Path]::GetTempPath()) ('metisbot-ai-svn-' + [guid]::NewGuid().ToString('N'))
try {
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [IO.Compression.ZipFile]::ExtractToDirectory($Zip, $stage)
    $src = Join-Path $stage 'metisbot-ai'
    if (-not (Test-Path (Join-Path $src 'metisbot-ai.php'))) { throw 'The ZIP does not contain metisbot-ai/metisbot-ai.php.' }

    $header = Select-String -Path (Join-Path $src 'metisbot-ai.php') -Pattern '^\s*\*\s*Version:\s*(\S+)' | Select-Object -First 1
    $version = $header.Matches[0].Groups[1].Value
    $stable = Select-String -Path (Join-Path $src 'readme.txt') -Pattern '^Stable tag:\s*(\S+)' | Select-Object -First 1
    if (-not $stable -or $stable.Matches[0].Groups[1].Value -ne $version) { throw "readme.txt Stable tag does not match the plugin version $version." }
    if (Test-Path (Join-Path $tags $version)) { throw "tags/$version already exists in the SVN checkout. Bump the version; released tags are never changed." }

    # Mirror: delete what the ZIP no longer has, then copy every file.
    $wanted = @{}
    Get-ChildItem $src -Recurse -File | ForEach-Object { $wanted[$_.FullName.Substring($src.Length + 1)] = $_.FullName }
    $removed = @()
    Get-ChildItem $trunk -Recurse -File -Force | Where-Object { $_.FullName -notmatch '[\\/]\.svn([\\/]|$)' } | ForEach-Object {
        $rel = $_.FullName.Substring($trunk.Length + 1)
        if (-not $wanted.ContainsKey($rel)) { Remove-Item -LiteralPath $_.FullName -Force; $removed += $rel }
    }
    Get-ChildItem $trunk -Recurse -Directory -Force | Where-Object { $_.FullName -notmatch '[\\/]\.svn([\\/]|$)' } |
        Sort-Object { $_.FullName.Length } -Descending |
        Where-Object { -not (Get-ChildItem -LiteralPath $_.FullName -Force | Where-Object { $_.Name -ne '.svn' }) } |
        ForEach-Object { Remove-Item -LiteralPath $_.FullName -Recurse -Force }
    foreach ($rel in $wanted.Keys) {
        $dst = Join-Path $trunk $rel
        New-Item -ItemType Directory -Force (Split-Path -Parent $dst) | Out-Null
        Copy-Item -LiteralPath $wanted[$rel] -Destination $dst -Force
    }

    if ($IncludeAssets) {
        # SHA-256 of the placeholder images that came with the repository (assets/ at commit 4fa1a76).
        $placeholders = @(
            '05409c269f539f94b30ad6ec39345492a0f6e53b8bf1d0fae76016d50a20ee2c', '31961fbe874a8f272b33165ac30e502e3657e9d3e8cd1833ae20f11dd173e64c',
            '091bded39d6c164ec80593fef8c4aa6257a646df22c524e5642ba233d96f9829', '8e9bec5bbae96121e5cd5f88c9c6ab02c2cdea74f843d06af34f5bf844b3879c',
            'e59ee912ad938a82e0247df6b36296e3fc1607e29a0e508898b83a131ac3ed07', '66a8d2cb9351f07255f6d7f6f44070608fcb8e1fea87993c0edf63dc90a856eb',
            '42bb121ef3436e131b851956aa4f71005dce8fcb337a5c1055074ece35b17bf0', '1ee71793b36d629d1ce3b9e6d23c1d0b8ee55eff93a55372e2387762d0b73ba9',
            '67832f36c1776d1ffb102239fddddab18d2547fdf534a89f0802a5bbe28c6dd6', 'b33c062e5cee50ca50b18c05838e46d7a904a68995202106185051721afcb93b',
            'e604438e7a82a02f8c33b896d0df14568bff9c6fa0f2bdb19b16562159057017'
        )
        $images = Get-ChildItem (Join-Path $repo 'assets') -File | Where-Object { $_.Name -cmatch '^(banner-(772x250|1544x500)|icon-(128x128|256x256)|screenshot-\d+)(-(rtl|[a-z]{2,3}(_[A-Z]{2})?))?\.(png|jpg|gif)$|^icon\.svg$' }
        $bad = $images | Where-Object { $placeholders -contains (Get-FileHash -Algorithm SHA256 $_.FullName).Hash.ToLowerInvariant() }
        if ($bad) { throw "Placeholder images are still in assets/: $($bad.Name -join ', '). Replace them first, or run without -IncludeAssets." }
        foreach ($img in $images) { Copy-Item -LiteralPath $img.FullName -Destination (Join-Path $svnAssets $img.Name) -Force }
        "assets: copied $($images.Count) file(s)"
    }

    "trunk: $($wanted.Count) file(s) from $(Split-Path -Leaf $Zip); removed $($removed.Count): $($removed -join ', ')"
    ''
    'Next steps (the owner runs them; nothing has been committed):'
    "  TortoiseSVN: right-click $SvnDir > SVN Commit..., tick 'Show unversioned files', select all new files (Add) and"
    "               missing files (Delete), message 'Release $version'. Then right-click trunk > TortoiseSVN > Branch/tag...,"
    "               To path: /tags/$version, message 'Tag $version'."
    '  svn command line:'
    "    svn add --force `"$trunk`" `"$svnAssets`"; svn status `"$SvnDir`"  (run 'svn delete' for each '!' line)"
    "    svn commit `"$SvnDir`" -m `"Release $version`""
    "    svn copy `"$trunk`" `"$tags\$version`"; svn commit `"$SvnDir`" -m `"Tag $version`""
    "RESULT=STAGED version=$version"
} finally {
    Remove-Item -Recurse -Force $stage -ErrorAction SilentlyContinue
}
