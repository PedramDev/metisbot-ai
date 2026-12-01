<?php
require_once __DIR__.'/../harness/load-plugin.php';

final class MetisBot_Fault_Wpdb
{
    public $prefix;
    public $options;
    public $posts;
    public $terms;
    public $term_taxonomy;
    public $insert_id = 0;
    public $last_error = '';
    public $mode = '';
    private $base;

    public function __construct($base, $mode)
    {
        $this->base = $base;
        $this->mode = (string) $mode;
        foreach (array('prefix','options','posts','terms','term_taxonomy','insert_id') as $property) {
            $this->{$property} = $base->{$property};
        }
    }

    public function get_charset_collate() { return $this->base->get_charset_collate(); }
    public function esc_like($value) { return $this->base->esc_like($value); }
    public function prepare() { return call_user_func_array(array($this->base, 'prepare'), func_get_args()); }

    private function query_text($prepared)
    {
        return is_array($prepared) && isset($prepared['query']) ? (string) $prepared['query'] : (string) $prepared;
    }

    private function fail($message)
    {
        $this->last_error = (string) $message;
        return false;
    }

    public function query($prepared)
    {
        $query = $this->query_text($prepared);
        if ($this->mode === 'cursor-increment' && strpos($query, 'LAST_INSERT_ID(1)') !== false) {
            return $this->fail('injected cursor increment failure');
        }
        if ($this->mode === 'claim-recovery' && strpos($query, "UPDATE %i SET status='pending', locked_until_gmt=NULL") !== false) {
            return $this->fail('injected claim recovery failure');
        }
        if ($this->mode === 'sync-upsert' && strpos($query, 'metis_sync_state') !== false && strpos($query, 'INSERT INTO') !== false) {
            return $this->fail('injected sync upsert failure');
        }
        if ($this->mode === 'queue-upsert' && strpos($query, 'metis_webhook_queue') !== false && strpos($query, 'ON DUPLICATE KEY UPDATE') !== false) {
            return $this->fail('injected queue upsert failure');
        }
        if ($this->mode === 'cleanup-logs' && strpos($query, 'DELETE FROM') !== false && strpos($query, 'created_at_gmt') !== false) {
            return $this->fail('injected cleanup logs failure');
        }
        if ($this->mode === 'cleanup-queue' && strpos($query, 'DELETE FROM') !== false && strpos($query, "status = 'sent'") !== false) {
            return $this->fail('injected cleanup queue failure');
        }
        if ($this->mode === 'lock-acquire-query' && strpos($query, 'INSERT IGNORE INTO %i (lock_key, token, expires_at, heartbeat_at, updated_at_gmt)') !== false) {
            return $this->fail('injected lock acquire failure');
        }
        if ($this->mode === 'lock-release-query' && strpos($query, 'DELETE FROM %i WHERE lock_key = %s AND token = %s') !== false) {
            return $this->fail('injected lock release failure');
        }
        if ($this->mode === 'lock-renew-read' && strpos($query, 'UPDATE %i SET expires_at = %d, heartbeat_at = %d, updated_at_gmt = %s WHERE lock_key = %s AND token = %s') !== false) {
            return $this->fail('injected lock renewal failure');
        }
        $result = $this->base->query($prepared);
        $this->insert_id = $this->base->insert_id;
        return $result;
    }

    public function get_var($prepared)
    {
        $query = $this->query_text($prepared);
        if ($this->mode === 'dedupe-read' && strpos($query, 'SELECT dedupe_key FROM') !== false) {
            return $this->fail('injected dedupe read failure');
        }

        return $this->base->get_var($prepared);
    }
    public function get_row($prepared, $output = null)
    {
        $query = $this->query_text($prepared);
        if ($this->mode === 'manual-retry-read' && strpos($query, "status='failed'") !== false) {
            return $this->fail('injected manual retry read failure');
        }
        return $this->base->get_row($prepared, $output);
    }

