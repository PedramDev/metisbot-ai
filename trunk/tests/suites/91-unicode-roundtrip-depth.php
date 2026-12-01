<?php
require_once __DIR__.'/../harness/load-plugin.php';
function urd_reset($over=array()){metisbot_test_reset_all();metisbot_test_options($over);return metisbot_test_connector();}

test_case('Persian WordPress content and emoji survive mapping queue JSON and checksum without mojibake',function(){
    $c=urd_reset(array('webhook_debounce_seconds'=>'0'));
    $p=metisbot_test_wp_post(501,'post','publish','عنوان فارسی 🚚','متن فارسی؛ سلام دنیا 🌍','خلاصهٔ آزمایشی');
    $mapped=invoke_private($c,'map_wordpress_content_for_ai',array($p));
    assert_same('عنوان فارسی 🚚',$mapped['title']);assert_same('متن فارسی؛ سلام دنیا 🌍',$mapped['content']);assert_same('خلاصهٔ آزمایشی',$mapped['excerpt']);
    assert_true(MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated',501,'unicode-test',$mapped)!==false);
    assert_count(1,$GLOBALS['wpdb']->queue);$payload=json_decode($GLOBALS['wpdb']->queue[0]['payload'],true);
    assert_same('عنوان فارسی 🚚',$payload['content']['title']);assert_same('متن فارسی؛ سلام دنیا 🌍',$payload['content']['content']);
    assert_not_contains('\\u06',$GLOBALS['wpdb']->queue[0]['payload']);
});

test_case('Persian WooCommerce product fields and variation attributes preserve UTF-8 exactly',function(){
    $c=urd_reset();
    metisbot_test_wp_post(601,'product');
    $attr=new WC_Product_Attribute(0,'رنگ',array('قرمز','آبی'),false);
    $product=new WC_Product(601,array('name'=>'کالای آزمایشی 📦','short_description'=>'توضیح کوتاه فارسی','description'=>'شرح کامل با نیم‌فاصله و ایموجی ✅','attributes'=>array($attr)));
    $mapped=invoke_private($c,'map_product_for_ai',array($product));
    assert_same('کالای آزمایشی 📦',$mapped['name']);assert_same('توضیح کوتاه فارسی',$mapped['short_description']);assert_same('شرح کامل با نیم‌فاصله و ایموجی ✅',$mapped['description']);
    assert_same('رنگ',$mapped['attributes'][0]['name']);assert_same(array('قرمز','آبی'),$mapped['attributes'][0]['options']);
});

test_case('signed webhook HMAC is calculated over the exact unescaped Unicode JSON body',function(){
    urd_reset(array('integration_token'=>'unicode-secret'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $payload=array('event'=>'unicode.test','cursor'=>77,'text'=>'سلام دنیا 🚀','nested'=>array('name'=>'محصول فارسی'));
    $r=invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array($payload));assert_true($r['success']);assert_count(1,$GLOBALS['wp_remote_calls']);
    $call=$GLOBALS['wp_remote_calls'][0];$body=$call['args']['body'];assert_contains('سلام دنیا 🚀',$body);assert_not_contains('\\u06',$body);
    $ts=$call['args']['headers']['X-MetisBot-Timestamp'];$expected='sha256='.hash_hmac('sha256',$ts.'.'.$body,'unicode-secret');assert_same($expected,$call['args']['headers']['X-MetisBot-Signature']);
});

test_case('Persian local log text stays readable while embedded credentials are redacted',function(){
    $c=urd_reset(array('local_logging_enabled'=>'1','log_level'=>'debug'));
    invoke_private($c,'log',array('error','خطای اتصال: Authorization=Bearer SECRET123 برای فروشگاه 🚫',array('detail'=>'توکن token=ABC123','message_fa'=>'فارسی سالم'),false));
    $logs=metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array());assert_count(1,$logs);$raw=wp_json_encode($logs,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    assert_contains('خطای اتصال',$raw);assert_contains('فروشگاه 🚫',$raw);assert_contains('فارسی سالم',$raw);assert_not_contains('SECRET123',$raw);assert_not_contains('ABC123',$raw);assert_contains('[redacted]',$raw);
});

exit(run_registered_tests());
