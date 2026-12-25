<?php
/**
 * Back-in-stock mails (25 Dec 2026): restock/status and restock/mail. The mail is written from the shop's own product, an
 * id is sent once whatever happens in between, the address is neither stored nor logged, and another list is reported.
 */
require_once __DIR__.'/../harness/load-plugin.php';

if (!function_exists('wp_mail')) { function wp_mail($to,$subject,$message,$headers='',$attachments=array()){ $GLOBALS['rsm_mails'][]=compact('to','subject','message','headers'); if(isset($GLOBALS['rsm_mail'])&&is_callable($GLOBALS['rsm_mail']))return call_user_func($GLOBALS['rsm_mail'],$to); return true; } }
if (!function_exists('is_email')) { function is_email($v){ return filter_var((string)$v,FILTER_VALIDATE_EMAIL)!==false?$v:false; } }
if (!function_exists('wc_price')) { function wc_price($v){ return '<span class="amount">'.$v.'&nbsp;&euro;</span>'; } }
if (!function_exists('wc_get_price_to_display')) { function wc_get_price_to_display($p){ return $p->get_price(); } }
if (!function_exists('wc_get_formatted_variation')) { function wc_get_formatted_variation($v,$flat=false,$names=true){ return 'Size: 43'; } }

const RSM_ID='0123456789abcdef0123456789abcdef';

function rsm_reset($over=array()){
    metisbot_test_reset_all();
    $GLOBALS['rsm_mails']=array(); $GLOBALS['rsm_mail']=null;
    metisbot_test_options($over);
    $GLOBALS['wp_options']['admin_email']='admin@example.test';
    metisbot_test_wp_post(77,'product','publish','Boot');
    $GLOBALS['wc_products'][77]=new WC_Product(77,array('name'=>'Boot &amp; <b>Co</b>','stock_status'=>'instock','price'=>'149'));
    $GLOBALS['wc_products'][78]=new WC_Product_Variation(78,array('parent_id'=>77,'name'=>'Boot - 43','stock_status'=>'outofstock','price'=>'150'));
    return metisbot_test_connector();
}
function rsm_mail($over=array()){
    $request=new WP_REST_Request('POST','/metisbot/v1/restock/mail');
    $params=array_merge(array('id'=>RSM_ID,'kind'=>'back','to'=>'buyer@example.test','language'=>'fa','product_id'=>'77','variation_id'=>'','link_url'=>MetisBot_AI_Platform::origin().'/stock-notice?t=abc-DEF_1'),$over);
    foreach($params as $k=>$v)$request->set_param($k,$v);
    $request->set_header('x-metisbot-key',metisbot_test_key());
    return MetisBot_AI_Restock_Mail::rest_restock_mail($request);
}
function rsm_result($over=array()){ $r=rsm_mail($over); assert_instance_of('WP_REST_Response',$r); return $r->get_data()['result']; }
function rsm_status(){ return MetisBot_AI_Restock_Mail::rest_restock_status()->get_data(); }
function rsm_refused($over){ $r=rsm_mail($over); assert_instance_of('WP_Error',$r); assert_same('metisbot_ai_restock_invalid',$r->get_error_code()); }

// Routes: metisbot/v1/restock/status and metisbot/v1/restock/mail.
test_case('the two routes are registered behind the product gates of the connector',function(){
    $c=rsm_reset();
    MetisBot_AI_Restock_Mail::register(array($c,'rest_product_permission_check'));
    assert_true((bool)has_action('rest_api_init',array('MetisBot_AI_Restock_Mail','register_routes')));
    MetisBot_AI_Restock_Mail::register_routes();
    foreach(array('/restock/status'=>'GET','/restock/mail'=>'POST') as $route=>$method){
        $args=$GLOBALS['wp_rest_routes']['metisbot/v1'.$route];
        assert_same($method,$args['methods']);
        $request=new WP_REST_Request($method,'/metisbot/v1'.$route);
        assert_instance_of('WP_Error',call_user_func($args['permission_callback'],$request),'no key');
        $request->set_header('x-metisbot-key','test-token');
        assert_instance_of('WP_Error',call_user_func($args['permission_callback'],$request),'the raw token is refused');
        $request->set_header('x-metisbot-key',metisbot_test_key());
        assert_same(true,call_user_func($args['permission_callback'],$request));
    }
    MetisBot_AI_Restock_Mail::register(null);
    assert_instance_of('WP_Error',MetisBot_AI_Restock_Mail::permission_check(new WP_REST_Request('GET','/x')),'without the connector nothing is allowed');
    MetisBot_AI_Restock_Mail::register(array($c,'rest_product_permission_check'));
});

