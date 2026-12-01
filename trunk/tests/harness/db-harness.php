<?php
final class MetisBot_Test_Wpdb {
    public $prefix='wp_'; public $options='wp_options'; public $posts='wp_posts'; public $terms='wp_terms'; public $term_taxonomy='wp_term_taxonomy'; public $insert_id=0; public $last_error='';
    public $queue=array(); public $sync=array(); public $logs=array(); public $config=array(); public $runtime=array(); public $locks=array(); public $counters=array(); public $existingTables=array(); public $legacyQueue=array(); public $legacySync=array(); public $legacyLogs=array(); public $sql=array(); public $tableDrops=array(); private $nextId=1; private $sqlOptions=array(); private $lastInsertId=0;
    public function get_charset_collate(){return '';}
    public function esc_like($v){return addcslashes((string)$v,'_%\\');}
    public function prepare($query,...$args){return array('__prepared'=>true,'query'=>$query,'args'=>$args);}
    private function u($p){return is_array($p)&&!empty($p['__prepared'])?array($p['query'],$p['args']):array((string)$p,array());}
    private function tableName($arg){return (string)$arg;}
    private function norm($row){return array_merge(array('id'=>0,'event_cursor'=>0,'dedupe_key'=>'','event_name'=>'','object_type'=>'','object_id'=>0,'parent_id'=>0,'status'=>'pending','attempts'=>0,'available_at_gmt'=>gmdate('Y-m-d H:i:s'),'locked_until_gmt'=>null,'last_error'=>null,'payload'=>'{}','created_at_gmt'=>gmdate('Y-m-d H:i:s'),'updated_at_gmt'=>gmdate('Y-m-d H:i:s'),'sent_at_gmt'=>null),$row);}
    private function legacyName($bucket,$key){
        $config=array('plugin_db_version'=>'metisbot_ai_db_version','webhook_db_version'=>'metisbot_ai_webhook_db_version','connector_options'=>'metisbot_ai_connector_options');
        $runtime=array('connector_logs'=>'metisbot_ai_connector_logs','initial_sync_state'=>'metisbot_ai_initial_sync_state','taxonomy_fanout_state'=>'metisbot_ai_taxonomy_fanout_state','runtime_diagnostics'=>'metisbot_ai_runtime_diagnostics','platform_circuit'=>'metisbot_ai_platform_circuit','self_runner_last_kick_at'=>'metisbot_ai_self_runner_last_kick_at','self_runner_last_result'=>'metisbot_ai_self_runner_last_result');
        if($bucket==='config')return $config[$key]??'';
        if($bucket==='runtime')return $runtime[$key]??'';
        if($bucket==='counter'&&$key==='webhook_cursor')return 'metisbot_ai_webhook_cursor';
        return '';
    }
    private function decoded($raw){$v=json_decode((string)$raw,true);return is_array($v)&&array_key_exists('value',$v)?$v['value']:$raw;}
    private function allowLegacyHandler($op,$bucket,$key,$raw=null){
        $legacy=$this->legacyName($bucket,$key);if($legacy==='')return true;
        if($op==='delete'&&isset($GLOBALS['wp_delete_option_handler'])&&is_callable($GLOBALS['wp_delete_option_handler']))return call_user_func($GLOBALS['wp_delete_option_handler'],$legacy)!==false;
        if($op==='add'&&isset($GLOBALS['wp_add_option_handler'])&&is_callable($GLOBALS['wp_add_option_handler']))return call_user_func($GLOBALS['wp_add_option_handler'],$legacy,$this->decoded($raw),'','no')!==false;
        if($op==='update'&&isset($GLOBALS['wp_update_option_handler'])&&is_callable($GLOBALS['wp_update_option_handler']))return call_user_func($GLOBALS['wp_update_option_handler'],$legacy,$this->decoded($raw),false)!==false;
        return true;
    }
    public function query($prepared){ [$q,$a]=$this->u($prepared); $this->sql[]=array($q,$a);
        if (stripos($q,'DROP TABLE IF EXISTS')!==false){$table=(string)($a[0]??'');$this->tableDrops[]=$table;unset($this->existingTables[$table]);if(strpos($table,'metis_config')!==false)$this->config=array();elseif(strpos($table,'metis_runtime_state')!==false)$this->runtime=array();elseif(strpos($table,'metis_locks')!==false)$this->locks=array();elseif(strpos($table,'metis_counters')!==false)$this->counters=array();elseif(strpos($table,'metis_webhook_queue')!==false||strpos($table,'metisbot_ai_webhook_queue')!==false)$this->queue=array();elseif(strpos($table,'metis_webhook_logs')!==false||strpos($table,'metisbot_ai_webhook_logs')!==false)$this->logs=array();elseif(strpos($table,'metis_sync_state')!==false||strpos($table,'metisbot_ai_sync_state')!==false)$this->sync=array();return 1;}
        if (strpos($q,'INSERT INTO %i (config_key, config_value, updated_at_gmt)')!==false){$key=(string)($a[1]??'');$raw=(string)($a[2]??'');if(!$this->allowLegacyHandler('update','config',$key,$raw)){$this->last_error='injected config persistence failure';return false;}$this->config[$key]=$raw;$this->existingTables[(string)($a[0]??'')]=true;return 1;}
        if (strpos($q,'INSERT INTO %i (state_key, state_value, expires_at_gmt, updated_at_gmt)')!==false){$key=(string)($a[1]??'');$raw=(string)($a[2]??'');if(!$this->allowLegacyHandler('update','runtime',$key,$raw)){$this->last_error='injected runtime persistence failure';return false;}$this->runtime[$key]=array('state_value'=>$raw,'expires_at_gmt'=>$a[3]??null,'updated_at_gmt'=>(string)($a[4]??''));$this->existingTables[(string)($a[0]??'')]=true;return 1;}
        if (strpos($q,'INSERT INTO %i (counter_key, counter_value, updated_at_gmt)')!==false && strpos($q,'GREATEST(counter_value')!==false){$key=(string)($a[1]??'');$value=(int)($a[2]??0);$op=array_key_exists($key,$this->counters)?'update':'add';if(!$this->allowLegacyHandler($op,'counter',$key,$value)){$this->last_error='injected counter persistence failure';return false;}$this->counters[$key]=max((int)($this->counters[$key]??0),$value);$this->existingTables[(string)($a[0]??'')]=true;return 1;}
        if (strpos($q,'INSERT INTO %i (counter_key, counter_value, updated_at_gmt)')!==false && strpos($q,'LAST_INSERT_ID(1)')!==false){$key=(string)($a[1]??'');$next=((int)($this->counters[$key]??0))+1;$this->counters[$key]=$next;$this->lastInsertId=$next;$this->existingTables[(string)($a[0]??'')]=true;return 1;}
        if (strpos($q,'INSERT IGNORE INTO %i (lock_key, token, expires_at, heartbeat_at, updated_at_gmt)')!==false){$key=(string)($a[1]??'');if(isset($this->locks[$key]))return 0;$this->locks[$key]=array('token'=>(string)($a[2]??''),'expires_at'=>(int)($a[3]??0),'heartbeat_at'=>(int)($a[4]??0),'updated_at_gmt'=>(string)($a[5]??''));return 1;}
        if (strpos($q,'UPDATE %i SET token = %s, expires_at = %d, heartbeat_at = %d, updated_at_gmt = %s WHERE lock_key = %s AND token = %s AND expires_at = %d')!==false){$key=(string)($a[5]??'');$oldToken=(string)($a[6]??'');$oldExpires=(int)($a[7]??0);if(isset($this->locks[$key])&&$this->locks[$key]['token']===$oldToken&&(int)$this->locks[$key]['expires_at']===$oldExpires){$this->locks[$key]=array('token'=>(string)($a[1]??''),'expires_at'=>(int)($a[2]??0),'heartbeat_at'=>(int)($a[3]??0),'updated_at_gmt'=>(string)($a[4]??''));return 1;}return 0;}
        if (strpos($q,'UPDATE %i SET expires_at = %d, heartbeat_at = %d, updated_at_gmt = %s WHERE lock_key = %s AND token = %s')!==false){$key=(string)($a[4]??'');$token=(string)($a[5]??'');if(isset($this->locks[$key])&&$this->locks[$key]['token']===$token){$this->locks[$key]['expires_at']=(int)($a[1]??0);$this->locks[$key]['heartbeat_at']=(int)($a[2]??0);$this->locks[$key]['updated_at_gmt']=(string)($a[3]??'');return 1;}return 0;}
        if (strpos($q,'DELETE FROM %i WHERE lock_key = %s AND token = %s')!==false){$key=(string)($a[1]??'');$token=(string)($a[2]??'');if(isset($this->locks[$key])&&$this->locks[$key]['token']===$token){unset($this->locks[$key]);return 1;}return 0;}
        if (strpos($q,'DELETE FROM %i WHERE counter_key = %s')!==false){$key=(string)($a[1]??'');$had=array_key_exists($key,$this->counters);unset($this->counters[$key]);return $had?1:0;}
        if (trim($q)==='DELETE FROM %i'){ $table=(string)($a[0]??''); if(strpos($table,'metis_locks')!==false){$n=count($this->locks);$this->locks=array();return $n;} return 0; }
        if (strpos($q,'DELETE FROM %i WHERE %i = %s')!==false){$table=(string)($a[0]??'');$key=(string)($a[2]??'');if(strpos($table,'metis_config')!==false){if(!$this->allowLegacyHandler('delete','config',$key)){$this->last_error='injected config delete failure';return false;}$had=array_key_exists($key,$this->config);unset($this->config[$key]);return $had?1:0;}if(strpos($table,'metis_runtime_state')!==false){if(!$this->allowLegacyHandler('delete','runtime',$key)){$this->last_error='injected runtime delete failure';return false;}$had=array_key_exists($key,$this->runtime);unset($this->runtime[$key]);return $had?1:0;}return 0;}
        if (strpos($q,'INSERT IGNORE INTO %i SELECT * FROM %i')!==false){$new=(string)($a[0]??'');$old=(string)($a[1]??'');if(strpos($new,'metis_webhook_queue')!==false&&strpos($old,'metisbot_ai_webhook_queue')!==false){foreach($this->legacyQueue as $r)$this->seedQueue($r);return count($this->legacyQueue);}if(strpos($new,'metis_webhook_logs')!==false&&strpos($old,'metisbot_ai_webhook_logs')!==false){$this->logs=array_merge($this->logs,$this->legacyLogs);return count($this->legacyLogs);}if(strpos($new,'metis_sync_state')!==false&&strpos($old,'metisbot_ai_sync_state')!==false){foreach($this->legacySync as $r)$this->seedSync($r);return count($this->legacySync);}return 0;}
        if (strpos($q,"INSERT IGNORE INTO %i (option_name, option_value, autoload)")!==false){$key=$a[1]??'';$value=$a[2]??''; if(array_key_exists($key,$this->sqlOptions))return 0;$this->sqlOptions[$key]=$value;return 1;}
        if (strpos($q,'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s')!==false){$new=$a[1]??'';$key=$a[2]??'';$old=$a[3]??'';if(array_key_exists($key,$this->sqlOptions)&&$this->sqlOptions[$key]===$old){$this->sqlOptions[$key]=$new;return 1;}return 0;}
        if (strpos($q,'DELETE FROM %i WHERE option_name = %s AND option_value = %s')!==false){$key=$a[1]??'';$old=$a[2]??'';if(array_key_exists($key,$this->sqlOptions)&&$this->sqlOptions[$key]===$old){unset($this->sqlOptions[$key]);return 1;}return 0;}
        if (strpos($q,'DELETE FROM %i WHERE option_name LIKE %s')!==false){$like=$a[1]??'';$prefix=str_replace(array('\\_','\\%','\\\\'),array('_','%','\\'),rtrim($like,'%'));$n=0;foreach(array_keys($this->sqlOptions) as $k)if(strpos($k,$prefix)===0){unset($this->sqlOptions[$k]);$n++;}return $n;}
        if (strpos($q,"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, LAST_INSERT_ID(1), 'no') ON DUPLICATE KEY UPDATE")!==false){$key=$a[1]??'';$current=array_key_exists($key,$this->sqlOptions)?(int)$this->sqlOptions[$key]:0;$next=$current+1;$this->sqlOptions[$key]=(string)$next;$this->lastInsertId=$next;return 1;}
        if (strpos($q,'INSERT INTO wp_metisbot_ai_webhook_queue')!==false || (strpos($q,'INSERT INTO ')!==false && strpos($q,'ON DUPLICATE KEY UPDATE')!==false && strpos($q,'dedupe_key')!==false)){
            $row=$this->norm(array('event_cursor'=>(int)($a[0]??0),'dedupe_key'=>(string)($a[1]??''),'event_name'=>(string)($a[2]??''),'object_type'=>(string)($a[3]??''),'object_id'=>(int)($a[4]??0),'parent_id'=>(int)($a[5]??0),'available_at_gmt'=>(string)($a[6]??''),'payload'=>(string)($a[7]??'{}'),'created_at_gmt'=>(string)($a[8]??''),'updated_at_gmt'=>(string)($a[9]??'')));
            foreach($this->queue as $i=>$old){if($old['dedupe_key']===$row['dedupe_key']){$id=$old['id'];$row['id']=$id;$row['created_at_gmt']=$old['created_at_gmt'];$this->queue[$i]=$row;$this->insert_id=$id;return 2;}}
            $row['id']=$this->nextId++;$this->queue[]=$row;$this->insert_id=$row['id'];return 1;
        }
        if (strpos($q,"UPDATE %i SET status='pending', locked_until_gmt=NULL")!==false){$now=$a[1]??gmdate('Y-m-d H:i:s');$cut=$a[2]??$now;$n=0;foreach($this->queue as &$r){if($r['status']==='processing'&&$r['locked_until_gmt']!==null&&$r['locked_until_gmt']<$cut){$r['status']='pending';$r['locked_until_gmt']=null;$r['updated_at_gmt']=$now;$n++;}}unset($r);return $n;}
        if (strpos($q,'DELETE FROM %i WHERE created_at_gmt < %s LIMIT %d')!==false){$cut=$a[1]??'';$lim=(int)($a[2]??1000);$n=0;$keep=array();foreach($this->logs as $r){if($n<$lim&&$r['created_at_gmt']<$cut){$n++;continue;}$keep[]=$r;}$this->logs=$keep;return $n;}
        if (strpos($q,"DELETE FROM %i WHERE status = 'sent' AND updated_at_gmt < %s LIMIT %d")!==false){$cut=$a[1]??'';$lim=(int)($a[2]??1000);$n=0;$keep=array();foreach($this->queue as $r){if($n<$lim&&$r['status']==='sent'&&$r['updated_at_gmt']<$cut){$n++;continue;}$keep[]=$r;}$this->queue=$keep;return $n;}
        if (strpos($q,'INSERT INTO wp_metisbot_ai_sync_state')!==false || (strpos($q,'INSERT INTO ')!==false&&strpos($q,'object_key')!==false&&strpos($q,'ON DUPLICATE KEY UPDATE')!==false&&strpos($q,'last_cursor')!==false)){
            $row=array('object_key'=>(string)($a[0]??''),'object_type'=>(string)($a[1]??''),'object_id'=>(int)($a[2]??0),'subtype'=>(string)($a[3]??''),'last_cursor'=>(int)($a[4]??0),'last_event_name'=>(string)($a[5]??''),'status'=>(string)($a[6]??''),'last_checksum'=>(string)($a[7]??''),'queued_at_gmt'=>$a[8]??null,'sent_at_gmt'=>$a[9]??null,'failed_at_gmt'=>$a[10]??null,'updated_at_gmt'=>$a[11]??'','last_error'=>$a[12]??'');
            $this->sync[$row['object_key']]=$row; return 1;
        }
        return 1;
    }
    public function get_col($prepared){[$q,$a]=$this->u($prepared);
        if(strpos($q,'SELECT option_name FROM %i WHERE option_name LIKE %s')!==false){$like=$a[1]??'';$prefix=str_replace(array('\\_','\\%','\\\\'),array('_','%','\\'),rtrim($like,'%'));$out=array();foreach(array_keys($this->sqlOptions) as $k)if(strpos($k,$prefix)===0)$out[]=$k;sort($out,SORT_STRING);return $out;}
        return array();
    }
    public function get_var($prepared){[$q,$a]=$this->u($prepared);
        if(trim($q)==='SELECT LAST_INSERT_ID()'){return $this->lastInsertId;}
        if(strpos($q,'SHOW TABLES LIKE %s')!==false){$table=(string)($a[0]??'');return !empty($this->existingTables[$table])?$table:null;}
        if(strpos($q,'SELECT %i FROM %i WHERE %i = %s LIMIT 1')!==false){$column=(string)($a[0]??'');$table=(string)($a[1]??'');$key=(string)($a[3]??'');if(strpos($table,'metis_config')!==false)return $this->config[$key]??null;if(strpos($table,'metis_runtime_state')!==false)return isset($this->runtime[$key])?$this->runtime[$key]['state_value']:null;return null;}
        if(strpos($q,'SELECT counter_value FROM %i WHERE counter_key = %s LIMIT 1')!==false){$key=(string)($a[1]??'');return array_key_exists($key,$this->counters)?$this->counters[$key]:null;}
        if(strpos($q,'SELECT option_value FROM %i WHERE option_name = %s')!==false){return $this->sqlOptions[$a[1]??'']??null;}
        if(strpos($q,'SELECT dedupe_key FROM %i WHERE id=%d AND event_cursor=%d')!==false){$id=(int)($a[1]??0);$c=(int)($a[2]??0);foreach($this->queue as $r)if((int)$r['id']===$id&&(int)$r['event_cursor']===$c)return $r['dedupe_key'];return null;}
        if(strpos($q,"SELECT COUNT(*) FROM %i WHERE status = 'pending'")!==false){$now=$a[1]??gmdate('Y-m-d H:i:s');return count(array_filter($this->queue,fn($r)=>$r['status']==='pending'&&$r['available_at_gmt']<=$now));}
        if(strpos($q,"SELECT MIN(created_at_gmt) FROM %i WHERE status='pending'")!==false){$x=array_column(array_values(array_filter($this->queue,fn($r)=>$r['status']==='pending')),'created_at_gmt');return $x?min($x):null;}
        if(strpos($q,"SELECT MAX(sent_at_gmt) FROM %i WHERE status='sent'")!==false){$x=array_filter(array_column(array_values(array_filter($this->queue,fn($r)=>$r['status']==='sent')),'sent_at_gmt'));return $x?max($x):null;}
        if(strpos($q,"SELECT MAX(updated_at_gmt) FROM %i WHERE status='failed'")!==false){$x=array_column(array_values(array_filter($this->queue,fn($r)=>$r['status']==='failed')),'updated_at_gmt');return $x?max($x):null;}
        return null;
    }
    public function get_row($prepared,$output=null){[$q,$a]=$this->u($prepared);
        if(strpos($q,'SELECT state_value, expires_at_gmt FROM %i WHERE state_key = %s LIMIT 1')!==false){$key=(string)($a[1]??'');return $this->runtime[$key]??null;}
        if(strpos($q,'SELECT token, expires_at FROM %i WHERE lock_key = %s LIMIT 1')!==false){$key=(string)($a[1]??'');return $this->locks[$key]??null;}
        if(strpos($q,"WHERE id=%d AND status='failed'")!==false){$id=(int)($a[1]??0);foreach($this->queue as $r)if((int)$r['id']===$id&&$r['status']==='failed')return $r;}return null;}
    public function get_results($prepared,$output=null){[$q,$a]=$this->u($prepared);
        if(strpos($q,"WHERE status = 'pending'")!==false && strpos($q,'ORDER BY event_cursor ASC')!==false){$now=$a[1]??gmdate('Y-m-d H:i:s');$lock=$a[2]??$now;$lim=(int)($a[3]??10);$r=array_values(array_filter($this->queue,fn($x)=>$x['status']==='pending'&&$x['available_at_gmt']<=$now&&($x['locked_until_gmt']===null||$x['locked_until_gmt']<$lock)));usort($r,fn($x,$y)=>(int)$x['event_cursor']<=>(int)$y['event_cursor']);return array_slice($r,0,$lim);}
        if(strpos($q,'SELECT status, COUNT(*) AS c FROM %i GROUP BY status')!==false){$isSync=(string)($a[0]??'')===$this->prefix.'metis_sync_state';$src=$isSync?array_values($this->sync):$this->queue;$counts=array();foreach($src as $r)$counts[$r['status']]=($counts[$r['status']]??0)+1;$out=array();foreach($counts as $s=>$c)$out[]=array('status'=>$s,'c'=>$c);return $out;}
        if(strpos($q,"WHERE status='failed' ORDER BY event_cursor ASC")!==false){$r=array_values(array_filter($this->queue,fn($x)=>$x['status']==='failed'));usort($r,fn($x,$y)=>(int)$x['event_cursor']<=>(int)$y['event_cursor']);$lim=strpos($q,'LIMIT %d')!==false?(int)($a[1]??count($r)):count($r);return array_slice($r,0,$lim);}
        if(strpos($q,"WHERE status IN ('pending','processing','failed')")!==false){$lim=(int)($a[1]??50);$r=array_values(array_filter($this->queue,fn($x)=>in_array($x['status'],array('pending','processing','failed'),true)));usort($r,fn($x,$y)=>strcmp($y['updated_at_gmt'],$x['updated_at_gmt']));return array_slice($r,0,$lim);}
        if(strpos($q,'WHERE status = %s ORDER BY updated_at_gmt DESC')!==false){$status=(string)($a[1]??'');$lim=(int)($a[2]??50);$r=array_values(array_filter($this->queue,fn($x)=>$x['status']===$status));usort($r,fn($x,$y)=>strcmp($y['updated_at_gmt'],$x['updated_at_gmt']));return array_slice($r,0,$lim);}
        if(strpos($q,'FROM %i ORDER BY updated_at_gmt DESC LIMIT %d')!==false){$lim=(int)($a[1]??50);$r=$this->queue;usort($r,fn($x,$y)=>strcmp($y['updated_at_gmt'],$x['updated_at_gmt']));return array_slice($r,0,$lim);}
        if(strpos($q,"WHERE status <> 'synced'")!==false){$lim=(int)($a[1]??50);$r=array_values(array_filter($this->sync,fn($x)=>$x['status']!=='synced'));usort($r,fn($x,$y)=>strcmp($y['updated_at_gmt'],$x['updated_at_gmt']));return array_slice($r,0,$lim);}
        return array();
    }
    public function update($table,$data,$where,$format=null,$whereFormat=null){
        if($table===$this->prefix.'metis_webhook_queue'||$table===$this->prefix.'metisbot_ai_webhook_queue'){$n=0;foreach($this->queue as &$r){$ok=true;foreach($where as $k=>$v)if(!array_key_exists($k,$r)||(string)$r[$k]!== (string)$v){$ok=false;break;}if($ok){$r=array_merge($r,$data);$n++;break;}}unset($r);return $n;}
        if($table===$this->prefix.'metis_sync_state'){$key=$where['object_key']??'';if(isset($this->sync[$key])){foreach($where as $k=>$v)if(!array_key_exists($k,$this->sync[$key])||(string)$this->sync[$key][$k]!== (string)$v)return 0;$this->sync[$key]=array_merge($this->sync[$key],$data);return 1;}return 0;} return 0;
    }
    public function insert($table,$data,$format=null){if($table===$this->prefix.'metis_webhook_logs'||$table===$this->prefix.'metisbot_ai_webhook_logs'){$data['id']=count($this->logs)+1;$this->logs[]=$data;$this->insert_id=$data['id'];return 1;}return 1;}
    public function delete($table,$where,$format=null){return 0;}
    public function seedQueue($row){$row=$this->norm($row);if(!$row['id'])$row['id']=$this->nextId++;else $this->nextId=max($this->nextId,$row['id']+1);$this->queue[]=$row;return $row['id'];}
    public function seedSync($row){$row=array_merge(array('object_key'=>'','object_type'=>'','object_id'=>0,'subtype'=>'','last_cursor'=>0,'last_event_name'=>'','status'=>'queued','last_checksum'=>'','queued_at_gmt'=>null,'sent_at_gmt'=>null,'failed_at_gmt'=>null,'updated_at_gmt'=>gmdate('Y-m-d H:i:s'),'last_error'=>''),$row);$this->sync[$row['object_key']]=$row;}
    public function markTableExists($table){$this->existingTables[(string)$table]=true;}
    public function configRaw($key){return $this->config[$key]??null;}
    public function runtimeRaw($key){return $this->runtime[$key]??null;}
    public function counterValue($key){return $this->counters[$key]??null;}
    public function sqlOption($key,$value=null){if(func_num_args()===2)$this->sqlOptions[$key]=(string)$value;return $this->sqlOptions[$key]??null;}
}
$GLOBALS['wpdb']=new MetisBot_Test_Wpdb();
function metisbot_test_reset_db(){ $GLOBALS['wpdb']=new MetisBot_Test_Wpdb(); }
