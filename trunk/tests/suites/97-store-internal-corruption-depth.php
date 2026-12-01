<?php
require_once __DIR__.'/../harness/load-plugin.php';
function sic_capture($fn){$noise=array();set_error_handler(function($s,$m)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return array($r,$noise);}
function sic_reset(){metisbot_test_reset_all();metisbot_test_options();}

test_case('find_dedupe_key rejects corrupt database return types without warnings',function(){
    sic_reset();
    $db=new class { public $prefix='wp_'; public function prepare($q){$a=func_get_args();array_shift($a);return array($q,$a);} public function get_var($p){return array('product:1');} };
    $GLOBALS['wpdb']=$db;
    [$v,$noise]=sic_capture(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','find_dedupe_key',array(1,1)));
    assert_count(0,$noise);assert_same('',$v);
});

test_case('mark_failed remains warning-free when dedupe lookup is corrupt and still logs terminal state',function(){
    sic_reset();
    $db=new class { public $prefix='wp_'; public $updates=array(); public $logs=array(); public function prepare($q){$a=func_get_args();array_shift($a);return array($q,$a);} public function get_var($p){$q=is_array($p)?($p[0]??''):(string)$p;$a=is_array($p)?($p[1]??array()):array();if(strpos($q,'SELECT %i FROM %i WHERE %i = %s LIMIT 1')!==false&&($a[3]??'')===MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY)return wp_json_encode(array('value'=>MetisBot_AI_Webhook_Store::DB_VERSION));return array('bad');} public function update($t,$d,$w,$f=null,$wf=null){$this->updates[]=array($t,$d,$w);return 1;} public function insert($t,$d,$f=null){$this->logs[]=$d;return 1;} };
    $GLOBALS['wpdb']=$db;
    [$r,$noise]=sic_capture(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','mark_failed',array(4,8,'product.updated',4,5,'terminal',403,false,0)));
    assert_count(0,$noise);assert_count(1,$db->updates);assert_same('failed',$db->updates[0][1]['status']);assert_count(1,$db->logs);assert_same('error',$db->logs[0]['level']);
});

test_case('compact_status_items drops every container field rather than serializing Array or object text',function(){
    sic_reset();$item=array('object_key'=>array('x'),'dedupe_key'=>(object)array(),'object_type'=>array('x'),'object_id'=>array(1),'event_name'=>array('e'),'last_event_name'=>(object)array(),'status'=>array('pending'),'event_cursor'=>array(1),'last_cursor'=>array(1),'updated_at_gmt'=>array('x'),'last_error'=>array('secret'));
    [$out,$noise]=sic_capture(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','compact_status_items',array(array($item))));assert_count(0,$noise);assert_count(1,$out);foreach($out[0] as $v)assert_true(is_scalar($v)||$v===null);assert_not_contains('Array',wp_json_encode($out));
});

test_case('get_queue_items sanitizes status filters and clamps extremely large limits to 200',function(){
    sic_reset();for($i=1;$i<=210;$i++)$GLOBALS['wpdb']->seedQueue(array('id'=>$i,'event_cursor'=>$i,'dedupe_key'=>'x:'.$i,'status'=>'failed','updated_at_gmt'=>sprintf('2026-08-26 00:%02d:00',$i%60)));
    $rows=MetisBot_AI_Webhook_Store::get_queue_items(PHP_INT_MAX,'FAILED !!');assert_count(200,$rows);foreach($rows as $r)assert_same('failed',$r['status']);
});

exit(run_registered_tests());