test_case('a product switched off in the panel or missing from the plan closes the mail routes too',function(){
    foreach(array(array('remote_policy'=>array('woocommerce_products_enabled'=>false)),array('woo_endpoint_enabled'=>'0')) as $over){
        $c=rsm_reset($over); MetisBot_AI_Restock_Mail::register(array($c,'rest_product_permission_check'));
        $request=new WP_REST_Request('POST','/metisbot/v1/restock/mail'); $request->set_header('x-metisbot-key',metisbot_test_key());
        assert_instance_of('WP_Error',MetisBot_AI_Restock_Mail::permission_check($request));
    }
});

test_case('the status names the shop sender and falls back to the site',function(){
    rsm_reset();
    assert_same(array('ready'=>true,'sender_name'=>'Test Site','sender_address'=>'admin@example.test','other_plugin'=>''),rsm_status());
    $GLOBALS['wp_options']['woocommerce_email_from_name']="Caf&eacute;\nShop"; $GLOBALS['wp_options']['woocommerce_email_from_address']='shop@example.test';
    $s=rsm_status(); assert_same('Café Shop',$s['sender_name']); assert_same('shop@example.test',$s['sender_address']);
    $GLOBALS['wp_options']['woocommerce_email_from_address']='broken'; $GLOBALS['wp_options']['admin_email']='';
    assert_same(false,rsm_status()['ready'],'no usable sender');
});

test_case('another back-in-stock list on the site is reported',function(){
    rsm_reset();
    foreach(array('back-in-stock-notifier-for-woocommerce/cwginstocknotifier.php','woocommerce-back-in-stock-notifications/woocommerce-back-in-stock-notifications.php','woocommerce-waitlist/woocommerce-waitlist.php','yith-woocommerce-waiting-list-premium/init.php') as $file){
        $GLOBALS['wp_options']['active_plugins']=array('woocommerce/woocommerce.php',$file);
        assert_same(strtok($file,'/'),rsm_status()['other_plugin'],$file);
    }
    foreach(array('woocommerce/woocommerce.php','woo-stock-sync/x.php','metisbot-ai/metisbot-ai.php','stock-manager/stock.php') as $file){
        $GLOBALS['wp_options']['active_plugins']=array($file,array('x'),null); assert_same('',rsm_status()['other_plugin'],$file);
    }
    $GLOBALS['wp_options']['woocommerce_customer_stock_notifications_allow_signups']='yes';
    assert_same('WooCommerce',rsm_status()['other_plugin'],'the list built into WooCommerce');
});

test_case('the Persian mail is right to left and written from the shop product',function(){
    rsm_reset();
    assert_same('accepted',rsm_result());
    assert_count(1,$GLOBALS['rsm_mails']); $m=$GLOBALS['rsm_mails'][0];
    assert_same('buyer@example.test',$m['to']); assert_same('موجود شد: Boot & Co',$m['subject']);
    assert_contains('dir="rtl"',$m['message']); assert_contains('<strong dir="auto">Boot &amp; Co</strong>',$m['message']); assert_not_contains('<b>',$m['message']);
    assert_contains('/stock-notice?t=abc-DEF_1',$m['message'],'the cancel link'); assert_contains('149',$m['message']);
    assert_contains('Content-Type: text/html',implode('',(array)$m['headers']));
});

