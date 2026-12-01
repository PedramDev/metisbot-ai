<?php
require_once __DIR__.'/../harness/load-plugin.php';

function occ_reset(){metisbot_test_reset_all();$GLOBALS['wp_cache_deletes']=array();}
function occ_assert_no_option_cache_mutation(){assert_count(0,$GLOBALS['wp_cache_deletes'],'Metis-owned SQL storage must not invalidate WordPress options cache');}

final class MetisBot_Object_Cache_Fault_Wpdb
{
    public $prefix; public $options; public $posts; public $terms; public $term_taxonomy; public $insert_id=0; public $last_error='';
    public $queue; public $sync; public $logs; public $config; public $runtime; public $locks; public $counters;
    private $base; private $mode;
    public function __construct($base,$mode){$this->base=$base;$this->mode=(string)$mode;foreach(array('prefix','options','posts','terms','term_taxonomy','insert_id') as $p)$this->{$p}=$base->{$p};foreach(array('queue','sync','logs','config','runtime','locks','counters') as $p)$this->{$p}=&$base->{$p};}
    public function get_charset_collate(){return $this->base->get_charset_collate();}
    public function esc_like($v){return $this->base->esc_like($v);}
    public function prepare(){return call_user_func_array(array($this->base,'prepare'),func_get_args());}
    public function query($prepared){$raw=is_array($prepared)&&isset($prepared['query'])?$prepared['query']:(string)$prepared;if($this->mode==='lock-delete'&&trim($raw)==='DELETE FROM %i'){$this->last_error='injected lock delete failure';return false;}$r=$this->base->query($prepared);$this->last_error=$this->base->last_error;return $r;}
    public function get_var($p){$r=$this->base->get_var($p);$this->last_error=$this->base->last_error;return $r;}
    public function get_row($p,$o=null){$r=$this->base->get_row($p,$o);$this->last_error=$this->base->last_error;return $r;}
    public function get_results($p,$o=null){$r=$this->base->get_results($p,$o);$this->last_error=$this->base->last_error;return $r;}
    public function get_col($p){$r=$this->base->get_col($p);$this->last_error=$this->base->last_error;return $r;}
    public function update($t,$d,$w,$f=null,$wf=null){return $this->base->update($t,$d,$w,$f,$wf);}
    public function insert($t,$d,$f=null){return $this->base->insert($t,$d,$f);}
    public function delete($t,$w,$f=null){return $this->base->delete($t,$w,$f);}
}

test_case('lock acquire writes only metis_locks and never touches WordPress option cache',function(){occ_reset();$token=MetisBot_AI_Lock::acquire('cache-acquire',60);assert_true(is_string($token)&&$token!=='');assert_true(isset($GLOBALS['wpdb']->locks['cache-acquire']));assert_same(null,$GLOBALS['wpdb']->sqlOption('_metisbot_ai_lock_cache-acquire'));occ_assert_no_option_cache_mutation();});
test_case('lock renew updates metis_locks without touching WordPress option cache',function(){occ_reset();$token=MetisBot_AI_Lock::acquire('cache-renew',60);$before=$GLOBALS['wpdb']->locks['cache-renew']['expires_at'];$GLOBALS['wp_cache_deletes']=array();assert_true(MetisBot_AI_Lock::renew('cache-renew',$token,120));assert_true($GLOBALS['wpdb']->locks['cache-renew']['expires_at']>=$before);occ_assert_no_option_cache_mutation();});
test_case('lock release removes only caller-owned metis lease without touching option cache',function(){occ_reset();$token=MetisBot_AI_Lock::acquire('cache-release',60);$GLOBALS['wp_cache_deletes']=array();assert_true(MetisBot_AI_Lock::release('cache-release',$token));assert_false(isset($GLOBALS['wpdb']->locks['cache-release']));occ_assert_no_option_cache_mutation();});
test_case('bulk lock cleanup clears metis_locks but leaves unrelated wp_options and its cache untouched',function(){occ_reset();assert_true((bool)MetisBot_AI_Lock::acquire('cache-bulk-a',60));assert_true((bool)MetisBot_AI_Lock::acquire('cache-bulk-b',60));$GLOBALS['wpdb']->sqlOption('_unrelated_lock_like_option','foreign');$GLOBALS['wp_cache_deletes']=array();assert_true(MetisBot_AI_Lock::delete_all());assert_count(0,$GLOBALS['wpdb']->locks);assert_same('foreign',$GLOBALS['wpdb']->sqlOption('_unrelated_lock_like_option'));occ_assert_no_option_cache_mutation();});
test_case('bulk lock cleanup database failure is fail closed and preserves existing leases',function(){occ_reset();$base=$GLOBALS['wpdb'];$token=MetisBot_AI_Lock::acquire('cache-delete-fail',60);assert_true(is_string($token));$GLOBALS['wpdb']=new MetisBot_Object_Cache_Fault_Wpdb($base,'lock-delete');assert_false(MetisBot_AI_Lock::delete_all());assert_true(MetisBot_AI_Lock::last_failure_was_db_error());assert_true(isset($base->locks['cache-delete-fail']));occ_assert_no_option_cache_mutation();$GLOBALS['wpdb']=$base;});
test_case('atomic cursor increment writes only metis_counters and not wp_options or option cache',function(){occ_reset();$value=invoke_private_static('MetisBot_AI_Webhook_Store','next_cursor',array());assert_same(1,$value);assert_same(1,$GLOBALS['wpdb']->counterValue(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY));assert_same(null,$GLOBALS['wpdb']->sqlOption(MetisBot_AI_Webhook_Store::CURSOR_OPTION));occ_assert_no_option_cache_mutation();});
test_case('each atomic cursor write advances metis counter without option-cache invalidation',function(){occ_reset();assert_same(1,invoke_private_static('MetisBot_AI_Webhook_Store','next_cursor',array()));$GLOBALS['wp_cache_deletes']=array();assert_same(2,invoke_private_static('MetisBot_AI_Webhook_Store','next_cursor',array()));assert_same(2,$GLOBALS['wpdb']->counterValue(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY));occ_assert_no_option_cache_mutation();});

exit(run_registered_tests());
