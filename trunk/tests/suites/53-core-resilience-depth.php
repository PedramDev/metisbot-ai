<?php
require_once __DIR__.'/../harness/load-plugin.php';

function crd_reset() {
    metisbot_test_reset_all();
    metisbot_test_options();
}

function crd_capture(callable $fn) {
    $noise = array();
    set_error_handler(function ($severity, $message, $file, $line) use (&$noise) {
        $noise[] = $message . ' @ ' . basename($file) . ':' . $line;
        return true;
    });
    try {
        $result = $fn();
    } finally {
        restore_error_handler();
    }
    return array($result, $noise);
}

function crd_build_tree() {
    $dir = sys_get_temp_dir() . '/metisbot-core-resilience-' . bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);
    file_put_contents($dir . '/metisbot-ai.php', "<?php\n/**\n * Plugin Name: Core Resilience Fixture\n * Version: 1.9.5\n */\n");
    file_put_contents($dir . '/payload.php', "<?php return true;\n");
    $manifest = array(
        'version' => '1.9.5',
        'algorithm' => 'sha256',
        'files' => array(
            'metisbot-ai.php' => hash_file('sha256', $dir . '/metisbot-ai.php'),
            'payload.php' => hash_file('sha256', $dir . '/payload.php'),
        ),
    );
    file_put_contents($dir . '/metisbot-ai-manifest.json', wp_json_encode($manifest));
    return $dir;
}