    public function get_results($prepared, $output = null)
    {
        $query = $this->query_text($prepared);
        if ($this->mode === 'claim-read' && strpos($query, "WHERE status = 'pending'") !== false && strpos($query, 'ORDER BY event_cursor ASC') !== false) {
            return $this->fail('injected claim read failure');
        }
        if ($this->mode === 'retry-all-read' && strpos($query, "WHERE status='failed'") !== false && strpos($query, 'ORDER BY event_cursor ASC') !== false) {
            return $this->fail('injected retry all read failure');
        }
        if ($this->mode === 'status-read' && strpos($query, 'SELECT status, COUNT(*) AS c FROM %i GROUP BY status') !== false) {
            return $this->fail('injected status read failure');
        }
        if ($this->mode === 'queue-list-read' && strpos($query, "WHERE status IN ('pending','processing','failed')") !== false) {
            return $this->fail('injected queue list read failure');
        }
        if ($this->mode === 'unsynced-list-read' && strpos($query, "WHERE status <> 'synced'") !== false) {
            return $this->fail('injected unsynced list read failure');
        }
        return $this->base->get_results($prepared, $output);
    }

    public function update($table, $data, $where, $format = null, $where_format = null)
    {
        $status = isset($data['status']) && is_scalar($data['status']) ? (string) $data['status'] : '';
        if ($this->mode === 'claim-write' && $status === 'processing') {
            return $this->fail('injected claim write failure');
        }
        if ($this->mode === 'send-commit' && $status === 'sent') {
            return $this->fail('injected send commit failure');
        }
        if ($this->mode === 'failure-commit' && in_array($status, array('pending','failed'), true) && array_key_exists('last_error', $data)) {
            return $this->fail('injected failure commit failure');
        }
        if ($this->mode === 'sync-update' && strpos((string) $table, 'metis_sync_state') !== false) {
            return $this->fail('injected sync update failure');
        }
        return $this->base->update($table, $data, $where, $format, $where_format);
    }

    public function insert($table, $data, $format = null)
    {
        if ($this->mode === 'log-insert' && strpos((string) $table, 'metis_webhook_logs') !== false) {
            return $this->fail('injected log insert failure');
        }
        return $this->base->insert($table, $data, $format);
    }
    public function delete($table, $where, $format = null) { return $this->base->delete($table, $where, $format); }
}

function dbio_reset()
{
    metisbot_test_reset_all();
    metisbot_test_options(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0'));
}

function dbio_seed_pending($id = 1, $cursor = 1)
{
    $payload = wp_json_encode(array('event'=>'product.updated','cursor'=>$cursor,'product'=>array('id'=>42,'name'=>'P42','permalink'=>'https://shop.example.test/p/42')));
    $GLOBALS['wpdb']->seedQueue(array(
        'id'=>$id,'event_cursor'=>$cursor,'dedupe_key'=>'product:42','event_name'=>'product.updated','object_type'=>'product','object_id'=>42,
        'status'=>'pending','attempts'=>0,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-1),'payload'=>$payload,
    ));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:42','object_type'=>'product','object_id'=>42,'last_cursor'=>$cursor,'last_event_name'=>'product.updated','status'=>'queued'));
}

test_case('database error helpers clear detect and count DB failures', function () {
    dbio_reset();
    $GLOBALS['wpdb']->last_error = 'boom';
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','db_error_present',array()));
    invoke_private_static('MetisBot_AI_Webhook_Store','clear_db_error',array());
    assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','db_error_present',array()));
    invoke_private_static('MetisBot_AI_Webhook_Store','record_db_failure',array('unit-test'));
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});

test_case('cursor allocation never reuses stale LAST_INSERT_ID after increment write failure', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    assert_same(1, invoke_private_static('MetisBot_AI_Webhook_Store','next_cursor',array()));
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'cursor-increment');
    assert_same(0, invoke_private_static('MetisBot_AI_Webhook_Store','next_cursor',array()));
    assert_contains('cursor increment failure', $GLOBALS['wpdb']->last_error);
});

test_case('enqueue fails closed and creates no queue row when cursor allocation fails', function () {
    dbio_reset();
    metisbot_test_wp_post(42, 'product');
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'cursor-increment');
    $ok = MetisBot_AI_Webhook_Store::enqueue_product_event('product.updated', 42, 'db-fault', array('id'=>42,'name'=>'P42','permalink'=>'https://shop.example.test/p/42'));
    assert_false($ok);
    assert_count(0, $base->queue);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});

test_case('WordPress content enqueue fails closed when cursor allocation fails', function () {
    dbio_reset();
    metisbot_test_wp_post(77, 'post');
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'cursor-increment');
    $ok = MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated', 77, 'db-fault', array('id'=>77,'url'=>'https://shop.example.test/?p=77','title'=>'P77'));
    assert_false($ok);
    assert_count(0, $base->queue);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});

