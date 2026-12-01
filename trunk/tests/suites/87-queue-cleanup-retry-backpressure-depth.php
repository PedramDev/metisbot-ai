<?php
require_once __DIR__.'/../harness/load-plugin.php';
function qrb_reset($overrides=array()){metisbot_test_reset_all();metisbot_test_options(array_replace(array('self_runner_enabled'=>'0','webhook_cleanup_batch_size'=>'100','webhook_worker_batch_size'=>'10'),$overrides));}
function qrb_seed_failed($count,$start=1){for($i=0;$i<$count;$i++){$id=$start+$i;$key='failed:'.$id;$GLOBALS['wpdb']->seedQueue(array('id'=>$id,'event_cursor'=>$id,'dedupe_key'=>$key,'event_name'=>'product.updated','object_type'=>'product','object_id'=>$id,'status'=>'failed','attempts'=>5,'updated_at_gmt'=>'2020-01-01 00:00:00'));$GLOBALS['wpdb']->seedSync(array('object_key'=>$key,'object_type'=>'product','object_id'=>$id,'last_cursor'=>$id,'status'=>'failed'));}}

test_case('retry all is bounded by configured maintenance batch instead of loading an unbounded DLQ',function(){
    qrb_reset(array('webhook_cleanup_batch_size'=>'100'));qrb_seed_failed(250);
    $n=MetisBot_AI_Webhook_Store::retry_all_failed();
    assert_same(100,$n);
    assert_same(100,count(array_filter($GLOBALS['wpdb']->queue,fn($r)=>$r['status']==='pending')));
    assert_same(150,count(array_filter($GLOBALS['wpdb']->queue,fn($r)=>$r['status']==='failed')));
});

test_case('repeated bounded retry-all drains DLQ without duplicate rows or cursor changes',function(){
    qrb_reset(array('webhook_cleanup_batch_size'=>'100'));qrb_seed_failed(205);
    $before=array_map(fn($r)=>array($r['id'],$r['event_cursor'],$r['dedupe_key']),$GLOBALS['wpdb']->queue);
    assert_same(100,MetisBot_AI_Webhook_Store::retry_all_failed());
    assert_same(100,MetisBot_AI_Webhook_Store::retry_all_failed());
    assert_same(5,MetisBot_AI_Webhook_Store::retry_all_failed());
    assert_same(0,MetisBot_AI_Webhook_Store::retry_all_failed());
    assert_count(205,$GLOBALS['wpdb']->queue);
    assert_same(205,count(array_filter($GLOBALS['wpdb']->queue,fn($r)=>$r['status']==='pending')));
    $after=array_map(fn($r)=>array($r['id'],$r['event_cursor'],$r['dedupe_key']),$GLOBALS['wpdb']->queue);
    assert_same($before,$after);
});

test_case('cleanup is repeatably bounded and never deletes active or terminal failed rows',function(){
    qrb_reset(array('webhook_cleanup_batch_size'=>'100','webhook_log_retention_days'=>'30'));$old='2020-01-01 00:00:00';
    for($i=1;$i<=205;$i++)$GLOBALS['wpdb']->seedQueue(array('id'=>$i,'event_cursor'=>$i,'dedupe_key'=>'sent:'.$i,'status'=>'sent','updated_at_gmt'=>$old));
    $GLOBALS['wpdb']->seedQueue(array('id'=>300,'event_cursor'=>300,'dedupe_key'=>'pending:300','status'=>'pending','updated_at_gmt'=>$old,'available_at_gmt'=>$old));
    $GLOBALS['wpdb']->seedQueue(array('id'=>301,'event_cursor'=>301,'dedupe_key'=>'processing:301','status'=>'processing','updated_at_gmt'=>$old,'locked_until_gmt'=>gmdate('Y-m-d H:i:s',time()+60)));
    $GLOBALS['wpdb']->seedQueue(array('id'=>302,'event_cursor'=>302,'dedupe_key'=>'failed:302','status'=>'failed','updated_at_gmt'=>$old));
    assert_same(100,MetisBot_AI_Webhook_Store::cleanup_old_logs()['deletedQueue']);
    assert_same(100,MetisBot_AI_Webhook_Store::cleanup_old_logs()['deletedQueue']);
    assert_same(5,MetisBot_AI_Webhook_Store::cleanup_old_logs()['deletedQueue']);
    assert_same(array('pending','processing','failed'),array_values(array_map(fn($r)=>$r['status'],$GLOBALS['wpdb']->queue)));
});