function crd_remove_tree($dir) {
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

test_case('circuit breaker normalizes corrupt persisted state to a closed bounded schema', function () {
    crd_reset();
    metisbot_test_set_owned(MetisBot_AI_Circuit_Breaker::OPTION_NAME, array(
        'state' => array('open'),
        'reason' => array('bad'),
        'failureStreak' => array(99),
        'openCount' => (object) array('x' => 1),
        'openUntil' => array(time() + 9999),
        'lastFailureAt' => array(time()),
        'lastSuccessAt' => new stdClass(),
        'lastHttpStatus' => array(503),
        'lastError' => array('secret'),
    ), false);
    list($state, $noise) = crd_capture(function () { return MetisBot_AI_Circuit_Breaker::get_state(); });
    assert_count(0, $noise);
    assert_same('closed', $state['state']);
    assert_same('healthy', $state['reason']);
    foreach (array('failureStreak','openCount','openUntil','lastFailureAt','lastSuccessAt','lastHttpStatus') as $key) {
        assert_same(0, $state[$key], $key);
    }
    assert_same('', $state['lastError']);
    $gate = MetisBot_AI_Circuit_Breaker::before_request();
    assert_true($gate['allowed']);
    assert_same('closed', $gate['state']);
});

test_case('circuit breaker public API is warning-free for container inputs and never records Array text', function () {
    crd_reset();
    list($result, $noise) = crd_capture(function () {
        return MetisBot_AI_Circuit_Breaker::record_failure(array(503), array(true), array('secret'), array('probeToken' => array('bad')));
    });
    assert_count(0, $noise);
    assert_false($result['transient']);
    assert_same('', $result['state']['lastError']);
    assert_false(MetisBot_AI_Circuit_Breaker::is_transient(array(503), array(true)));
    list($unused, $noise2) = crd_capture(function () {
        MetisBot_AI_Circuit_Breaker::record_success(array('probeToken' => array('bad')));
        return null;
    });
    assert_count(0, $noise2);
});

test_case('runtime diagnostics malformed public arguments are fail-safe and warning-free', function () {
    crd_reset();
    list($unused, $noise) = crd_capture(function () {
        MetisBot_AI_Runtime_Diagnostics::increment(array('sent'), array(1));
        MetisBot_AI_Runtime_Diagnostics::record_worker(array(12), array(
            'status' => array('completed'),
            'processed' => array(4),
            'sent' => new stdClass(),
            'failed' => array(1),
        ));
        MetisBot_AI_Runtime_Diagnostics::record_transport(array(8), array(true), array(503), array(true), array('secret'));
        MetisBot_AI_Runtime_Diagnostics::record_connection(array('verified'), array(200), array('reason'));
        return null;
    });
    assert_count(0, $noise);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(0, isset($snapshot['counters']['sent']) ? $snapshot['counters']['sent'] : 0);
    assert_same(0, $snapshot['worker']['lastProcessed']);
    assert_same(0, $snapshot['worker']['lastSent']);
    assert_same(0, $snapshot['transport']['lastHttpStatus']);
    assert_same('', $snapshot['transport']['lastTransientError']);
    assert_same('not_checked', $snapshot['connection']['status']);
    assert_same('', $snapshot['connection']['reason']);
});

test_case('runtime diagnostics snapshot repairs corrupt persisted schema without mutating types outward', function () {
    crd_reset();
    metisbot_test_set_owned(MetisBot_AI_Runtime_Diagnostics::OPTION_NAME, array(
        'windowStartedAt' => array(time()),
        'updatedAt' => new stdClass(),
        'counters' => array('sent' => array(99), 'failed' => '7'),
        'transport' => array(
            'count' => array(9),
            'success' => '3',
            'recentDurationsMs' => array(5, array(6), '7', new stdClass()),
            'lastTransientError' => array('secret'),
            'lastHttpStatus' => array(503),
        ),
        'worker' => array('runs' => array(2), 'lastSent' => '4'),
        'connection' => array('status' => array('verified'), 'checkedAtGmt' => array('x'), 'httpStatus' => array(200), 'reason' => array('ok')),
    ), false);
    list($snapshot, $noise) = crd_capture(function () { return MetisBot_AI_Runtime_Diagnostics::snapshot(); });
    assert_count(0, $noise);
    assert_same(0, $snapshot['windowStartedAt']);
    assert_same(0, $snapshot['updatedAt']);
    assert_same(0, $snapshot['counters']['sent']);
    assert_same(7, $snapshot['counters']['failed']);
    assert_same(0, $snapshot['transport']['count']);
    assert_same(3, $snapshot['transport']['success']);
    assert_same(array(5, 7), $snapshot['transport']['recentDurationsMs']);
    assert_same('', $snapshot['transport']['lastTransientError']);
    assert_same(0, $snapshot['transport']['lastHttpStatus']);
    assert_same(0, $snapshot['worker']['runs']);
    assert_same(4, $snapshot['worker']['lastSent']);
    assert_same('not_checked', $snapshot['connection']['status']);
    assert_same('', $snapshot['connection']['checkedAtGmt']);
    assert_same(0, $snapshot['connection']['httpStatus']);
});

test_case('lock API rejects malformed names tokens and ttl without warnings or orphan options', function () {
    crd_reset();
    list($badAcquire, $noise1) = crd_capture(function () { return MetisBot_AI_Lock::acquire(array('worker'), array(60)); });
    assert_false($badAcquire);
    assert_count(0, $noise1);
    assert_null($GLOBALS['wpdb']->sqlOption('_metisbot_ai_lock_array'));

    $token = MetisBot_AI_Lock::acquire('worker', 60);
    assert_true(is_string($token) && $token !== '');
    list($renew, $noise2) = crd_capture(function () { return MetisBot_AI_Lock::renew('worker', array('bad-token'), array(60)); });
    list($release, $noise3) = crd_capture(function () { return MetisBot_AI_Lock::release('worker', new stdClass()); });
    assert_false($renew);
    assert_false($release);
    assert_count(0, $noise2);
    assert_count(0, $noise3);
    assert_true(MetisBot_AI_Lock::release('worker', $token));
});

test_case('lock ignores corrupt persisted lease token and never casts containers', function () {
    crd_reset();
    $GLOBALS['wpdb']->sqlOption('_metisbot_ai_lock_bad', wp_json_encode(array(
        'token' => array('owner'),
        'expires_at' => array(time() + 60),
        'heartbeat_at' => array(time()),
    )));
    list($renew, $noise1) = crd_capture(function () { return MetisBot_AI_Lock::renew('bad', 'owner', 60); });
    list($release, $noise2) = crd_capture(function () { return MetisBot_AI_Lock::release('bad', 'owner'); });
    assert_false($renew);
    assert_false($release);
    assert_count(0, $noise1);
    assert_count(0, $noise2);
});

test_case('build integrity public API fails closed for non-scalar paths and versions without warnings', function () {
    crd_reset();
    list($state, $noise) = crd_capture(function () {
        return MetisBot_AI_Build_Integrity::evaluate(array('/plugin.php'), new stdClass(), array('1.9.5'), array('1.9.5'));
    });
    assert_count(0, $noise);
    assert_false($state['allMatch']);
    assert_same('—', $state['runtimeVersion']);
    assert_same('—', $state['fileVersion']);
    assert_same('—', $state['databaseVersion']);
    assert_same('', MetisBot_AI_Build_Integrity::read_plugin_version(array('/plugin.php')));
});

test_case('build integrity rejects malformed manifest scalar fields warning-free', function () {
    $dir = crd_build_tree();
    try {
        $manifest = json_decode(file_get_contents($dir . '/metisbot-ai-manifest.json'), true);
        $manifest['version'] = array('1.9.5');
        $manifest['algorithm'] = array('sha256');
        $manifest['files']['payload.php'] = array(str_repeat('a', 64));
        file_put_contents($dir . '/metisbot-ai-manifest.json', wp_json_encode($manifest));
        list($state, $noise) = crd_capture(function () use ($dir) {
            return MetisBot_AI_Build_Integrity::evaluate($dir . '/metisbot-ai.php', $dir, '1.9.5', '1.9.5');
        });
        assert_count(0, $noise);
        assert_false($state['allMatch']);
        assert_false($state['filesMatch']);
        assert_same('—', $state['manifestVersion']);
        assert_true(in_array('metisbot-ai-manifest.json', $state['changedFiles'], true));
    } finally {
        crd_remove_tree($dir);
    }
});

test_case('build integrity rejects non-scalar expected file hashes warning-free', function () {
    $dir = crd_build_tree();
    try {
        $manifest = json_decode(file_get_contents($dir . '/metisbot-ai-manifest.json'), true);
        $manifest['files']['payload.php'] = array(str_repeat('a', 64));
        file_put_contents($dir . '/metisbot-ai-manifest.json', wp_json_encode($manifest));
        list($state, $noise) = crd_capture(function () use ($dir) {
            return MetisBot_AI_Build_Integrity::evaluate($dir . '/metisbot-ai.php', $dir, '1.9.5', '1.9.5');
        });
        assert_count(0, $noise);
        assert_false($state['allMatch']);
        assert_false($state['filesMatch']);
        assert_true(in_array('payload.php', $state['changedFiles'], true));
    } finally {
        crd_remove_tree($dir);
    }
});

test_case('build integrity current rejects corrupt persisted db version without leaking Array text', function () {
    crd_reset();
    metisbot_test_set_owned(MetisBot_AI_Build_Integrity::DB_VERSION_OPTION, array('1.9.8'), false);
    list($state, $noise) = crd_capture(function () { return MetisBot_AI_Build_Integrity::current('1.9.8'); });
    assert_count(0, $noise);
    assert_false($state['versionsMatch']);
    assert_same('—', $state['databaseVersion']);
});

test_case('new core normalization helpers have direct boundary coverage', function () {
    crd_reset();
    assert_same(503, invoke_private_static('MetisBot_AI_Circuit_Breaker', 'safe_int', array('503')));
    assert_same(0, invoke_private_static('MetisBot_AI_Circuit_Breaker', 'safe_int', array(array(503))));
    assert_same(60, invoke_private_static('MetisBot_AI_Lock', 'safe_ttl', array(array(5))));
    assert_same(10, invoke_private_static('MetisBot_AI_Lock', 'safe_ttl', array(1)));
    assert_same(12, invoke_private_static('MetisBot_AI_Runtime_Diagnostics', 'safe_int', array('12')));
    assert_same(0, invoke_private_static('MetisBot_AI_Runtime_Diagnostics', 'safe_int', array(array(12))));
    $normalized = invoke_private_static('MetisBot_AI_Runtime_Diagnostics', 'normalize_snapshot', array(array(
        'connection' => array('status' => 'verified', 'httpStatus' => '200'),
        'transport' => array('recentDurationsMs' => array('1', array(2), 3)),
    )));
    assert_same('verified', $normalized['connection']['status']);
    assert_same(200, $normalized['connection']['httpStatus']);
    assert_same(array(1, 3), $normalized['transport']['recentDurationsMs']);
});

exit(run_registered_tests());
