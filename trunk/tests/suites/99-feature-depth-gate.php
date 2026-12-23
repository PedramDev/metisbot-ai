<?php
require_once __DIR__.'/../harness/load-plugin.php';

function fdg_file($name) { return file_get_contents(__DIR__ . '/' . $name); }
function fdg_assert_mentions($corpus, $values, $label) {
    foreach ($values as $value) {
        assert_contains($value, $corpus, $label . ': ' . $value);
    }
}

test_case('every active feature definition is present in the per-feature behavioral matrix', function () {
    metisbot_test_reset_all();
    $features = array_keys(invoke_private(metisbot_test_connector(), 'feature_definitions'));
    sort($features);
    $expected = array('price_changed','product_url_changed','related_changed','stock_changed','variation_changed','woocommerce_products','wordpress_content','wordpress_taxonomies');
    sort($expected);
    assert_same($expected, $features);
    $matrix = fdg_file('23-feature-gate-matrix.php');
    fdg_assert_mentions($matrix, $features, 'feature gate matrix missing');
    assert_contains('feature gate {$feature} is active only when every layer is ready', $matrix, 'feature matrix lacks happy-path template');
    assert_contains('feature gate {$feature} fails when plan capability is off', $matrix, 'feature matrix lacks plan-denial template');
    assert_contains('feature gate {$feature} fails closed on expired capability lease', $matrix, 'feature matrix lacks lease template');
});

test_case('every remote capability has mapping malformed lease and runtime-semantic coverage', function () {
    $caps = array('wordpress_content','woocommerce_basic','woocommerce_pro','woocommerce_order_tracking','auto_learning');
    $remote = fdg_file('21-remote-trust-boundary.php');
    $depth = fdg_file('48-capability-contract-depth.php');
    foreach ($caps as $cap) {
        assert_contains("'{$cap}'", $remote, $cap . ' missing remote mapping coverage');
        assert_contains('remote capability {$out} rejects false and malformed types', $remote, $cap . ' matrix missing malformed template');
        assert_contains($cap, $depth, $cap . ' missing runtime semantic coverage');
    }
    assert_contains('auto learning entitlement is preserved and lease-bound but cannot activate connector sync by itself', $depth);
    assert_contains('order tracking is independently denied after product access passes', $depth);
});

test_case('every webhook subscription has active local remote master and Pro depth where applicable', function () {
    $events = array('product_created','product_updated','product_deleted','price_changed','stock_changed','product_url_changed','variation_changed','taxonomy_changed','related_changed');
    $matrix = fdg_file('24-webhook-event-matrix.php');
    foreach ($events as $event) {
        assert_contains("'{$event}'", $matrix, $event . ' missing inventory');
        assert_contains('webhook event {$event} is enabled only when local and remote gates are true', $matrix, $event . ' matrix missing active template');
        assert_contains('webhook event {$event} local subscription off blocks delivery', $matrix, $event . ' matrix missing local template');
        assert_contains('webhook event {$event} remote policy off blocks delivery', $matrix, $event . ' matrix missing remote template');
        assert_contains('webhook event {$event} master connector off blocks delivery', $matrix, $event . ' matrix missing master template');
    }
    foreach (array('variation_changed','related_changed') as $event) {
        assert_contains('Pro-only webhook {$event} is disabled after Pro capability downgrade', $matrix, $event . ' matrix missing Pro template');
    }
});

test_case('every admin tab has sanitizer and renderer accounting', function () {
    $tabs = array('dashboard','setup','widget','wordpress','woocommerce','webhooks','health','cron','language');
    $render = fdg_file('85-full-surface.php');
    $admin = fdg_file('65-admin-system.php') . fdg_file('67-admin-actions.php') . fdg_file('22-settings-input-matrix.php');
    foreach ($tabs as $tab) {
        assert_contains($tab, $render, $tab . ' missing renderer smoke accounting');
        assert_contains($tab, $admin . $render, $tab . ' missing admin/sanitizer accounting');
    }
    assert_contains('all major Persian admin tab renderers smoke without fatal error', $render);
});