test_case('the confirmation mail works while sold out and its button is the MetisBot link',function(){
    rsm_reset();
    assert_same('accepted',rsm_result(array('kind'=>'confirm','language'=>'en','variation_id'=>'78')));
    $m=$GLOBALS['rsm_mails'][0]; assert_same('Please confirm: tell me when Boot & Co is back',$m['subject']);
    assert_contains('dir="ltr"',$m['message']); assert_contains('Size: 43',$m['message']); assert_same(2,substr_count($m['message'],'/stock-notice?t=abc-DEF_1'));
});

test_case('the test mail needs no product and no link',function(){
    rsm_reset();
    assert_same('accepted',rsm_result(array('kind'=>'test','product_id'=>'','link_url'=>'https://evil.example/x')));
    assert_not_contains('evil.example',$GLOBALS['rsm_mails'][0]['message']);
});

test_case('an id is sent once: repeats get the first answer',function(){
    rsm_reset();
    assert_same('accepted',rsm_result()); assert_same('accepted',rsm_result());
    unset($GLOBALS['wc_products'][77]); assert_same('accepted',rsm_result(),'also when the product is gone by now');
    assert_count(1,$GLOBALS['rsm_mails']);
});

test_case('a request that broke off after the hand-over is never repeated',function(){
    rsm_reset();
    $GLOBALS['rsm_mail']=function(){ throw new RuntimeException('Mail plugin failure for buyer@example.test'); };
    assert_same('unknown',rsm_result());
    $GLOBALS['rsm_mail']=null; assert_same('unknown',rsm_result()); assert_count(1,$GLOBALS['rsm_mails']);
    rsm_reset(); MetisBot_AI_Storage::set_state(MetisBot_AI_Restock_Mail::STATE_PREFIX.RSM_ID,'started',600);
    assert_same('unknown',rsm_result(),'a worker that died between the note and the answer'); assert_count(0,$GLOBALS['rsm_mails']);
});

test_case('a mail WordPress refused may be tried again',function(){
    rsm_reset();
    $GLOBALS['rsm_mail']=function(){ return false; };
    assert_same('not_accepted',rsm_result()); $GLOBALS['rsm_mail']=null; assert_same('accepted',rsm_result()); assert_count(2,$GLOBALS['rsm_mails']);
});

test_case('a held lock answers busy and sends nothing',function(){
    rsm_reset();
    $key=MetisBot_AI_Restock_Mail::STATE_PREFIX.RSM_ID; $token=MetisBot_AI_Lock::acquire($key,60); assert_true($token!==false);
    $r=rsm_mail(); assert_instance_of('WP_Error',$r); assert_same(503,$r->get_error_data()['status']); assert_count(0,$GLOBALS['rsm_mails']);
    MetisBot_AI_Lock::release($key,$token); assert_same('accepted',rsm_result(),'and the lock is given back after each mail');
    assert_same('accepted',rsm_result());
});

test_case('the shop stock is asked again at the last moment',function(){
    rsm_reset();
    assert_same('not_in_stock',rsm_result(array('variation_id'=>'78'))); assert_count(0,$GLOBALS['rsm_mails']);
    $GLOBALS['wc_products'][78]=new WC_Product_Variation(78,array('parent_id'=>77,'stock_status'=>'onbackorder'));
    assert_same('accepted',rsm_result(array('variation_id'=>'78')),'the same id is free after «not in stock»');
});

