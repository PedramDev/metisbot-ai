<?php
require_once __DIR__.'/../harness/load-plugin.php';
function drc_root(){return dirname(__DIR__,2);}

test_case('WooCommerce HPOS compatibility hook declares custom order tables compatible when FeaturesUtil exists',function(){
    if(!class_exists('MetisBot_Test_FeaturesUtil')){
        class MetisBot_Test_FeaturesUtil { public static $calls=array(); public static function declare_compatibility($feature,$file,$compatible){self::$calls[]=array($feature,$file,$compatible);} }
        class_alias('MetisBot_Test_FeaturesUtil','Automattic\\WooCommerce\\Utilities\\FeaturesUtil');
    }
    MetisBot_Test_FeaturesUtil::$calls=array();
    do_action('before_woocommerce_init');
    assert_count(1,MetisBot_Test_FeaturesUtil::$calls);
    assert_same('custom_order_tables',MetisBot_Test_FeaturesUtil::$calls[0][0]);
    assert_true(MetisBot_Test_FeaturesUtil::$calls[0][2]===true);
    assert_contains('metisbot-ai.php',MetisBot_Test_FeaturesUtil::$calls[0][1]);
});

test_case('admin CSS and JS assets exist are nonempty and use current plugin version when enqueued',function(){
    metisbot_test_reset_all(); $c=metisbot_test_connector(); $c->enqueue_admin_assets('settings_page_metisbot-ai');
    foreach(array('assets/admin.css','assets/admin.js') as $rel){$p=drc_root().'/'.$rel;assert_true(is_file($p),$rel);assert_true(filesize($p)>100,$rel.' unexpectedly empty');}
    assert_same(MetisBot_AI_Connector::VERSION,$GLOBALS['wp_enqueued_styles']['metisbot-ai-admin']['ver']);
    assert_same(MetisBot_AI_Connector::VERSION,$GLOBALS['wp_registered_scripts']['metisbot-ai-admin']['ver']);
});

test_case('Persian localization distribution files are present and GNU MO header is valid',function(){
    $root=drc_root().'/languages';
    foreach(array('metisbot-ai-fa_IR.po','metisbot-ai-fa_IR.mo','metisbot-ai.pot') as $name){assert_true(is_file($root.'/'.$name),$name);assert_true(filesize($root.'/'.$name)>20,$name);}
    $magic=file_get_contents($root.'/metisbot-ai-fa_IR.mo',false,null,0,4); assert_true(in_array(bin2hex($magic),array('de120495','950412de'),true),'invalid MO magic '.bin2hex($magic));
    $po=file_get_contents($root.'/metisbot-ai-fa_IR.po'); assert_contains('Language: fa_IR',$po); assert_contains('Content-Type: text/plain; charset=UTF-8',$po);
});

test_case('directory index guards exist so plugin subdirectories do not expose generated listings',function(){
    foreach(array('index.php','includes/index.php','assets/index.php','languages/index.php') as $rel){$p=drc_root().'/'.$rel;assert_true(is_file($p),$rel);$src=file_get_contents($p);assert_not_contains('<?=', $src);}
});

test_case('readme and plugin metadata advertise the same tested platform contract',function(){
    $main=file_get_contents(drc_root().'/metisbot-ai.php');$readme=file_get_contents(drc_root().'/readme.txt');
    foreach(array('Requires at least: 6.2','Requires PHP: 7.4','WC requires at least: 7.4','WC tested up to: 10.9.3') as $line){assert_contains($line,$main);assert_contains($line,$readme);}assert_contains('Tested up to: 7.2',$readme);assert_false(strpos($main,'Tested up to:')!==false,'Tested up to belongs only in readme.txt');
    assert_contains('Text Domain: metisbot-ai',$main);assert_contains('Domain Path: /languages',$main);
});

exit(run_registered_tests());