test_case('taxonomy enqueue fails closed when cursor allocation fails', function () {
    dbio_reset();
    metisbot_test_wp_term(9, 'category', 'T9');
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'cursor-increment');
    $ok = MetisBot_AI_Webhook_Store::enqueue_taxonomy_event('wordpress.taxonomy.updated', 'category', 9, 'db-fault', array('id'=>9,'taxonomy'=>'category','name'=>'T9'));
    assert_false($ok);
    assert_count(0, $base->queue);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});

test_case('enqueue surfaces sync-state upsert DB failure after durable queue commit', function () {
    dbio_reset();
    metisbot_test_wp_post(42, 'product');
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'sync-upsert');
    $ok = MetisBot_AI_Webhook_Store::enqueue_product_event('product.updated', 42, 'db-fault', array('id'=>42,'name'=>'P42','permalink'=>'https://shop.example.test/p/42'));
    assert_false($ok);
    assert_count(1, $base->queue);
    assert_same('failed', $base->queue[0]['status']);
    assert_contains('quarantined', strtolower((string) $base->queue[0]['last_error']));
    assert_count(0, $base->sync);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
    assert_same(1, $snapshot['counters']['quarantined_queue_rows']);
});

test_case('claim sync-state transition DB failure stops worker before HTTP egress', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'sync-update');
    $GLOBALS['wp_remote_handler'] = function ($url, $args) { throw new Exception('HTTP must not run after sync transition DB failure'); };
    $result = MetisBot_AI_Webhook_Store::run_worker('fault-sync-claim');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same('failed', $base->queue[0]['status']);
    assert_contains('sync-state ownership', (string) $base->queue[0]['last_error']);
    assert_same('queued', $base->sync['product:42']['status']);
    assert_count(0, $GLOBALS['wp_remote_calls']);
});

test_case('post-delivery sync commit DB failure is observable without resending sent queue row', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $base->queue[0]['status'] = 'processing';
    $base->queue[0]['attempts'] = 1;
    $base->sync['product:42']['status'] = 'sending';
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'sync-update');
    $GLOBALS['wp_remote_handler'] = function ($url, $args) { return metisbot_test_http_response(204, ''); };
    $result = invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($base->queue[0]));
    assert_same('db-error', $result);
    assert_same('sent', $base->queue[0]['status']);
    assert_same('sending', $base->sync['product:42']['status']);
});

test_case('worker reports db-error instead of completed when queue read fails', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'claim-read');
    $GLOBALS['wp_remote_handler'] = function ($url, $args) { throw new Exception('HTTP must not run after DB claim failure'); };
    $result = MetisBot_AI_Webhook_Store::run_worker('fault-read');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same(0, $result['processed']);
    assert_same('pending', $base->queue[0]['status']);
    assert_count(0, $GLOBALS['wp_remote_calls']);
});

test_case('worker reports db-error when stale processing recovery write fails', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'claim-recovery');
    $result = MetisBot_AI_Webhook_Store::run_worker('fault-recovery');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same('pending', $base->queue[0]['status']);
});

test_case('claim CAS write failure is not reported as an empty successful worker run', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'claim-write');
    $result = MetisBot_AI_Webhook_Store::run_worker('fault-claim-write');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same(0, $result['processed']);
    assert_same('pending', $base->queue[0]['status']);
});

test_case('successful HTTP followed by DB commit failure is db-error not false replaced', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $base->queue[0]['status'] = 'processing';
    $base->queue[0]['attempts'] = 1;
    $base->sync['product:42']['status'] = 'sending';
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'send-commit');
    $GLOBALS['wp_remote_handler'] = function ($url, $args) { return metisbot_test_http_response(204, ''); };
    $result = invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($base->queue[0]));
    assert_same('db-error', $result);
    assert_same('processing', $base->queue[0]['status']);
    assert_same('sending', $base->sync['product:42']['status']);
});

test_case('retry transition DB write failure surfaces as db-error and preserves processing lease state', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $base->queue[0]['status'] = 'processing';
    $base->queue[0]['attempts'] = 1;
    $base->queue[0]['locked_until_gmt'] = gmdate('Y-m-d H:i:s', time()+60);
    $base->sync['product:42']['status'] = 'sending';
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'failure-commit');
    $GLOBALS['wp_remote_handler'] = function ($url, $args) { return metisbot_test_http_response(503, ''); };
    $result = invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($base->queue[0]));
    assert_same('db-error', $result);
    assert_same('processing', $base->queue[0]['status']);
    assert_same('sending', $base->sync['product:42']['status']);
});