test_case('a missing, foreign or unpublished product is reported, not mailed',function(){
    rsm_reset();
    $GLOBALS['wc_products'][90]=new WC_Product_Variation(90,array('parent_id'=>12));
    assert_same('product_missing',rsm_result(array('product_id'=>'999')));
    assert_same('product_missing',rsm_result(array('product_id'=>'')));
    assert_same('product_missing',rsm_result(array('variation_id'=>'90')),'a variation of another product');
    assert_same('product_missing',rsm_result(array('variation_id'=>'12345')));
    metisbot_test_wp_post(77,'product','draft','Boot'); assert_same('product_missing',rsm_result());
    metisbot_test_wp_post(77,'product','publish','Boot'); $GLOBALS['wc_product_throw_ids']=array(77); assert_same('product_missing',rsm_result());
    $GLOBALS['wc_product_throw_ids']=array(); assert_count(0,$GLOBALS['rsm_mails']);
});

test_case('requests that could mail strangers or carry foreign links are refused',function(){
    rsm_reset();
    foreach(array('','x','nobody','a@example.test,b@example.test',"a@example.test\r\nBcc: b@example.test",'A <a@example.test>',str_repeat('a',250).'@example.test',array('a@example.test')) as $to) rsm_refused(array('to'=>$to));
    foreach(array('','abc',RSM_ID.'0','../'.substr(RSM_ID,3)) as $id) rsm_refused(array('id'=>$id));
    foreach(array('','marketing',array('back')) as $kind) rsm_refused(array('kind'=>$kind));
    foreach(array('','https://evil.example/stock-notice?t=1','http://metisbot.ir/stock-notice?t=1','https://metisbot.ir/other?t=1','https://metisbot.ir.evil.example/stock-notice','javascript:alert(1)') as $link) rsm_refused(array('link_url'=>$link));
    assert_count(0,$GLOBALS['rsm_mails']);
});

test_case('the address is neither stored nor logged',function(){
    rsm_reset();
    $GLOBALS['rsm_mail']=function(){ return false; }; rsm_result();
    $GLOBALS['rsm_mail']=function(){ throw new RuntimeException('failure for buyer@example.test'); }; rsm_result();
    assert_same('started',MetisBot_AI_Storage::get_state(MetisBot_AI_Restock_Mail::STATE_PREFIX.RSM_ID,''));
    assert_not_contains('buyer@example.test',print_r($GLOBALS['wpdb'],true));
    assert_not_contains('buyer@example.test',print_r($GLOBALS['wp_options'],true));
    assert_true(MetisBot_AI_Restock_Mail::KEEP_SECONDS>=90*86400,'an id is remembered as long as MetisBot may ask for it');
});

test_case('every helper of the class is covered through the two routes',function(){
    foreach(array('register','register_routes','permission_check','rest_restock_status','rest_restock_mail','result','read_request','product','in_stock','send','body','line','texts','sender','other_plugin') as $method)
        assert_true(method_exists('MetisBot_AI_Restock_Mail',$method),$method);
});

// Last: the WooCommerce mail classes exist from here on.
test_case('with WooCommerce the shop mail template and sender are used',function(){
    eval('class WC_Email { public $email_type=""; public function send($to,$subject,$message,$headers,$attachments){ $GLOBALS["rsm_wc"][]=array($this->email_type,$to,$subject,$message,$headers); return !empty($GLOBALS["rsm_wc_ok"]); } }
        class RSM_Mailer { public function wrap_message($h,$m){ return "[shop header]<h1>".$h."</h1>".$m."[shop footer]"; } } class RSM_WC { public function mailer(){ return new RSM_Mailer(); } }');
    if(!function_exists('WC')) { eval('function WC(){ return new RSM_WC(); }'); }
    rsm_reset(); $GLOBALS['rsm_wc']=array(); $GLOBALS['rsm_wc_ok']=true;
    assert_same('accepted',rsm_result()); assert_count(0,$GLOBALS['rsm_mails']); $m=$GLOBALS['rsm_wc'][0];
    assert_same('html',$m[0]); assert_contains('[shop header]<h1 dir="rtl" style="text-align:right">دوباره موجود شد</h1>',$m[3]); assert_contains('[shop footer]',$m[3]);
    rsm_reset(); $GLOBALS['rsm_wc_ok']=false; assert_same('not_accepted',rsm_result());
});

exit(run_registered_tests());