test_case('worker batch option is hard-clamped to 50 under oversized configuration',function(){
    qrb_reset(array('webhook_worker_batch_size'=>'999','webhook_url'=>'https://metisbot.ir/api/wordpress/webhook'));
    for($i=1;$i<=60;$i++){$key='product:'.$i;$payload=wp_json_encode(array('event'=>'product.updated','cursor'=>$i,'product'=>array('id'=>$i)));$GLOBALS['wpdb']->seedQueue(array('id'=>$i,'event_cursor'=>$i,'dedupe_key'=>$key,'event_name'=>'product.updated','object_type'=>'product','object_id'=>$i,'status'=>'pending','available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-1),'payload'=>$payload));$GLOBALS['wpdb']->seedSync(array('object_key'=>$key,'object_type'=>'product','object_id'=>$i,'last_cursor'=>$i,'status'=>'queued'));}
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $r=MetisBot_AI_Webhook_Store::run_worker('oversized-batch');
    assert_same(50,$r['processed']);assert_same(50,$r['sent']);assert_same(10,$r['remainingDue']);assert_count(50,$GLOBALS['wp_remote_calls']);
});

test_case('manual retry of a row that changed state after selection fails CAS and does not overwrite newer state',function(){
    qrb_reset();
    $db=new class {
        public $prefix='wp_'; public $queue; public $logs=array();
        public function __construct(){ $this->queue=array(array('id'=>9,'event_cursor'=>9,'dedupe_key'=>'product:9','event_name'=>'product.updated','object_id'=>9,'status'=>'failed','attempts'=>5)); }
        public function prepare($q){$a=func_get_args();array_shift($a);return array($q,$a);}
        public function get_row($p,$o=null){$row=$this->queue[0];$this->queue[0]['status']='pending';$this->queue[0]['event_cursor']=10;return $row;}
        public function update($table,$data,$where,$f=null,$wf=null){foreach($where as $k=>$v)if(!array_key_exists($k,$this->queue[0])||(string)$this->queue[0][$k]!== (string)$v)return 0;$this->queue[0]=array_merge($this->queue[0],$data);return 1;}
        public function insert($table,$data,$f=null){$this->logs[]=$data;return 1;}
        public function get_var($p){$q=is_array($p)?($p[0]??''):(string)$p;$a=is_array($p)?($p[1]??array()):array();if(strpos($q,'SELECT %i FROM %i WHERE %i = %s LIMIT 1')!==false&&($a[3]??'')===MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY)return wp_json_encode(array('value'=>MetisBot_AI_Webhook_Store::DB_VERSION));return null;}
    };
    $GLOBALS['wpdb']=$db;
    assert_false(MetisBot_AI_Webhook_Store::retry_failed_item(9));
    assert_same('pending',$GLOBALS['wpdb']->queue[0]['status']);assert_same(10,$GLOBALS['wpdb']->queue[0]['event_cursor']);
});


test_case('admin bulk retry wording matches bounded-batch behavior in Persian and English',function(){
    qrb_reset();$c=metisbot_test_connector();
    $GLOBALS['wp_admin_language']='fa_IR';$fa=invoke_private($c,'t',array('retry_all_failed'));$fac=invoke_private($c,'t',array('retry_all_confirm'));
    assert_contains('دسته',$fa);assert_not_contains('برای همه',$fa);assert_contains('محدود',$fac);assert_not_contains('همه ارسال‌های ناموفق',$fac);
    $GLOBALS['wp_admin_language']='en_US';$o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array());$o['ui_language']='en';metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);
    $en=invoke_private($c,'t',array('retry_all_failed'));$enc=invoke_private($c,'t',array('retry_all_confirm'));
    assert_contains('batch',$en);assert_not_contains('Retry all',$en);assert_contains('bounded batch',$enc);
});

exit(run_registered_tests());
