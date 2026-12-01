<?php
require_once __DIR__.'/../harness/load-plugin.php';
function scd_capture($fn){$noise=array();set_error_handler(function($sev,$msg)use(&$noise){$noise[]=$msg;return true;});try{$r=$fn();}finally{restore_error_handler();}return array($r,$noise);}
function scd_reset(){metisbot_test_reset_all();metisbot_test_options(array('wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'0','webhook_enabled'=>'1'));metisbot_test_set_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION,array('bad'),false);metisbot_test_set_owned('metisbot_ai_self_runner_last_kick_at',array('bad'),false);metisbot_test_set_owned('metisbot_ai_self_runner_last_result',array('success'=>true,'status'=>array('bad'),'processed'=>array(1),'timeGmt'=>'2026-01-01T00:00:00Z'),false);}

test_case('queue status tolerates corrupt aggregate rows timestamps and cursor option without warnings',function(){
    scd_reset();
    $db=new class {
        public $prefix='wp_'; public $posts='wp_posts'; private $group=0;
        public function prepare($q){$a=func_get_args();array_shift($a);return array($q,$a);}
        private function u($p){return is_array($p)?$p:array((string)$p,array());}
        public function get_results($p,$o=null){[$q,$a]=$this->u($p);
            if(strpos($q,'GROUP BY status')!==false){$this->group++;return $this->group===1?array(array('status'=>'pending','c'=>'2'),array('status'=>array('bad'),'c'=>array(9)),array('status'=>'failed','c'=>'1')):array(array('status'=>'queued','c'=>'3'),array('status'=>(object)array('x'=>1),'c'=>'9'));}
            if(strpos($q,"status IN ('pending','processing','failed')")!==false)return array(array('id'=>array(1),'event_cursor'=>array(2),'dedupe_key'=>array('bad'),'event_name'=>(object)array(),'object_type'=>array('p'),'object_id'=>array(3),'status'=>array('pending'),'attempts'=>array(1),'available_at_gmt'=>array('x'),'last_error'=>array('e'),'created_at_gmt'=>array('x'),'updated_at_gmt'=>array('x'),'sent_at_gmt'=>array('x')));
            if(strpos($q,"status <> 'synced'")!==false)return array(array('object_key'=>array('bad'),'object_type'=>array('bad'),'object_id'=>array(4),'subtype'=>array('x'),'last_cursor'=>array(5),'last_event_name'=>array('e'),'status'=>array('queued'),'last_checksum'=>array('c'),'queued_at_gmt'=>array('x'),'sent_at_gmt'=>array('x'),'failed_at_gmt'=>array('x'),'updated_at_gmt'=>array('x'),'last_error'=>array('x')));
            return array();
        }
        public function get_var($p){[$q,$a]=$this->u($p);if(strpos($q,'SELECT %i FROM %i WHERE %i = %s LIMIT 1')!==false&&($a[3]??'')===MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY)return wp_json_encode(array('value'=>MetisBot_AI_Webhook_Store::DB_VERSION));if(strpos($q,'COUNT(*)')!==false)return array('bad');if(strpos($q,'MIN(created_at_gmt)')!==false)return array('bad');if(strpos($q,'MAX(sent_at_gmt)')!==false)return (object)array('bad'=>1);if(strpos($q,"MAX(updated_at_gmt)")!==false)return array('bad');return null;}
        public function get_row($p,$o=null){[$q,$a]=$this->u($p);if(strpos($q,'SELECT state_value, expires_at_gmt FROM %i WHERE state_key = %s LIMIT 1')!==false){$key=(string)($a[1]??'');if($key===MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY)return array('state_value'=>wp_json_encode(array('value'=>array('bad'))),'expires_at_gmt'=>null);if($key===MetisBot_AI_Storage::SELF_RUNNER_LAST_RESULT_KEY)return array('state_value'=>wp_json_encode(array('value'=>array('success'=>true,'status'=>array('bad'),'processed'=>array(1),'timeGmt'=>'2026-01-01T00:00:00Z'))),'expires_at_gmt'=>null);}return null;}
    };
    $GLOBALS['wpdb']=$db;
    [$s,$noise]=scd_capture(fn()=>MetisBot_AI_Webhook_Store::get_status(10,true));
    assert_count(0,$noise);
    assert_same(array('pending'=>2,'failed'=>1),$s['byStatus']);
    assert_same(array('queued'=>3),$s['syncByStatus']);
    assert_same(0,$s['due']);assert_same('',$s['oldestPendingGmt']);assert_same('',$s['lastSentGmt']);assert_same('',$s['lastFailedGmt']);assert_same(0,$s['latestCursor']);
    assert_count(1,$s['queuedItems']);assert_count(1,$s['unsyncedItems']);
    foreach(array_merge($s['queuedItems'],$s['unsyncedItems']) as $item){foreach($item as $v)assert_true(is_scalar($v)||$v===null);}
    assert_same(array('success'=>true,'timeGmt'=>'2026-01-01T00:00:00Z'),$s['lastWorkerResult']);
});

test_case('non-compact status never exposes array or object values from corrupt queue rows',function(){
    scd_reset();
    $base=$GLOBALS['wpdb'];
    $base->seedQueue(array('id'=>1,'event_cursor'=>1,'dedupe_key'=>'x','status'=>'pending'));
    foreach($base->queue as &$r){$r['event_name']=array('bad');$r['object_type']=(object)array('x'=>1);$r['last_error']=array('secret');$r['attempts']=array(7);$r['updated_at_gmt']=array('bad');}unset($r);
    [$s,$noise]=scd_capture(fn()=>MetisBot_AI_Webhook_Store::get_status(10,false));
    assert_count(0,$noise);assert_count(1,$s['queuedItems']);
    $item=$s['queuedItems'][0];foreach($item as $v)assert_true(is_scalar($v)||$v===null,'non scalar status value');
    assert_same('',$item['event_name']);assert_same('',$item['object_type']);assert_same(0,$item['attempts']);assert_same('',$item['last_error']);
});

exit(run_registered_tests());
