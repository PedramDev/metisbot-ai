<?php
$root = dirname(__DIR__, 2);
$main = $root . '/metisbot-ai.php';
$source = is_file($main) ? file_get_contents($main) : '';
if (!is_string($source) || !preg_match('/^[ \t\/*#@]*Version:\s*([^\r\n]+)/mi', $source, $m)) {
    fwrite(STDERR, "Cannot determine plugin version.\n");
    exit(2);
}
$version = trim($m[1]);
$rootReal = realpath($root);
if ($rootReal === false) {
    fwrite(STDERR, "Plugin root not found.\n");
    exit(2);
}
$rootReal = rtrim(str_replace('\\', '/', $rootReal), '/') . '/';
$files = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $info) {
    if (!$info->isFile() || $info->isLink()) {
        continue;
    }
    $real = $info->getRealPath();
    if ($real === false) {
        continue;
    }
    $real = str_replace('\\', '/', $real);
    if (strpos($real, $rootReal) !== 0) {
        continue;
    }
    $relative = substr($real, strlen($rootReal));
    if ($relative === 'metisbot-ai-manifest.json' || strpos($relative, 'tests/') === 0) {
        continue;
    }
    $hash = hash_file('sha256', $real);
    if (!is_string($hash)) {
        fwrite(STDERR, "Cannot hash {$relative}.\n");
        exit(3);
    }
    $files[$relative] = strtolower($hash);
}
ksort($files, SORT_STRING);
$manifest = array(
    'version' => $version,
    'algorithm' => 'sha256',
    'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
    'files' => $files,
);
$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if (!is_string($json)) {
    fwrite(STDERR, "Cannot encode manifest.\n");
    exit(4);
}
file_put_contents($root . '/metisbot-ai-manifest.json', $json . "\n");
echo 'manifest_version=' . $version . "\n";
echo 'manifest_files=' . count($files) . "\n";
echo "RESULT=PASS\n";
