<?php
/**
 * Writes (default) or verifies (--check) the plugin -> backend contract fixture.
 *
 *   php trunk/tests/contract/generate-backend-contract.php           regenerate fixtures/plugin-requests.json
 *   php trunk/tests/contract/generate-backend-contract.php --check   rebuild in memory and diff against the committed file
 *
 * After regenerating, copy fixtures/plugin-requests.json to the backend repo:
 *   Tests/DeepSeekManualRAG.WooCommerce.RegressionTests/Fixtures/wordpress-plugin-requests.json
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/backend-contract-lib.php';

$check = in_array('--check', array_slice($argv, 1), true);

try {
    $fresh = mbc_build_fixture();
} catch (Throwable $e) {
    fwrite(STDERR, 'Fixture generation failed: ' . $e->getMessage() . "\n");
    echo "RESULT=FAIL\n";
    exit(1);
}

if ($check) {
    $problems = mbc_check(mbc_load_committed(), $fresh);
    echo 'requests=' . count($fresh['requests']) . "\n";
    if ($problems) {
        foreach ($problems as $problem) {
            echo 'DRIFT | ' . $problem . "\n";
        }
        echo "The plugin's requests no longer match the committed contract fixture.\n";
        echo "If the change is intended: regenerate (without --check), copy the fixture to the backend repo and run its contract test.\n";
        echo "RESULT=FAIL\n";
        exit(1);
    }
    echo "RESULT=PASS\n";
    exit(0);
}

if (!is_dir(mbc_fixture_dir()) && !mkdir(mbc_fixture_dir(), 0777, true)) {
    fwrite(STDERR, "Cannot create fixture directory.\n");
    exit(1);
}
file_put_contents(mbc_requests_fixture_path(), mbc_encode($fresh));
echo 'wrote=' . mbc_requests_fixture_path() . "\n";
echo 'requests=' . count($fresh['requests']) . "\n";
echo "RESULT=PASS\n";
exit(0);
