<?php
require_once __DIR__.'/../harness/framework.php';
function asf_child(){
    $root=dirname(__DIR__,2);$tmp=tempnam(sys_get_temp_dir(),'metisbot-as-fallback-').'.php';
    $wp=file_get_contents($root.'/tests/harness/wp-harness.php');
    $wp=preg_replace('/function as_next_scheduled_action\([^\n]+\n?/','',$wp);
    $wp=preg_replace('/^<\?php\s*/','',$wp);
    $code="<?php\n".$wp."\n";
    $code.="require_once ".var_export($root.'/tests/harness/wc-harness.php',true).";\n";
    $code.="require_once ".var_export($root.'/tests/harness/db-harness.php',true).";\n";
    $code.="if(!class_exists('WooCommerce')){class WooCommerce{}}\n";
    $code.="if(!class_exists('WP_Post')){class WP_Post{public \$ID=0,\$post_type='',\$post_status='',\$post_title='',\$post_content='',\$post_excerpt='',\$post_name='',\$post_parent=0,\$menu_order=0,\$post_modified_gmt='';public function __construct(\$a=array()){foreach(\$a as \$k=>\$v)\$this->\$k=\$v;}}}\n";
    $code.="if(!class_exists('WP_Term')){class WP_Term{public \$term_id=0,\$taxonomy='',\$name='',\$slug='',\$description='',\$parent=0,\$count=0;public function __construct(\$a=array()){foreach(\$a as \$k=>\$v)\$this->\$k=\$v;}}}\n";
    $code.="if(!defined('WC_VERSION'))define('WC_VERSION','10.9.3'); function sanitize_title(\$v){return sanitize_key(str_replace(' ','-',(string)\$v));} function mysql2date(\$f,\$d,\$t=true){\$ts=strtotime(\$d.' UTC');return \$ts?gmdate(\$f,\$ts):'';} function wp_is_post_revision(\$id){return false;} function wp_is_post_autosave(\$id){return false;} function get_object_taxonomies(\$type,\$output='names'){return array();}\n";
    $code.="require_once ".var_export($root.'/metisbot-ai.php',true)."; \$c=MetisBot_AI_Connector::instance(); \$m=new ReflectionMethod(\$c,'schedule_single_action');\$m->setAccessible(true); \$m->invoke(\$c,'metisbot_fallback',array('id'=>1),0); \$m->invoke(\$c,'metisbot_fallback',array('id'=>1),0); \$m->invoke(\$c,'metisbot_fallback',array('id'=>2),0); echo json_encode(array('has_as'=>function_exists('as_schedule_single_action'),'events'=>\$GLOBALS['wp_schedules']));\n";
    file_put_contents($tmp,$code);return $tmp;
}

test_case('WordPress Cron fallback is exercised when Action Scheduler functions are absent',function(){
    $tmp=asf_child();$out=array();$rc=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($tmp).' 2>&1',$out,$rc);@unlink($tmp);assert_same(0,$rc,implode("\n",$out));$d=json_decode(implode("\n",$out),true);assert_true(is_array($d));assert_false($d['has_as']);$events=array_values(array_filter($d['events'],fn($e)=>$e['hook']==='metisbot_fallback'));assert_count(2,$events);assert_same(array('id'=>1),$events[0]['args']);assert_same(array('id'=>2),$events[1]['args']);assert_same(false,$events[0]['schedule']);
});

test_case('source fallback branch never requires Action Scheduler as a hard dependency',function(){
    $src=file_get_contents(dirname(__DIR__,2).'/metisbot-ai.php');assert_contains("function_exists('as_next_scheduled_action')",$src);assert_contains("function_exists('as_schedule_single_action')",$src);assert_contains('wp_next_scheduled($hook, $args)',$src);assert_contains('wp_schedule_single_event($timestamp, $hook, $args)',$src);
});

exit(run_registered_tests());
