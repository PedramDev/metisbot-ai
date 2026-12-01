<?php
/**
 * Local development origin (METISBOT_AI_DEV_ORIGIN): accepted only on a "local"
 * environment and only for loopback http(s) origins; production stays on metisbot.ir.
 * PHP 7.4 compatible.
 */
require_once __DIR__.'/../harness/load-plugin.php';
function dor_reset(){metisbot_test_reset_all();}

test_case('dev origin accepts loopback origins only on a local environment',function(){dor_reset();
    assert_same('http://127.0.0.1:5091',MetisBot_AI_Platform::normalize_dev_origin('http://127.0.0.1:5091','local'));
    assert_same('http://localhost:5091',MetisBot_AI_Platform::normalize_dev_origin(' http://LOCALHOST:5091/ ','local'));
    assert_same('https://[::1]:7025',MetisBot_AI_Platform::normalize_dev_origin('https://[::1]:7025','local'));
    assert_same('http://127.0.0.1',MetisBot_AI_Platform::normalize_dev_origin('http://127.0.0.1','local'));
});
test_case('dev origin is ignored outside a local environment',function(){dor_reset();
    foreach(array('production','staging','development','',null) as $env){assert_same('',MetisBot_AI_Platform::normalize_dev_origin('http://127.0.0.1:5091',$env),var_export($env,true));}
});
test_case('dev origin rejects non-loopback hosts, credentials, paths, queries and odd schemes',function(){dor_reset();
    foreach(array('http://192.168.1.5:5091','http://10.0.0.1','http://metisbot.ir','https://evil.example','http://127.0.0.1.evil.example','http://user:pass@127.0.0.1:5091','http://127.0.0.1:5091/api','http://127.0.0.1:5091?x=1','http://127.0.0.1:5091#f','ftp://127.0.0.1','file:///etc/passwd','//127.0.0.1:5091','127.0.0.1:5091',str_repeat('a',120),123,array('http://127.0.0.1')) as $raw){assert_same('',MetisBot_AI_Platform::normalize_dev_origin($raw,'local'),is_scalar($raw)?(string)$raw:gettype($raw));}
});
test_case('without a dev origin the canonical origin and endpoint rules are unchanged',function(){dor_reset();
    assert_same('',MetisBot_AI_Platform::dev_origin());
    assert_same('https://metisbot.ir',MetisBot_AI_Platform::origin());
    assert_same('https://metisbot.ir/api/x',MetisBot_AI_Platform::endpoint('','api/x'));
    assert_same('',MetisBot_AI_Platform::endpoint('http://127.0.0.1:5091/api/x'));
    assert_same('',MetisBot_AI_Platform::endpoint('http://metisbot.ir/api/x'));
});
exit(run_registered_tests());
