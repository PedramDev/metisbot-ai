<?php
require_once __DIR__.'/../harness/load-plugin.php';
test_case('plugin loads and singleton is available',function(){assert_instance_of('MetisBot_AI_Connector',metisbot_test_connector());});
test_case('constructor registers core hooks',function(){assert_array_has_key('plugins_loaded',$GLOBALS['wp_actions']);assert_array_has_key('admin_menu',$GLOBALS['wp_actions']);assert_array_has_key('rest_api_init',$GLOBALS['wp_actions']);assert_array_has_key('transition_post_status',$GLOBALS['wp_actions']);assert_array_has_key('set_object_terms',$GLOBALS['wp_actions']);});
exit(run_registered_tests());
