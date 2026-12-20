<?php
/**
 * MetisBot AI Connector full regression master gate.
 *
 * Executes every PHP suite in an isolated process, the admin JavaScript tests,
 * syntax validation for all distributed PHP/JavaScript files, and fails on
 * warnings/notices/deprecations emitted by the test processes.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$root = dirname(__DIR__);
$suiteDir = __DIR__ . '/suites';
$php = PHP_BINARY;

function master_run_process(array $command, $cwd)
{
    $descriptors = array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('pipe', 'w'),
    );
    $process = proc_open($command, $descriptors, $pipes, $cwd);
    if (!is_resource($process)) {
        return array('exit' => 127, 'stdout' => '', 'stderr' => 'Unable to start process.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return array('exit' => (int) $exit, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr);
}

function master_has_runtime_noise($text)
{
    return preg_match('/(?:PHP\s+)?(?:Warning|Notice|Deprecated|Fatal error|Parse error):/i', (string) $text) === 1;
}

function master_parse_summary($output)
{
    if (!preg_match('/tests=(\d+)\s+pass=(\d+)\s+fail=(\d+)\s+assertions=(\d+)/', (string) $output, $m)) {
        return null;
    }
    return array('tests' => (int) $m[1], 'pass' => (int) $m[2], 'fail' => (int) $m[3], 'assertions' => (int) $m[4]);
}

function master_find_binary($name)
{
    $paths = explode(PATH_SEPARATOR, (string) getenv('PATH'));
    $candidates = DIRECTORY_SEPARATOR === '\\' ? array($name . '.exe', $name . '.cmd', $name . '.bat', $name) : array($name);
    foreach ($paths as $dir) {
        foreach ($candidates as $candidate) {
            $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $candidate;
            if (is_file($path) && (DIRECTORY_SEPARATOR === '\\' || is_executable($path))) {
                return $path;
            }
        }
    }
    return '';
}

$failures = array();
$totalSuites = 0;
$totalTests = 0;
$totalAssertions = 0;

$suites = glob($suiteDir . '/*.php') ?: array();
sort($suites, SORT_STRING);
if (count($suites) < 20) {
    $failures[] = 'Expected at least 20 PHP regression suites; found ' . count($suites) . '.';
}

echo "=== METISBOT FULL REGRESSION ===\n";
echo 'php=' . PHP_VERSION . "\n";
echo 'suite_count=' . count($suites) . "\n";

foreach ($suites as $suite) {
    $name = basename($suite);
    echo "\n--- SUITE {$name} ---\n";
    $result = master_run_process(array($php, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=1', $suite), $root);
    echo $result['stdout'];
    if ($result['stderr'] !== '') {
        fwrite(STDERR, $result['stderr']);
    }
    $summary = master_parse_summary($result['stdout']);
    if ($summary !== null) {
        $totalSuites++;
        $totalTests += $summary['tests'];
        $totalAssertions += $summary['assertions'];
    } else {
        $failures[] = $name . ': missing parseable test summary.';
    }
    if ($result['exit'] !== 0) {
        $failures[] = $name . ': exit=' . $result['exit'] . '.';
    }
    if (master_has_runtime_noise($result['stdout'] . "\n" . $result['stderr'])) {
        $failures[] = $name . ': emitted PHP warning/notice/deprecation/fatal output.';
    }
    if ($summary !== null && ($summary['fail'] !== 0 || $summary['pass'] !== $summary['tests'])) {
        $failures[] = $name . ': suite summary is not fully PASS.';
    }
}

$node = master_find_binary('node');
echo "\n--- JAVASCRIPT REGRESSION ---\n";
if ($node === '') {
    $failures[] = 'node executable not found; JavaScript regression cannot be skipped in the full gate.';
} else {
    // 2.3.6: widget-boot.test.js covers assets/widget-boot.js (the loader added after the page's load event).
    foreach (array('admin.test.js', 'widget-boot.test.js') as $jsName) {
        $jsTest = __DIR__ . '/js/' . $jsName;
        $result = master_run_process(array($node, $jsTest), $root);
        echo $result['stdout'];
        if ($result['stderr'] !== '') fwrite(STDERR, $result['stderr']);
        $summary = master_parse_summary($result['stdout']);
        if ($summary === null) {
            $failures[] = $jsName . ': missing parseable test summary.';
        } else {
            $totalSuites++;
            $totalTests += $summary['tests'];
            $totalAssertions += $summary['assertions'];
            if ($summary['fail'] !== 0 || $summary['pass'] !== $summary['tests']) $failures[] = $jsName . ': suite summary is not fully PASS.';
        }
        if ($result['exit'] !== 0) $failures[] = $jsName . ': exit=' . $result['exit'] . '.';
    }

    foreach (array('assets/admin.js', 'assets/widget-boot.js') as $asset) {
        $syntax = master_run_process(array($node, '--check', $root . '/' . $asset), $root);
        if ($syntax['exit'] !== 0) {
            $failures[] = $asset . ' syntax check failed.';
            fwrite(STDERR, $syntax['stdout'] . $syntax['stderr']);
        } else {
            echo "PASS | " . $asset . " node --check\n";
        }
    }
}

// Syntax check every distributed PHP file, including test harnesses and standalone runners.
echo "\n--- PHP LINT ---\n";
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$phpFiles = array();
foreach ($iterator as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') continue;
    $phpFiles[] = $file->getPathname();
}
sort($phpFiles, SORT_STRING);
foreach ($phpFiles as $file) {
    $lint = master_run_process(array($php, '-l', $file), $root);
    if ($lint['exit'] !== 0 || master_has_runtime_noise($lint['stdout'] . $lint['stderr'])) {
        $failures[] = 'PHP lint failed: ' . substr($file, strlen($root) + 1);
        fwrite(STDERR, $lint['stdout'] . $lint['stderr']);
    }
}
echo 'php_lint_files=' . count($phpFiles) . "\n";
if (!$failures) echo "PASS | all PHP files lint clean\n";

// Whitespace hygiene catches packaging mistakes that are otherwise invisible to runtime tests.
echo "\n--- SOURCE HYGIENE ---\n";
$whitespace = array();
foreach ($iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!$file->isFile()) continue;
    $ext = strtolower($file->getExtension());
    if (!in_array($ext, array('php','js','css','md','json','ps1','txt'), true)) continue;
    $lines = @file($file->getPathname());
    if (!is_array($lines)) { $whitespace[] = substr($file->getPathname(), strlen($root) + 1) . ':unreadable'; continue; }
    foreach ($lines as $i => $line) {
        $lineNoEol = rtrim($line, "\r\n");
        if (preg_match('/[ \t]+$/', $lineNoEol)) { $whitespace[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($i + 1); if (count($whitespace) >= 20) break 2; }
    }
}
if ($whitespace) $failures[] = 'Trailing whitespace: ' . implode(', ', $whitespace);
else echo "PASS | no trailing whitespace\n";

echo "\n=== MASTER SUMMARY ===\n";
echo 'suites=' . $totalSuites . ' tests=' . $totalTests . ' assertions=' . $totalAssertions . ' failures=' . count($failures) . "\n";
if ($failures) {
    foreach ($failures as $failure) echo 'FAIL | ' . $failure . "\n";
    echo "RESULT=FAIL\n";
    exit(1);
}
echo "RESULT=PASS\n";
exit(0);
