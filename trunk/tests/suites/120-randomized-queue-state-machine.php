<?php
require_once __DIR__.'/../harness/load-plugin.php';

function rqsm_reset()
{
    metisbot_test_reset_all();
    metisbot_test_options(array(
        'self_runner_enabled' => '0',
        'webhook_debounce_seconds' => '0',
        'webhook_worker_batch_size' => '10',
        'webhook_max_attempts' => '4',
    ));
    for ($id = 1; $id <= 12; $id++) {
        metisbot_test_wp_post($id, 'product');
        $GLOBALS['wc_products'][$id] = new WC_Product($id);
    }
}

function rqsm_enqueue($id, $seq)
{
    return MetisBot_AI_Webhook_Store::enqueue_product_event(
        'product.updated',
        $id,
        'randomized-state-machine',
        array(
            'id' => $id,
            'name' => 'Product '.$id.' / '.$seq,
            'permalink' => 'https://shop.example.test/p/'.$id,
            'sequence' => $seq,
        )
    );
}

function rqsm_make_pending_due()
{
    foreach ($GLOBALS['wpdb']->queue as &$row) {
        if (($row['status'] ?? '') === 'pending') {
            $row['available_at_gmt'] = gmdate('Y-m-d H:i:s', time() - 1);
        }
    }
    unset($row);
}

function rqsm_assert_invariants($step)
{
    $dedupe = array();
    $ids = array();
    $max_cursor = 0;
    foreach ((array) $GLOBALS['wpdb']->queue as $row) {
        $key = (string) ($row['dedupe_key'] ?? '');
        $id = (int) ($row['id'] ?? 0);
        $cursor = (int) ($row['event_cursor'] ?? 0);
        $status = (string) ($row['status'] ?? '');
        assert_true($key !== '', 'step '.$step.' empty dedupe key');
        assert_true(!isset($dedupe[$key]), 'step '.$step.' duplicate dedupe '.$key);
        assert_true($id > 0 && !isset($ids[$id]), 'step '.$step.' invalid/duplicate row id');
        assert_true($cursor > 0, 'step '.$step.' non-positive cursor');
        assert_true(in_array($status, array('pending','processing','sent','failed'), true), 'step '.$step.' invalid status '.$status);
        $dedupe[$key] = true;
        $ids[$id] = true;
        $max_cursor = max($max_cursor, $cursor);

        $payload = json_decode((string) ($row['payload'] ?? ''), true);
        assert_true(is_array($payload), 'step '.$step.' payload must remain JSON object');
        assert_same($cursor, (int) ($payload['cursor'] ?? 0), 'step '.$step.' payload cursor must match authoritative cursor');
        assert_same((string) ($row['event_name'] ?? ''), (string) ($payload['event'] ?? ''), 'step '.$step.' payload event must match authoritative event');

        assert_true(isset($GLOBALS['wpdb']->sync[$key]), 'step '.$step.' queue row must own sync state');
        $sync = $GLOBALS['wpdb']->sync[$key];
        assert_same($cursor, (int) ($sync['last_cursor'] ?? 0), 'step '.$step.' sync cursor must match queue cursor');
        $sync_status = (string) ($sync['status'] ?? '');
        if ($status === 'pending') {
            assert_same('queued', $sync_status, 'step '.$step.' pending must map to queued sync');
            assert_true(empty($row['locked_until_gmt']), 'step '.$step.' pending row cannot retain lease');
        } elseif ($status === 'processing') {
            assert_same('sending', $sync_status, 'step '.$step.' processing must map to sending sync');
            assert_true(!empty($row['locked_until_gmt']), 'step '.$step.' processing row requires lease');
        } elseif ($status === 'failed') {
            assert_same('failed', $sync_status, 'step '.$step.' failed must map to failed sync');
            assert_true(empty($row['locked_until_gmt']), 'step '.$step.' failed row cannot retain lease');
        } else {
            assert_true(in_array($sync_status, array('synced','dropped'), true), 'step '.$step.' sent must close sync state');
            assert_true(empty($row['locked_until_gmt']), 'step '.$step.' sent row cannot retain lease');
        }
    }
    $allocated = MetisBot_AI_Storage::counter_get(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY, 0);
    assert_true($allocated >= $max_cursor, 'step '.$step.' allocator cannot trail durable queue cursor');
}

test_case('seeded randomized queue state machine preserves latest-wins sync lease and cursor invariants', function () {
    rqsm_reset();
    mt_srand(196096);
    $seq = 0;
    for ($step = 1; $step <= 300; $step++) {
        $op = mt_rand(0, 9);
        $id = mt_rand(1, 12);
        if ($op <= 3) {
            $seq++;
            assert_true(rqsm_enqueue($id, $seq), 'enqueue failed at step '.$step);
        } elseif ($op === 4) {
            rqsm_make_pending_due();
            $GLOBALS['wp_remote_handler'] = fn($u, $a) => metisbot_test_http_response(204, '');
            $r = MetisBot_AI_Webhook_Store::run_worker('random-success');
            assert_true(is_array($r) && isset($r['success']), 'worker result schema missing at step '.$step);
        } elseif ($op === 5) {
            rqsm_make_pending_due();
            $GLOBALS['wp_remote_handler'] = fn($u, $a) => metisbot_test_http_response(503, 'temporary');
            $r = MetisBot_AI_Webhook_Store::run_worker('random-transient');
            assert_true(is_array($r) && isset($r['success']), 'worker result schema missing at step '.$step);
            rqsm_make_pending_due();
        } elseif ($op === 6) {
            rqsm_make_pending_due();
            $GLOBALS['wp_remote_handler'] = fn($u, $a) => metisbot_test_http_response(401, 'unauthorized');
            $r = MetisBot_AI_Webhook_Store::run_worker('random-terminal');
            assert_true(is_array($r) && isset($r['success']), 'worker result schema missing at step '.$step);
        } elseif ($op === 7) {
            $failed = array_values(array_filter($GLOBALS['wpdb']->queue, fn($row) => ($row['status'] ?? '') === 'failed'));
            if ($failed) {
                $pick = $failed[mt_rand(0, count($failed) - 1)];
                MetisBot_AI_Webhook_Store::retry_failed_item((int) $pick['id']);
            }
        } elseif ($op === 8) {
            for ($burst = 0; $burst < 4; $burst++) {
                $seq++;
                assert_true(rqsm_enqueue($id, $seq), 'burst enqueue failed at step '.$step);
            }
            $matches = array_values(array_filter($GLOBALS['wpdb']->queue, fn($row) => ($row['dedupe_key'] ?? '') === 'product:'.$id));
            assert_count(1, $matches, 'latest-wins burst created duplicate row at step '.$step);
        } else {
            // Exercise bounded maintenance without allowing it to alter active rows.
            MetisBot_AI_Webhook_Store::cleanup_old_logs();
        }
        rqsm_assert_invariants($step);
    }
});

exit(run_registered_tests());