test_case('every REST route has registration permission response and malformed-input accounting', function () {
    $routes = array('/status','/health','/diagnostic','/products','/products/(?P<id>','/orders/(?P<id>','/customer-orders','/worker/run','/webhooks/status');
    $registration = fdg_file('60-rest-admin-widget.php');
    $inputs = fdg_file('26-rest-input-boundaries.php');
    $schema = fdg_file('44-health-diagnostic-schema-depth.php') . fdg_file('42-rest-schema-stability.php');
    foreach ($routes as $route) {
        assert_contains($route, $registration, $route . ' missing registration accounting');
    }
    foreach (array('health','products','product','order','webhook_worker') as $surface) {
        assert_contains('rest_' . $surface, $inputs . $schema, $surface . ' missing boundary/schema accounting');
    }
    assert_contains('REST token authentication rejects wrong token', $registration);
    assert_contains('REST token authentication accepts bearer token', $registration);
});

test_case('every operational subsystem has happy failure recovery and security depth', function () {
    $checks = array(
        'queue/DLQ' => array('30-queue-store.php', array('failed','retry','replaced')),
        'queue state machine' => array('66-queue-state-machine-depth.php', array('pending to processing','successful delivery','terminal authentication','manual retry','stale sender')),
        'queued HTTP' => array('38-queued-http-depth.php', array('transient','Retry-After','terminal','circuit-open')),
        'worker lifecycle' => array('46-worker-lifecycle-depth.php', array('batch','lock renewal','recovered','cleanup')),
        'cron' => array('47-operational-cron-depth.php', array('health report','schedule','worker','cleanup')),
        'concurrency' => array('70-concurrency.php', array('lease','cursor','upsert','take over','half-open circuit','manual retries','retry-all','newer same-object upsert')),
        'core resilience' => array('53-core-resilience-depth.php', array('circuit breaker','runtime diagnostics','lock','build integrity')),
        'platform state machine' => array('68-platform-state-machine-depth.php', array('third consecutive transient','half-open probe','terminal HTTP response','connection diagnostics','resets the circuit')),
        'REST registration' => array('58-rest-registration-depth.php', array('POST-only','permission callback','argument schema','anonymously permitted')),
        'data minimization' => array('59-data-minimization-depth.php', array('explicit allowlist','customer credentials','raw post meta','corrupt Woo order')),
        'admin form security' => array('61-admin-form-security-depth.php', array('connector nonce','explicit action','readonly','retry forms')),
        'serialization failures' => array('62-serialization-failure-depth.php', array('wp_json_encode itself returns false','wp_remote_calls','never persists','payload checksum')),
        'payload checksums' => array('64-payload-checksum-depth.php', array('content and excerpt bounds','checksum exactly binds','checksum changes','taxonomy checksum')),
        'build integrity' => array('15-build-integrity.php', array('missing','changed','unexpected','manifest')),
        'build integrity boundary' => array('92-boundary-fuzz.php', array('symlink','unexpected unsafe distribution state','without traversing outside tree')),
        'security observability' => array('29-security-observability-depth.php', array('HMAC','redact','health')),
        'database row corruption' => array('43-db-row-corruption-depth.php', array('send_job','claim_due_jobs','manual retry','platform drop')),
        'lifecycle idempotency' => array('49-lifecycle-idempotency-depth.php', array('repeated activation','deactivate','reactivate','database version','uninstall')),
        'property boundaries' => array('52-property-boundary-depth.php', array('endpoint attack corpus','widget script source','Jalali','retry hints')),
        'compatibility risks' => array('54-compatibility-risk-boundaries.php', array('corrupt plugin metadata','multisite','cache security')),
        'widget cache compatibility' => array('122-widget-cache-csp-depth.php', array('data-nowprocket','widget_cache_fingerprint','purge_widget_page_cache','litespeed_purge_all','rocket_clean_domain')),
        'widget cache purge on pairing' => array('132-widget-cache-purge-on-pairing.php', array('purge_page_cache_if_widget_changed','Hostinger','get_widget_script_version','cache_notice','deactivation')),
        'hook argument boundaries' => array('57-hook-argument-boundaries.php', array('WordPress content deletion','taxonomy lifecycle','Woo product','Woo meta','Woo terms')),
        'PHP 7.4 compatibility' => array('72-php74-compatibility-depth.php', array('declared PHP floor remains exactly 7.4','no language tokens introduced after PHP 7.4','no union intersection or mixed types','constructor property promotion')),
        'SQL boundary' => array('73-sql-boundary-depth.php', array('injection-shaped value cannot widen result set','limit is clamped','use wpdb prepare','request globals','prepare argument arrays')),
        'REST authorization' => array('74-rest-authorization-depth.php', array('rejected before product entitlement','gate precedence','order-tracking entitlement','no durable write amplification','rejects malformed alternatives')),
        'persisted lease scalar contract' => array('76-lease-persisted-scalar-depth.php', array('actual boolean true','malformed or missing capability lease expiry','malformed or missing policy lease expiry','remote lease expiry parser')),
        'DB version and server environment' => array('77-db-version-server-env-depth.php', array('database version finalizer','client IP helper','failed REST authentication audit')),
        'cron drift and re-entry' => array('78-cron-drift-reentry-depth.php', array('legacy recurring health schedule','one-shot health schedule','Action Scheduler dedupe','repeated delivery failures')),
        'REST date and delta' => array('79-rest-date-delta-depth.php', array('impossible calendar dates','timezone offsets','delta boundaries','status allowlist','extreme pagination')),
        'Woo product data boundary' => array('81-woo-product-data-boundary-depth.php', array('corrupt containers','variation attribute values','corrupt legacy term fields','post taxonomy payload')),
        'WordPress post data boundary' => array('82-wordpress-post-data-boundary-depth.php', array('corrupt content fields','corrupt identity/type fields','cannot enqueue malformed payload')),
        'order authorization data boundary' => array('83-order-authorization-data-boundary-depth.php', array('non-scalar caller input','corrupt billing email phone and order key','exact email phone and key matching')),
        'hook priority contract' => array('84-hook-priority-contract-depth.php', array('priorities and accepted argument counts','hook ordering contracts','exact dispatch signatures','listeners register once','delete listener remains')),
        'Action Scheduler fallback' => array('71-action-scheduler-fallback-depth.php', array('WordPress Cron fallback','Action Scheduler functions are absent','hard dependency')),
        'REST cache and pagination' => array('86-rest-cache-pagination-depth.php', array('non-cacheable','pagination clamps','status filter','variation inclusion')),
        'queue retry cleanup backpressure' => array('87-queue-cleanup-retry-backpressure-depth.php', array('bounded','drains DLQ','cleanup','hard-clamped','fails CAS')),
        'upgrade option migration chain' => array('88-upgrade-option-migration-chain-depth.php', array('legacy option reconciliation','canonical https metisbot origin','corrupt top-level options','database version finalizer')),
        'status corrupt DB schema' => array('89-status-corrupt-db-schema-depth.php', array('corrupt aggregate rows','non-compact status','array or object')),
        'Unicode round trip' => array('91-unicode-roundtrip-depth.php', array('Persian WordPress content','Persian WooCommerce','HMAC','credentials are redacted')),
        'REST read only side effects' => array('93-rest-readonly-sideeffects-depth.php', array('do not enqueue','read-only','invalid product and order')),
        'Store entitlement policy parity' => array('95-store-entitlement-policy-parity-depth.php', array('exact boolean true','known capability','policy lease','strict store entitlement','remote_lease_expiry_timestamp')),
        'Store internal corruption' => array('97-store-internal-corruption-depth.php', array('find_dedupe_key','mark_failed','compact_status_items','clamps extremely large limits')),
        'install schema resilience' => array('100-install-schema-resilience-depth.php', array('dbDelta reports a database error','propagates schema failure','refuses connector DbVersion','self-heals after transient schema failure')),
        'uninstall residue' => array('101-uninstall-residue-depth.php', array('removes all Metis-owned schedules state locks counters','idempotent','fresh activation ignores stale wp_options')),
        'queue poisoning metadata' => array('102-queue-poisoning-metadata-depth.php', array('cannot override authoritative event name or cursor','missing authoritative queue metadata','non-object JSON roots','worker source and self-runner reason are bounded')),
        'cross feature isolation' => array('103-cross-feature-isolation-depth.php', array('does not disable independent taxonomy or WooCommerce','does not widen or disable WordPress content','metadata-only','Pro downgrade')),
        'scheduler failure recovery' => array('104-scheduler-failure-recovery-depth.php', array('health scheduler failure','remain retryable','cron scheduling failure')),
        'REST abuse budget' => array('105-rest-abuse-budget-depth.php', array('oversized authentication header','extreme product pagination','huge strings','oversized invalid verifier')),
        'schema downgrade safety' => array('106-schema-downgrade-safety-depth.php', array('future Store schema checkpoint','fails closed against future Store schema','upgrades forward','corrupt non-version checkpoint')),
        'REST status allowlist' => array('107-rest-status-allowlist-depth.php', array('allowlists persisted capability policy subscription and initial-sync fields','strict false rather than truthy strings')),
        'standalone uninstall residue' => array('108-standalone-uninstall-residue-depth.php', array('drops all Metis-owned canonical and legacy tables','leaving legacy wp_options untouched')),
        'schema unavailable runtime' => array('109-schema-unavailable-runtime-depth.php', array('prevents Store schedules and self-runner egress','fails closed before lock query queue or HTTP','preserves response schema','safe no-ops','blocks product content and taxonomy enqueue','normal current schema')),
        'DB I/O fail-closed state machine' => array('110-db-io-failure-state-machine-depth.php', array('never reuses stale LAST_INSERT_ID','stops worker before HTTP egress','db-error instead of completed','orphan pending queue row','bulk retry SELECT DB failure')),
        'configuration persistence' => array('111-configuration-persistence-failclosed.php', array('settings save persistence failure','pairing final credential persistence failure','remote capability persistence failure','circuit reset persistence fails')),
        'queued scheduler durability' => array('112-queued-scheduler-durability-depth.php', array('scheduler cannot persist the action','durable idempotent success','never logs phantom reschedule')),
        'Initial Sync durability' => array('113-initial-sync-durability-depth.php', array('scheduler loss leaves durable state','non-durable advanced cursor','completion_pending','persistence failure is never reported as started')),
        'taxonomy fanout durability' => array('114-taxonomy-fanout-durability-depth.php', array('persists fanout before scheduling','durably advances before scheduling next page','query exception preserves page checkpoint','final checkpoint deletion failure')),
        'control-plane persistence' => array('115-control-plane-persistence-depth.php', array('configuration cannot persist','schema version stamp is not durable','throttle checkpoint failure','retains buffered evidence','state persistence failure')),
        'observability persistence' => array('116-observability-persistence-depth.php', array('clear logs never reports success','surface persistence and scheduling failures','local log persistence loss','last worker result persistence loss')),
        'object-cache coherence' => array('117-object-cache-coherence-depth.php', array('never touches WordPress option cache','bulk lock cleanup','atomic cursor increment','without option-cache invalidation')),
        'operational scheduler and install durability' => array('118-operational-scheduler-install-durability-depth.php', array('initial cursor option cannot be created','worker schedule persistence fails','cleanup recurrence cannot be persisted','activation reports scheduler persistence failure')),
        'sync enqueue-progress durability' => array('119-sync-enqueue-progress-durability-depth.php', array('never advances durable page','never advances offset','retries same page','never emits queued-success log')),
        'randomized queue state machine' => array('120-randomized-queue-state-machine.php', array('300; $step++','duplicate dedupe','sync cursor must match queue cursor','pending row cannot retain lease','latest-wins burst created duplicate row')),
    );
    foreach ($checks as $label => $definition) {
        $corpus = fdg_file($definition[0]);
        fdg_assert_mentions($corpus, $definition[1], $label . ' missing depth');
    }
});

exit(run_registered_tests());