test_case('dedupe lookup DB failure after retry commit is not treated as a missing key', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $base->queue[0]['status'] = 'processing';
    $base->queue[0]['attempts'] = 1;
    $base->queue[0]['locked_until_gmt'] = gmdate('Y-m-d H:i:s', time()+60);
    $base->sync['product:42']['status'] = 'sending';
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'dedupe-read');
    $GLOBALS['wp_remote_handler'] = function ($url, $args) { return metisbot_test_http_response(503, ''); };
    $result = invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($base->queue[0]));
    assert_same('db-error', $result);
    assert_same('failed', $base->queue[0]['status']);
    assert_contains('quarantined', strtolower((string) $base->queue[0]['last_error']));
    assert_same('sending', $base->sync['product:42']['status']);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});


test_case('queue upsert DB failure is observable and cannot leave a partially queued event', function () {
    dbio_reset();
    metisbot_test_wp_post(42, 'product');
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'queue-upsert');
    $ok = MetisBot_AI_Webhook_Store::enqueue_product_event('product.updated', 42, 'db-fault', array('id'=>42,'name'=>'P42','permalink'=>'https://shop.example.test/p/42'));
    assert_false($ok);
    assert_count(0, $base->queue);
    assert_count(0, $base->sync);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});

test_case('orphan pending queue row without sync owner is quarantined before HTTP egress', function () {
    dbio_reset();
    $payload = wp_json_encode(array('event'=>'product.updated','cursor'=>1,'product'=>array('id'=>42)));
    $base = $GLOBALS['wpdb'];
    $base->seedQueue(array('id'=>1,'event_cursor'=>1,'dedupe_key'=>'product:42','event_name'=>'product.updated','object_type'=>'product','object_id'=>42,'status'=>'pending','attempts'=>0,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-1),'payload'=>$payload));
    $GLOBALS['wp_remote_handler'] = function () { throw new Exception('HTTP must not run for orphan queue state'); };
    $result = MetisBot_AI_Webhook_Store::run_worker('orphan-sync-state');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same('failed', $base->queue[0]['status']);
    assert_count(0, $GLOBALS['wp_remote_calls']);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['state_transition_failures']);
    assert_same(1, $snapshot['counters']['quarantined_queue_rows']);
});

test_case('manual retry compensates back to failed when durable sync state is missing', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $base->seedQueue(array('id'=>9,'event_cursor'=>5,'dedupe_key'=>'product:9','event_name'=>'product.updated','object_id'=>9,'status'=>'failed','attempts'=>5,'last_error'=>'old'));
    assert_false(MetisBot_AI_Webhook_Store::retry_failed_item(9));
    assert_same('failed', $base->queue[0]['status']);
    assert_same(5, $base->queue[0]['attempts']);
    assert_contains('sync-state transition failed', (string) $base->queue[0]['last_error']);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['state_transition_failures']);
});

test_case('manual retry SELECT DB failure is distinct from a missing failed row', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $base->seedQueue(array('id'=>9,'event_cursor'=>5,'dedupe_key'=>'product:9','status'=>'failed','attempts'=>5));
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'manual-retry-read');
    assert_false(MetisBot_AI_Webhook_Store::retry_failed_item(9));
    assert_same('failed', $base->queue[0]['status']);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});

test_case('bulk retry SELECT DB failure returns false instead of a successful zero count', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $base->seedQueue(array('id'=>1,'event_cursor'=>1,'dedupe_key'=>'product:1','status'=>'failed','attempts'=>5));
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'retry-all-read');
    assert_false(MetisBot_AI_Webhook_Store::retry_all_failed());
    assert_same('failed', $base->queue[0]['status']);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});

test_case('bulk retry compensates the current row when sync transition is missing', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $base->seedQueue(array('id'=>1,'event_cursor'=>1,'dedupe_key'=>'product:1','status'=>'failed','attempts'=>4));
    assert_false(MetisBot_AI_Webhook_Store::retry_all_failed());
    assert_same('failed', $base->queue[0]['status']);
    assert_same(4, $base->queue[0]['attempts']);
    assert_contains('sync-state transition failed', (string) $base->queue[0]['last_error']);
});

test_case('cleanup log DELETE DB failure is reported as db-error and stops the maintenance pass', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'cleanup-logs');
    $result = MetisBot_AI_Webhook_Store::cleanup_old_logs();
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same(0, $result['deletedLogs']);
    assert_same(0, $result['deletedQueue']);
});

