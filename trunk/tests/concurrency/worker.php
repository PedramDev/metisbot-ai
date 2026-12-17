<?php
if($argc<4){fwrite(STDERR,"usage: worker.php <mode> <state> <arg>\n");exit(2);} $mode=$argv[1];$state=$argv[2];$arg=$argv[3];
define('ABSPATH',__DIR__.'/');
if(!defined('ARRAY_A'))define('ARRAY_A','ARRAY_A');
function absint($v){return abs((int)$v);} function sanitize_key($v){return preg_replace('/[^a-z0-9_\-]/','',strtolower((string)$v));} function sanitize_text_field($v){return trim(strip_tags((string)$v));} function wp_strip_all_tags($v){return strip_tags((string)$v);} function wp_json_encode($v,$flags=0){return json_encode($v,$flags);} function wp_generate_uuid4(){return bin2hex(random_bytes(16));} function wp_cache_delete(){return true;}
// Bug hunt 5 C1: the cursor stays a plain counter here, so the allocations can be checked for gaps.
if(!function_exists('apply_filters')){function apply_filters($hook,$value){return $hook==='metisbot_ai_webhook_cursor_floor'?1:$value;}}
require_once __DIR__.'/shared-wpdb.php';
$GLOBALS['wpdb']=new MetisBot_Shared_Wpdb($state);
function get_option($key,$default=false){return $GLOBALS['wpdb']->optionGet($key,$default);} function update_option($key,$value,$autoload=null){return $GLOBALS['wpdb']->optionSet($key,$value);} function delete_option($key){return $GLOBALS['wpdb']->optionDelete($key);}
$root=dirname(__DIR__,2);
if(!class_exists('MetisBot_AI_Connector')){final class MetisBot_AI_Connector{const OPTION_NAME='metisbot_ai_connector_options';public static function default_options(){return array('self_runner_enabled'=>'0','webhook_cleanup_batch_size'=>'100','webhook_max_attempts'=>'5','webhook_http_timeout_seconds'=>'8','webhook_enabled'=>'1','webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','integration_token'=>'test-token','remote_policy'=>array(),'capabilities'=>array());}}}
require_once $root.'/includes/class-metisbot-ai-storage.php';
require_once $root.'/includes/class-metisbot-ai-lock.php';
if($mode==='lock'){$t=MetisBot_AI_Lock::acquire('concurrency',30);echo $t!==false?'ACQUIRED':'BLOCKED';exit(0);}
if($mode==='cursor'){
  require_once $root.'/includes/class-metisbot-ai-webhook-store.php';
  $m=new ReflectionMethod('MetisBot_AI_Webhook_Store','next_cursor');$m->setAccessible(true);echo (string)$m->invoke(null);exit(0);
}
if($mode==='upsert'){
  require_once $root.'/includes/class-metisbot-ai-webhook-store.php';
  $i=(int)$arg;$m=new ReflectionMethod('MetisBot_AI_Webhook_Store','atomic_upsert_queue_item');$m->setAccessible(true);
  $row=array('event_cursor'=>$i,'dedupe_key'=>'product:42','event_name'=>'product.updated','object_type'=>'product','object_id'=>42,'parent_id'=>0,'available_at_gmt'=>'2026-08-25 00:00:00','payload'=>json_encode(array('seq'=>$i)),'created_at_gmt'=>'2026-08-25 00:00:00','updated_at_gmt'=>'2026-08-25 00:00:00');
  $id=$m->invoke(null,$row);echo 'ID='.$id.';SEQ='.$i;exit(0);
}

if($mode==='upsert-key'){
  require_once $root.'/includes/class-metisbot-ai-webhook-store.php';
  $i=(int)$arg;$m=new ReflectionMethod('MetisBot_AI_Webhook_Store','atomic_upsert_queue_item');$m->setAccessible(true);
  $key='product:'.$i;
  $row=array('event_cursor'=>$i,'dedupe_key'=>$key,'event_name'=>'product.updated','object_type'=>'product','object_id'=>$i,'parent_id'=>0,'available_at_gmt'=>'2026-08-25 00:00:00','payload'=>json_encode(array('seq'=>$i)),'created_at_gmt'=>'2026-08-25 00:00:00','updated_at_gmt'=>'2026-08-25 00:00:00');
  $id=$m->invoke(null,$row);echo 'ID='.$id.';KEY='.$key;exit(0);
}
if($mode==='circuit-probe'){
  require_once $root.'/includes/class-metisbot-ai-circuit-breaker.php';
  $g=MetisBot_AI_Circuit_Breaker::before_request();
  echo (!empty($g['allowed'])?'ALLOWED':'BLOCKED').';STATE='.(string)$g['state'];
  exit(0);
}

if($mode==='retry-one'){
  require_once $root.'/includes/class-metisbot-ai-webhook-store.php';
  echo MetisBot_AI_Webhook_Store::retry_failed_item((int)$arg)?'RETRIED':'BLOCKED';exit(0);
}
if($mode==='retry-all'){
  require_once $root.'/includes/class-metisbot-ai-webhook-store.php';
  echo 'COUNT='.MetisBot_AI_Webhook_Store::retry_all_failed();exit(0);
}
if($mode==='retry-upsert-race'){
  require_once $root.'/includes/class-metisbot-ai-webhook-store.php';
  $i=(int)$arg;
  if($i===1){echo MetisBot_AI_Webhook_Store::retry_failed_item(1)?'RETRIED':'BLOCKED';exit(0);}
  $m=new ReflectionMethod('MetisBot_AI_Webhook_Store','atomic_upsert_queue_item');$m->setAccessible(true);
  $row=array('event_cursor'=>901,'dedupe_key'=>'product:900','event_name'=>'product.updated','object_type'=>'product','object_id'=>900,'parent_id'=>0,'available_at_gmt'=>'2026-08-26 00:00:00','payload'=>json_encode(array('seq'=>901)),'created_at_gmt'=>'2026-08-26 00:00:00','updated_at_gmt'=>'2026-08-26 00:00:00');
  $id=$m->invoke(null,$row);echo 'UPSERT='.$id;exit(0);
}
fwrite(STDERR,'unknown mode');exit(2);