test_case('cleanup queue DELETE DB failure reports partial cleanup instead of completed success', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $base->logs[] = array('created_at_gmt'=>'2020-01-01 00:00:00');
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'cleanup-queue');
    $result = MetisBot_AI_Webhook_Store::cleanup_old_logs();
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same(1, $result['deletedLogs']);
    assert_same(0, $result['deletedQueue']);
});

test_case('private quarantine and state failure helpers have explicit behavioral coverage', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $base->seedQueue(array('id'=>7,'event_cursor'=>7,'dedupe_key'=>'product:7','status'=>'pending','attempts'=>0));
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','quarantine_queue_cursor',array(7,7,'test quarantine',3,'pending')));
    assert_same('failed', $base->queue[0]['status']);
    assert_same(3, $base->queue[0]['attempts']);
    invoke_private_static('MetisBot_AI_Webhook_Store','record_state_failure',array('explicit-test'));
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['state_transition_failures']);
});


test_case('lock DB-operation initializer clears the previous failure marker', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'lock-acquire-query');
    assert_false(MetisBot_AI_Lock::acquire('initializer-test', 30));
    assert_true(MetisBot_AI_Lock::last_failure_was_db_error());
    $GLOBALS['wpdb'] = $base;
    invoke_private_static('MetisBot_AI_Lock', 'begin_db_operation', array());
    assert_false(MetisBot_AI_Lock::last_failure_was_db_error());
});

test_case('worker lock acquisition DB failure is never reported as ordinary lock contention', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'lock-acquire-query');
    $result = MetisBot_AI_Webhook_Store::run_worker('lock-acquire-db-fault');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same(0, $result['processed']);
    assert_true(MetisBot_AI_Lock::last_failure_was_db_error());
});

test_case('worker lock renewal DB failure stops before HTTP and remains observable', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'lock-renew-read');
    $GLOBALS['wp_remote_handler'] = function () { throw new Exception('HTTP must not run after lock renewal DB failure'); };
    $result = MetisBot_AI_Webhook_Store::run_worker('lock-renew-db-fault');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_same(0, $result['processed']);
    assert_same('processing', $base->queue[0]['status']);
    assert_count(0, $GLOBALS['wp_remote_calls']);
});

test_case('worker lock release DB failure cannot be masked as completed success', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'lock-release-query');
    $result = MetisBot_AI_Webhook_Store::run_worker('lock-release-db-fault');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_true(MetisBot_AI_Lock::last_failure_was_db_error());
});

test_case('status DB failure is surfaced instead of an empty healthy queue', function () {
    dbio_reset();
    dbio_seed_pending();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'status-read');
    $status = MetisBot_AI_Webhook_Store::get_status(10, true);
    assert_false($status['databaseHealthy']);
    assert_same('db-error', $status['databaseStatus']);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_true($snapshot['counters']['db_failures'] >= 1);
});

test_case('post-worker status DB failure changes final worker result to db-error', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'status-read');
    $result = MetisBot_AI_Webhook_Store::run_worker('status-db-fault');
    assert_false($result['success']);
    assert_same('db-error', $result['status']);
    assert_true(isset($result['queue']['databaseHealthy']) && !$result['queue']['databaseHealthy']);
});

test_case('queue and sync read failures contribute to status database health', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'queue-list-read');
    $status = MetisBot_AI_Webhook_Store::get_status(10, true);
    assert_false($status['databaseHealthy']);
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'unsynced-list-read');
    $status = MetisBot_AI_Webhook_Store::get_status(10, true);
    assert_false($status['databaseHealthy']);
});

test_case('operational log insert DB failure is observable to diagnostics', function () {
    dbio_reset();
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'log-insert');
    $ok = invoke_private_static('MetisBot_AI_Webhook_Store', 'write_log', array(null, null, 'unit.log', null, 'error', 'fault'));
    assert_false($ok);
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(1, $snapshot['counters']['db_failures']);
});

test_case('initial sync lock DB failure is deferred instead of silently stalling state', function () {
    dbio_reset();
    $connector = metisbot_test_connector();
    invoke_private($connector, 'start_initial_sync', array(''));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Fault_Wpdb($base, 'lock-acquire-query');
    $connector->run_initial_sync_slice();
    assert_not_null(wp_get_scheduled_event(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    $state = metisbot_test_get_owned('metisbot_ai_initial_sync_state', array());
    assert_true(is_array($state) && !empty($state));
    $snapshot = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_true($snapshot['counters']['db_failures'] >= 1);
});

exit(run_registered_tests());
