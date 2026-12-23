<?php
/**
 * Contacts (owner approval 22 Dec 2026).
 *
 * 1. GET metisbot/v1/customer-orders?email=&phone=: the last ten orders of one contact for MetisBot's contact card,
 *    server to server, with the order route's authentication and gates plus the panel's contact_orders_enabled.
 * 2. window.metisBotIdentity: the signed identity of the logged-in WordPress user, printed before the widget's boot
 *    script when the panel's recognize_logged_in_users_enabled is on. The signature vectors below are shared with
 *    MetisBot (same token, inputs and expected sig on both sides).
 */
require_once __DIR__.'/../harness/load-plugin.php';

// ---- WooCommerce and WordPress pieces this feature uses that the shared harness does not have ----

class CTO_Order_Util { public static $hpos = false; public static $throw = false; public static function custom_orders_table_usage_is_enabled(){ if (self::$throw) throw new RuntimeException('OrderUtil failure'); return self::$hpos; } }
if (!class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil')) { class_alias('CTO_Order_Util', 'Automattic\\WooCommerce\\Utilities\\OrderUtil'); }

/** A WooCommerce 3.3+ order: edit URL (HPOS aware in WooCommerce) and item count (sum of quantities). */
class CTO_Order extends WC_Order { private $cto_items; public function __construct($id,$d=array(),$items=1){parent::__construct($id,$d);$this->cto_items=$items;} public function get_edit_order_url(){return admin_url('admin.php?page=wc-orders&action=edit&id='.$this->get_id());} public function get_item_count($type=''){return $this->cto_items;} }
class CTO_Refund { public function get_id(){return 990;} public function get_status(){return 'completed';} public function get_billing_email(){return 'ali@example.test';} public function get_billing_phone(){return '09121234567';} }

if (!function_exists('wc_get_order_statuses')) {
    function wc_get_order_statuses(){return array('wc-pending'=>'Pending payment','wc-processing'=>'Processing','wc-on-hold'=>'On hold','wc-completed'=>'Completed','wc-cancelled'=>'Cancelled','wc-refunded'=>'Refunded','wc-failed'=>'Failed','wc-checkout-draft'=>'Draft');}
}
if (!function_exists('wc_get_order_status_name')) {
    function wc_get_order_status_name($status){$fa=array('pending'=>'در انتظار پرداخت','processing'=>'در حال انجام','on-hold'=>'در انتظار بررسی','completed'=>'تکمیل شده','cancelled'=>'لغو شده','refunded'=>'مسترد شده','failed'=>'ناموفق');$s=preg_replace('/^wc-/','',(string)$status);return $fa[$s]??$s;}
}
/**
 * wc_get_orders like WooCommerce: billing_email compares without case (MySQL collation); billing_phone is an IN
 * meta query on _billing_phone with posts storage and ignored under HPOS; field_query works under HPOS only.
 */
if (!function_exists('wc_get_orders')) {
    function wc_get_orders($args){
        $GLOBALS['cto_queries'][]=$args;
        if(!empty($GLOBALS['cto_throw'])) throw new RuntimeException('Injected wc_get_orders failure for ali@example.test');
        $hpos=CTO_Order_Util::$hpos;$out=array();$ignore=!empty($GLOBALS['cto_ignore_filters']);
        foreach($GLOBALS['wc_orders'] as $order){
            if($ignore){$out[]=$order;continue;}
            if(($args['type']??'')==='shop_order'&&!($order instanceof WC_Order))continue;
            if($order instanceof WC_Order){
                if(isset($args['status'])&&!in_array('wc-'.$order->get_status(),(array)$args['status'],true))continue;
                if(isset($args['billing_email'])&&strtolower((string)$order->get_billing_email())!==strtolower((string)$args['billing_email']))continue;
                if(!$hpos&&isset($args['billing_phone'])&&!in_array((string)$order->get_billing_phone(),(array)$args['billing_phone'],true))continue;
                if($hpos&&isset($args['field_query'])){$fq=$args['field_query'][0];if($fq['field']!=='billing_phone'||$fq['compare']!=='IN'||!in_array((string)$order->get_billing_phone(),(array)$fq['value'],true))continue;}
            }
            $out[]=$order;
        }
        usort($out,function($a,$b){return strcmp($b instanceof WC_Order?$b->get_date_created()->format('U'):'0',$a instanceof WC_Order?$a->get_date_created()->format('U'):'0');});
        return array_slice($out,0,(int)($args['limit']??10));
    }
}
if (!function_exists('is_user_logged_in')) { function is_user_logged_in(){return !empty($GLOBALS['cto_user']);} }
if (!function_exists('wp_get_current_user')) { function wp_get_current_user(){return !empty($GLOBALS['cto_user'])?$GLOBALS['cto_user']:(object)array('ID'=>0);} }
if (!function_exists('wp_add_inline_script')) { function wp_add_inline_script($handle,$data,$position='after'){$GLOBALS['cto_inline'][]=array($handle,$data,$position);return true;} }

const CTO_VECTOR_TOKEN = 'mbt_test_identity_token_0123456789abcdef';

function cto_reset($policy=array(),$over=array()){
    metisbot_test_reset_all();
    $GLOBALS['cto_queries']=array();$GLOBALS['cto_throw']=false;$GLOBALS['cto_ignore_filters']=false;$GLOBALS['cto_user']=null;$GLOBALS['cto_inline']=array();
    CTO_Order_Util::$hpos=false;CTO_Order_Util::$throw=false;
    metisbot_test_options(array_replace_recursive(array('remote_policy'=>array_merge(array('contact_orders_enabled'=>true,'recognize_logged_in_users_enabled'=>true),$policy)),$over));
    return metisbot_test_connector();
}
function cto_request($params=array(),$key=null){$r=new WP_REST_Request('GET','/metisbot/v1/customer-orders');foreach($params as $k=>$v)$r->set_param($k,$v);$r->set_header('x-metisbot-key',$key===null?metisbot_test_key():$key);return $r;}
function cto_order($id,$email,$phone,$created,$d=array(),$items=1){$o=new CTO_Order($id,array_merge(array('email'=>$email,'phone'=>$phone,'created'=>$created,'total'=>'4580000','currency'=>'IRT','status'=>'processing'),$d),$items);$GLOBALS['wc_orders'][$id]=$o;return $o;}
function cto_get($params){$resp=metisbot_test_connector()->rest_customer_orders(cto_request($params));assert_instance_of('WP_REST_Response',$resp);return $resp;}
function cto_ids($resp){return array_map(function($o){return $o['id'];},$resp->get_data()['orders']);}
function cto_user($over=array()){$GLOBALS['cto_user']=(object)array_merge(array('ID'=>42,'user_login'=>'ali','user_email'=>'ali@example.test','display_name'=>'Ali Test','user_registered'=>'2025-12-22 11:00:00'),$over);}
function cto_widget_ready($policy=array(),$over=array()){$c=cto_reset($policy,array_replace_recursive(array('widget_enabled'=>'1','api_key'=>'BOTKEY','load_mode'=>'global'),$over));$GLOBALS['wp_is_admin']=false;return $c;}
function cto_identity_json($inline){assert_same(MetisBot_AI_Connector::HANDLE,$inline[0]);assert_same('before',$inline[2]);assert_matches('/^window\.metisBotIdentity = \{.*\};$/s',$inline[1]);$json=substr($inline[1],strlen('window.metisBotIdentity = '),-1);$data=json_decode($json,true);assert_true(is_array($data),'identity JSON must decode');return array($json,$data);}

// ---- signature (shared vectors: MetisBot pins the same token, inputs and expected sig) ----

test_case('widget identity signature matches the shared ASCII vector',function(){
    assert_same('HqtNfd-mzpj-pMmtQjRWrWPywM5GAdnAgyjKTOksOMQ',MetisBot_AI_Platform::widget_identity_signature(CTO_VECTOR_TOKEN,42,'ali','ali@example.test','Ali Test',1766400000,1766448000));
});

test_case('widget identity signature matches the shared Persian (UTF-8) vector',function(){
    assert_same('NZ4o5ryG6Bc86n5W0DqjE_9dozSAU4G5jM25AYGqpcE',MetisBot_AI_Platform::widget_identity_signature(CTO_VECTOR_TOKEN,7,'sara_k','sara@example.test','سارا کریمی',1700000000,1766448000));
});

test_case('widget identity signature is HMAC over the documented canonical string with the derived key',function(){
    $key=hash_hmac('sha256','metisbot.widget-identity.v1',CTO_VECTOR_TOKEN,true);
    assert_same('011b0105bb5328d6176d0767ef11d559d1671c037ae0c7c1b57fa57668c749f4',bin2hex($key));
    $canonical="v1\n42\nali\nali@example.test\nAli Test\n1766400000\n1766448000";
    assert_same(rtrim(strtr(base64_encode(hash_hmac('sha256',$canonical,$key,true)),'+/','-_'),'='),MetisBot_AI_Platform::widget_identity_signature(CTO_VECTOR_TOKEN,42,'ali','ali@example.test','Ali Test',1766400000,1766448000));
    assert_same('metisbot.widget-identity.v1',MetisBot_AI_Platform::WIDGET_IDENTITY_INFO);
});

test_case('widget identity signature is base64url without padding, changes with every field and needs a token',function(){
    $base=array(CTO_VECTOR_TOKEN,42,'ali','ali@example.test','Ali Test',1766400000,1766448000);
    $sig=call_user_func_array(array('MetisBot_AI_Platform','widget_identity_signature'),$base);
    assert_matches('/^[A-Za-z0-9_-]{43}$/',$sig);
    foreach(array(1=>43,2=>'ali2',3=>'x@example.test',4=>'Ali',5=>1766400001,6=>1766448001,0=>'other-token') as $i=>$v){$args=$base;$args[$i]=$v;assert_false($sig===call_user_func_array(array('MetisBot_AI_Platform','widget_identity_signature'),$args),'field '.$i);}
    assert_same('',MetisBot_AI_Platform::widget_identity_signature('',42,'ali','a@b.c','A',1,2));
    assert_same('',MetisBot_AI_Platform::widget_identity_signature(array('x'),42,'ali','a@b.c','A',1,2));
    assert_same($sig,MetisBot_AI_Platform::widget_identity_signature('  '.CTO_VECTOR_TOKEN."\n",42,'ali','ali@example.test','Ali Test',1766400000,1766448000),'token is trimmed like the connector key');
});

// ---- policy plumbing ----

test_case('contacts policy flags default off and are read from camelCase and PascalCase connectorPolicy',function(){
    $c=cto_reset();
    $d=MetisBot_AI_Connector::default_options()['remote_policy'];
    assert_same(false,$d['contact_orders_enabled']);assert_same(false,$d['recognize_logged_in_users_enabled']);
    $r=invoke_private($c,'sanitize_remote_policy',array(array('masterEnabled'=>true,'contactOrdersEnabled'=>true,'recognizeLoggedInUsersEnabled'=>true)));
    assert_same(true,$r['contact_orders_enabled']);assert_same(true,$r['recognize_logged_in_users_enabled']);
    $r=invoke_private($c,'sanitize_remote_policy',array(array('ContactOrdersEnabled'=>'true','RecognizeLoggedInUsersEnabled'=>1)));
    assert_same(true,$r['contact_orders_enabled']);assert_same(true,$r['recognize_logged_in_users_enabled']);
    $r=invoke_private($c,'sanitize_remote_policy',array(array('masterEnabled'=>true)));
    assert_same(false,$r['contact_orders_enabled'],'absent flag is off');assert_same(false,$r['recognize_logged_in_users_enabled']);
});

test_case('contacts policy flags need master and a usable lease, in the connector and in the store',function(){
    $c=cto_reset();$o=invoke_private($c,'get_options');
    assert_true(invoke_private($c,'remote_policy_enabled',array('contact_orders_enabled',$o)));
    assert_true(invoke_private($c,'remote_policy_enabled',array('recognize_logged_in_users_enabled',$o)));
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($o,'contact_orders_enabled')));
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($o,'recognize_logged_in_users_enabled')));
    $off=$o;$off['remote_policy']['master_enabled']=false;
    foreach(array('contact_orders_enabled','recognize_logged_in_users_enabled') as $k){assert_false(invoke_private($c,'remote_policy_enabled',array($k,$off)),$k);assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($off,$k)),$k);}
    $expired=$o;$expired['remote_policy']['expires_at_gmt']=gmdate('c',time()-30*86400);
    assert_false(invoke_private($c,'remote_policy_enabled',array('contact_orders_enabled',$expired)));
});

test_case('a health answer turns the contacts flags on and off and the status route reports them',function(){
    $c=cto_reset(array('contact_orders_enabled'=>false,'recognize_logged_in_users_enabled'=>false));$o=invoke_private($c,'get_options');
    invoke_private($c,'apply_remote_policy',array(array('masterEnabled'=>true,'contactOrdersEnabled'=>true,'recognizeLoggedInUsersEnabled'=>true),&$o));
    assert_same(true,$o['remote_policy']['contact_orders_enabled']);assert_same(true,$o['remote_policy']['recognize_logged_in_users_enabled']);
    metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o);
    $policy=$c->rest_status(new WP_REST_Request('GET','/metisbot/v1/status'))->get_data()['connector_policy'];
    assert_same(true,$policy['contact_orders_enabled']);assert_same(true,$policy['recognize_logged_in_users_enabled']);
    invoke_private($c,'apply_remote_policy',array(array('masterEnabled'=>true,'contactOrdersEnabled'=>false),&$o));
    assert_same(false,$o['remote_policy']['contact_orders_enabled']);assert_same(false,$o['remote_policy']['recognize_logged_in_users_enabled']);
});

// ---- customer-orders: registration and permission ----

test_case('customer-orders route is GET with the connector authentication and email/phone sanitized',function(){
    $c=cto_reset();$c->register_rest_routes();$def=$GLOBALS['wp_rest_routes']['metisbot/v1/customer-orders'];
    assert_same('GET',$def['methods']);assert_same('rest_customer_orders',$def['callback'][1]);assert_same('rest_customer_orders_permission_check',$def['permission_callback'][1]);
    assert_same(array('email','phone'),array_keys($def['args']));
    foreach($def['args'] as $arg){assert_same('sanitize_text_field',$arg['sanitize_callback']);assert_false(!empty($arg['required']));}
});

test_case('customer-orders permission: the connector key, never the token itself, and no key at all is refused',function(){
    $c=cto_reset();
    assert_true($c->rest_customer_orders_permission_check(cto_request())===true);
    foreach(array('','test-token','wrong',str_repeat('k',5000)) as $key){$x=$c->rest_customer_orders_permission_check(cto_request(array(),$key));assert_instance_of('WP_Error',$x);assert_same(401,$x->get_error_data()['status']);}
    $r=new WP_REST_Request('GET','/metisbot/v1/customer-orders');$r->set_header('authorization','Bearer '.metisbot_test_key());assert_true($c->rest_customer_orders_permission_check($r)===true);
    cto_reset(array(),array('integration_token'=>''));$x=metisbot_test_connector()->rest_customer_orders_permission_check(cto_request());assert_same('metisbot_ai_no_token',$x->get_error_code());
});

test_case('customer-orders permission follows every order-tracking gate before its own switch',function(){
    $cases=array(
        array(array(),array('capabilities'=>array('woocommerce_basic'=>false)),'metisbot_ai_plan_locked'),
        array(array('woocommerce_products_enabled'=>false),array(),'metisbot_ai_panel_disabled'),
        array(array('master_enabled'=>false),array(),'metisbot_ai_panel_disabled'),
        array(array(),array('woo_endpoint_enabled'=>'0'),'metisbot_ai_disabled'),
        array(array(),array('capabilities'=>array('woocommerce_order_tracking'=>false)),'metisbot_ai_order_plan_locked'),
    );
    foreach($cases as $i=>$case){$c=cto_reset($case[0],$case[1]);$x=$c->rest_customer_orders_permission_check(cto_request());assert_instance_of('WP_Error',$x,'case '.$i);assert_same($case[2],$x->get_error_code(),'case '.$i);assert_same(403,$x->get_error_data()['status'],'case '.$i);}
});

test_case('customer-orders permission refuses with the panel-disabled shape when contact_orders_enabled is off or its lease expired',function(){
    $c=cto_reset(array('contact_orders_enabled'=>false));$x=$c->rest_customer_orders_permission_check(cto_request());
    assert_instance_of('WP_Error',$x);assert_same('metisbot_ai_panel_disabled',$x->get_error_code());assert_same(403,$x->get_error_data()['status']);assert_contains('MetisBot panel',$x->get_error_message());
    assert_true($c->rest_order_permission_check(cto_request())===true,'order tracking itself stays on');
    $c=cto_reset(array('expires_at_gmt'=>gmdate('c',time()-30*86400)));$x=$c->rest_customer_orders_permission_check(cto_request());assert_instance_of('WP_Error',$x);
});

// ---- customer-orders: input boundaries ----

test_case('customer-orders rejects a missing, empty, oversized, malformed or container email and phone with 400',function(){
    cto_reset();cto_order(1,'ali@example.test','09121234567','2026-12-01T10:00:00+00:00');
    $bad=array(
        array(),array('email'=>''),array('phone'=>'   '),array('email'=>'','phone'=>''),
        array('email'=>str_repeat('a',243).'@example.test'),array('phone'=>str_repeat('1',33)),
        array('email'=>'not-an-email'),array('email'=>'a b@example.test'),array('email'=>'a@b@c'),array('email'=>"a\x01@example.test"),array('email'=>"\xff@example.test"),
        array('phone'=>'0912abc4567'),array('phone'=>'1234'),array('phone'=>'۰۹۱۲'),array('phone'=>str_repeat('9',16)),
        array('email'=>array('ali@example.test')),array('phone'=>array('09121234567')),array('email'=>(object)array('x'=>1)),
        array('email'=>'ali@example.test','phone'=>'bad-phone!'),
    );
    foreach($bad as $i=>$params){$resp=metisbot_test_connector()->rest_customer_orders(cto_request($params));assert_instance_of('WP_Error',$resp,'case '.$i);assert_same('metisbot_ai_customer_orders_bad_request',$resp->get_error_code(),'case '.$i);assert_same(400,$resp->get_error_data()['status'],'case '.$i);}
    assert_count(0,$GLOBALS['cto_queries'],'no lookup for a rejected request');
    assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('contact text length counts UTF-8 characters and refuses invalid UTF-8',function(){
    cto_reset();
    assert_same(0,invoke_private_static('MetisBot_AI_Connector','contact_text_length',array('')));
    assert_same(3,invoke_private_static('MetisBot_AI_Connector','contact_text_length',array('abc')));
    assert_same(4,invoke_private_static('MetisBot_AI_Connector','contact_text_length',array('۰۹۱۲')));
    assert_false(invoke_private_static('MetisBot_AI_Connector','contact_text_length',array("\xff\xfe")));
});

test_case('map_contact_order keeps only the documented fields',function(){
    $c=cto_reset();$o=cto_order(5,'ali@example.test','09121234567','2026-12-01T10:00:00+00:00',array('number'=>'A-5','status'=>'on-hold','total'=>'120000.50','currency'=>'IRR'),3);
    assert_same(array('id'=>5,'number'=>'A-5','status'=>'on-hold','status_label'=>'در انتظار بررسی','total'=>'120000.50','currency'=>'IRR','created_at'=>'2026-12-01T10:00:00Z','admin_url'=>'https://shop.example.test/wp-admin/admin.php?page=wc-orders&action=edit&id=5','item_count'=>3),invoke_private($c,'map_contact_order',array($o)));
});

test_case('customer-orders accepts the longest allowed email (254) and phone (32 characters, Persian digits count once)',function(){
    cto_reset();
    $email=str_repeat('a',242).'@example.test';assert_same(255,strlen($email));
    assert_instance_of('WP_Error',metisbot_test_connector()->rest_customer_orders(cto_request(array('email'=>$email))));
    $email=str_repeat('a',241).'@example.test';assert_same(254,strlen($email));
    assert_same(array(),cto_get(array('email'=>$email))->get_data()['orders']);
    cto_order(1,'x@example.test','09121234567','2026-12-01T10:00:00+00:00');
    $phone='+98 (912) 123-4567 0';assert_same(20,strlen($phone));
    $persian='۰۰۹۸ ۹۱۲ ۱۲۳ ۴۵۶۷ ۰۰۰۰۰۰۰۰۰۰۰۰۰۰';
    assert_same(32,preg_match_all('/./us',$persian));assert_true(strlen($persian)>32,'more bytes than characters');
    assert_instance_of('WP_Error',metisbot_test_connector()->rest_customer_orders(cto_request(array('phone'=>$persian))),'28 digits normalize to more than 15');
    $persian32='+۹۸ (۹۱۲) ۱۲۳-۴۵۶۷'.str_repeat('-',14);assert_same(32,preg_match_all('/./us',$persian32));
    assert_same(array(1),cto_ids(cto_get(array('phone'=>$persian32))));
    assert_instance_of('WP_Error',metisbot_test_connector()->rest_customer_orders(cto_request(array('phone'=>$persian32.'-'))),'33 characters');
});

// ---- customer-orders: matching ----

test_case('contact phone normalization maps every Iranian form to 9XXXXXXXXX and keeps other numbers as digits',function(){
    $c=cto_reset();
    $same=array('09121234567','9121234567','989121234567','+989121234567','00989121234567','+98 912 123 4567','0912-123-4567','(0912) 123 4567','۰۹۱۲۱۲۳۴۵۶۷','٠٩١٢١٢٣٤٥٦٧','+۹۸ ۹۱۲ ۱۲۳ ۴۵۶۷','۰۰۹۸۹۱۲۱۲۳۴۵۶۷');
    foreach($same as $p){assert_same('9121234567',invoke_private_static('MetisBot_AI_Connector','normalize_contact_phone',array($p)),$p);}
    assert_same('442071234567',invoke_private_static('MetisBot_AI_Connector','normalize_contact_phone',array('+44 20 7123 4567')));
    assert_same('982188776655',invoke_private_static('MetisBot_AI_Connector','normalize_contact_phone',array('+98 21 8877 6655')),'98 then not 9: a landline, not mapped');
    assert_same('02188776655',invoke_private_static('MetisBot_AI_Connector','normalize_contact_phone',array('021 8877 6655')));
});

test_case('contact phone candidates cover the usual stored forms of a mobile number',function(){
    $c=cto_reset();$cand=invoke_private_static('MetisBot_AI_Connector','contact_phone_candidates',array('9121234567'));
    foreach(array('09121234567','9121234567','989121234567','+989121234567','00989121234567','+98 912 123 4567','0912 123 4567','0912-123-4567','۰۹۱۲۱۲۳۴۵۶۷') as $form){assert_true(in_array($form,$cand,true),$form);}
    assert_same(count($cand),count(array_unique($cand)));
    $cand=invoke_private_static('MetisBot_AI_Connector','contact_phone_candidates',array('442071234567'));
    assert_same(array('442071234567','+442071234567','00442071234567','0442071234567'),$cand);
});

test_case('customer-orders finds orders by billing email without case or spaces and returns the minimal order shape',function(){
    cto_reset();
    cto_order(4521,'Ali@Example.TEST','09120000000','2026-12-20T08:30:00+00:00',array('number'=>'4521','total'=>'4580000','currency'=>'IRT','status'=>'processing'),2);
    cto_order(4522,'someone@example.test','09129999999','2026-12-21T08:30:00+00:00');
    $resp=cto_get(array('email'=>'  ALI@example.test '));
    assert_same('no-store, no-cache, must-revalidate, max-age=0',$resp->get_headers()['Cache-Control']);
    $data=$resp->get_data();
    assert_same(array('orders','count'),array_keys($data));assert_same(1,$data['count']);
    assert_same(array(
        'id'=>4521,'number'=>'4521','status'=>'processing','status_label'=>'در حال انجام','total'=>'4580000','currency'=>'IRT',
        'created_at'=>'2026-12-20T08:30:00Z','admin_url'=>'https://shop.example.test/wp-admin/admin.php?page=wc-orders&action=edit&id=4521','item_count'=>2,
    ),$data['orders'][0]);
    $json=wp_json_encode($data);
    foreach(array('Ali','Test','Card','09120000000','first','last','payment','billing','address','items','wc_order_abc') as $leak){assert_not_contains($leak,$json,$leak);}
    assert_same('ali@example.test',$GLOBALS['cto_queries'][0]['billing_email']);
});

test_case('customer-orders finds orders by any written form of the phone (posts storage: _billing_phone IN candidates)',function(){
    cto_reset();
    cto_order(10,'a@example.test','09121234567','2026-12-01T10:00:00+00:00');
    cto_order(11,'b@example.test','+98 912 123 4567','2026-12-02T10:00:00+00:00');
    cto_order(12,'c@example.test','۰۹۱۲۱۲۳۴۵۶۷','2026-12-03T10:00:00+00:00');
    cto_order(13,'d@example.test','00989121234567','2026-12-04T10:00:00+00:00');
    cto_order(14,'e@example.test','09121234568','2026-12-05T10:00:00+00:00');
    foreach(array('09121234567','+989121234567','۰۹۱۲ ۱۲۳ ۴۵۶۷','989121234567','9121234567') as $input){
        $GLOBALS['cto_queries']=array();
        assert_same(array(13,12,11,10),cto_ids(cto_get(array('phone'=>$input))),$input);
        $q=$GLOBALS['cto_queries'][0];assert_true(is_array($q['billing_phone'])&&in_array('09121234567',$q['billing_phone'],true));assert_false(isset($q['field_query']));
    }
});

test_case('customer-orders under HPOS looks the phone up with field_query and never relies on an ignored argument',function(){
    cto_reset();CTO_Order_Util::$hpos=true;
    cto_order(20,'a@example.test','09121234567','2026-12-01T10:00:00+00:00');
    cto_order(21,'b@example.test','09350000000','2026-12-02T10:00:00+00:00');
    assert_same(array(20),cto_ids(cto_get(array('phone'=>'+98 912 123 4567'))));
    $q=$GLOBALS['cto_queries'][0];assert_false(isset($q['billing_phone']));
    assert_same('billing_phone',$q['field_query'][0]['field']);assert_same('IN',$q['field_query'][0]['compare']);assert_true(in_array('09121234567',$q['field_query'][0]['value'],true));
    assert_true(invoke_private_static('MetisBot_AI_Connector','orders_use_custom_tables'));
    CTO_Order_Util::$throw=true;assert_false(invoke_private_static('MetisBot_AI_Connector','orders_use_custom_tables'),'OrderUtil failure means posts storage');
});

test_case('a query argument WooCommerce ignores can only lose matches, never return another customer',function(){
    cto_reset();
    cto_order(30,'a@example.test','09121234567','2026-12-01T10:00:00+00:00');
    cto_order(31,'other@example.test','09350000000','2026-12-02T10:00:00+00:00');
    cto_order(32,'other2@example.test','09121234560','2026-12-03T10:00:00+00:00',array('status'=>'trash'));
    $GLOBALS['wc_orders'][990]=new CTO_Refund();
    // This WooCommerce ignores every filter and returns all orders (refunds and trash included).
    $GLOBALS['cto_ignore_filters']=true;$c=metisbot_test_connector();
    $ids=function($orders){return array_map(function($o){return $o->get_id();},$orders);};
    assert_same(array(30),$ids(invoke_private($c,'find_contact_orders',array('a@example.test',''))));
    assert_same(array(30),$ids(invoke_private($c,'find_contact_orders',array('','9121234567'))));
    CTO_Order_Util::$hpos=true;
    assert_same(array(30),$ids(invoke_private($c,'find_contact_orders',array('','9121234567'))));
    assert_same(array(),$ids(invoke_private($c,'find_contact_orders',array('nobody@example.test','9350000001'))));
});

test_case('customer-orders with both email and phone returns the union, newest first, ten at most, without duplicates',function(){
    cto_reset();
    for($i=1;$i<=8;$i++){cto_order(100+$i,'ali@example.test','09350000000',sprintf('2026-11-%02dT10:00:00+00:00',$i));}
    for($i=1;$i<=6;$i++){cto_order(200+$i,'other@example.test','09121234567',sprintf('2026-12-%02dT10:00:00+00:00',$i));}
    cto_order(300,'ali@example.test','09121234567','2026-12-10T10:00:00+00:00');
    $resp=cto_get(array('email'=>'ali@example.test','phone'=>'09121234567'));
    assert_same(array(300,206,205,204,203,202,201,108,107,106),cto_ids($resp));assert_same(10,$resp->get_data()['count']);
    assert_count(2,$GLOBALS['cto_queries']);
    foreach($GLOBALS['cto_queries'] as $q){assert_same(10,$q['limit']);assert_same('date',$q['orderby']);assert_same('DESC',$q['order']);assert_same('shop_order',$q['type']);assert_same('objects',$q['return']);}
});

test_case('customer-orders lists every status but trash, auto-draft and checkout-draft, and never a refund',function(){
    cto_reset();
    $statuses=array('pending','processing','on-hold','completed','cancelled','refunded','failed','checkout-draft','trash','auto-draft');
    foreach($statuses as $i=>$s){cto_order(400+$i,'ali@example.test','',sprintf('2026-12-%02dT10:00:00+00:00',$i+1),array('status'=>$s));}
    $GLOBALS['wc_orders'][990]=new CTO_Refund();
    $q=invoke_private_static('MetisBot_AI_Connector','contact_order_statuses');
    assert_same(array('wc-pending','wc-processing','wc-on-hold','wc-completed','wc-cancelled','wc-refunded','wc-failed'),$q);
    $data=cto_get(array('email'=>'ali@example.test'))->get_data();
    assert_same(array(406,405,404,403,402,401,400),cto_ids(cto_get(array('email'=>'ali@example.test'))));
    assert_same(array('failed','refunded','cancelled','completed','on-hold','processing','pending'),array_map(function($o){return $o['status'];},$data['orders']));
    // Even when a store's query returns them, the PHP check drops trash, drafts and refunds.
    $c=metisbot_test_connector();
    $GLOBALS['cto_ignore_filters']=true;
    $found=invoke_private($c,'find_contact_orders',array('ali@example.test',''));
    assert_count(7,$found);
    foreach($found as $o){assert_false(in_array($o->get_status(),array('trash','auto-draft','checkout-draft'),true));assert_instance_of('WC_Order',$o);}
});

test_case('customer-orders answers 200 with an empty list when nothing matches',function(){
    cto_reset();cto_order(1,'ali@example.test','09121234567','2026-12-01T10:00:00+00:00');
    $resp=cto_get(array('email'=>'nobody@example.test','phone'=>'09359999999'));
    assert_same(200,$resp->status);assert_same(array('orders'=>array(),'count'=>0),$resp->get_data());
});

test_case('customer-orders falls back for orders without edit URL or item count and hides malformed values',function(){
    cto_reset();
    $GLOBALS['wc_orders'][77]=new WC_Order(77,array('email'=>'ali@example.test','number'=>'','total'=>array('x'),'currency'=>array('y'),'status'=>'completed','created'=>'2026-12-01T13:45:00+03:30'));
    $o=cto_get(array('email'=>'ali@example.test'))->get_data()['orders'][0];
    assert_same('77',$o['number']);assert_same('0',$o['total']);assert_same('',$o['currency']);assert_same(0,$o['item_count']);
    assert_same('2026-12-01T10:15:00Z',$o['created_at'],'creation time is UTC');
    assert_same('https://shop.example.test/wp-admin/post.php?post=77&action=edit',$o['admin_url']);
    assert_same('تکمیل شده',$o['status_label']);
});

test_case('customer-orders failure is a 500 without the contact data in the log, and no WooCommerce is a 503',function(){
    cto_reset();$GLOBALS['cto_throw']=true;
    $resp=metisbot_test_connector()->rest_customer_orders(cto_request(array('email'=>'ali@example.test','phone'=>'09121234567')));
    assert_instance_of('WP_Error',$resp);assert_same('metisbot_ai_customer_orders_failed',$resp->get_error_code());assert_same(500,$resp->get_error_data()['status']);
    $logs=wp_json_encode(metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array()));
    assert_contains('Customer orders endpoint failed',$logs);assert_not_contains('09121234567',$logs);
    $source=file_get_contents(dirname(__DIR__,2).'/metisbot-ai.php');
    assert_contains("if (!function_exists('wc_get_orders')) {\n            return new WP_Error('metisbot_ai_woocommerce_missing'",$source);
});

test_case('customer-orders is read-only: no queue rows, no outbound calls, no option writes',function(){
    cto_reset();cto_order(1,'ali@example.test','09121234567','2026-12-01T10:00:00+00:00');
    $before=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);
    cto_get(array('email'=>'ali@example.test','phone'=>'09121234567'));
    assert_count(0,$GLOBALS['wpdb']->queue);assert_count(0,$GLOBALS['wp_remote_calls']);assert_same($before,metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME));
});

// ---- logged-in user identity for the widget ----

test_case('guests get no identity and the page stays cacheable',function(){
    $c=cto_widget_ready();
    $c->enqueue_widget();
    assert_true(!empty($GLOBALS['wp_enqueued_scripts'][MetisBot_AI_Connector::HANDLE]),'the widget itself still loads');
    assert_count(0,$GLOBALS['cto_inline']);
    assert_null(invoke_private($c,'get_widget_identity',array()));
    assert_false(defined('DONOTCACHEPAGE'),'guest pages must not be marked uncacheable');
});

test_case('identity is not printed when the panel switch is off, the site is not paired or the user id is 0',function(){
    $c=cto_widget_ready(array('recognize_logged_in_users_enabled'=>false));cto_user();$c->enqueue_widget();assert_count(0,$GLOBALS['cto_inline'],'switch off');
    $c=cto_widget_ready(array('master_enabled'=>false));cto_user();$c->enqueue_widget();assert_count(0,$GLOBALS['cto_inline'],'master off');
    $c=cto_widget_ready(array('expires_at_gmt'=>gmdate('c',time()-30*86400)));cto_user();$c->enqueue_widget();assert_count(0,$GLOBALS['cto_inline'],'expired lease');
    $c=cto_widget_ready(array(),array('integration_token'=>''));cto_user();$c->enqueue_widget();assert_count(0,$GLOBALS['cto_inline'],'not paired');
    $c=cto_widget_ready();cto_user(array('ID'=>0));$c->enqueue_widget();assert_count(0,$GLOBALS['cto_inline'],'no user');
    assert_false(defined('DONOTCACHEPAGE'));
});

test_case('identity is never printed on admin, AJAX, REST or feed requests',function(){
    foreach(array('admin','ajax','json','feed') as $mode){
        $c=cto_widget_ready();cto_user();
        $GLOBALS['wp_is_admin']=$mode==='admin';$GLOBALS['wp_doing_ajax']=$mode==='ajax';$GLOBALS['wp_json_request']=$mode==='json';$GLOBALS['wp_is_feed']=$mode==='feed';
        assert_null(invoke_private($c,'get_widget_identity',array()),$mode);
        $c->enqueue_widget();$c->shortcode_widget();assert_count(0,$GLOBALS['cto_inline'],$mode);
        $GLOBALS['wp_is_admin']=false;$GLOBALS['wp_doing_ajax']=false;$GLOBALS['wp_json_request']=false;$GLOBALS['wp_is_feed']=false;
    }
});

test_case('a logged-in user gets window.metisBotIdentity before the widget boot script with a verifiable signature',function(){
    $c=cto_widget_ready();cto_user();$before=time();
    $c->enqueue_widget();
    assert_count(1,$GLOBALS['cto_inline']);
    list($json,$id)=cto_identity_json($GLOBALS['cto_inline'][0]);
    assert_same(array('v','uid','login','email','name','registered','ts','sig'),array_keys($id));
    assert_same(1,$id['v']);assert_same(42,$id['uid']);assert_same('ali',$id['login']);assert_same('ali@example.test',$id['email']);assert_same('Ali Test',$id['name']);
    assert_same(gmmktime(11,0,0,12,22,2025),$id['registered'],'user_registered is GMT');
    assert_true($id['ts']>=$before&&$id['ts']<=time()+1);
    assert_same(MetisBot_AI_Platform::widget_identity_signature('test-token',$id['uid'],$id['login'],$id['email'],$id['name'],$id['registered'],$id['ts']),$id['sig']);
    assert_true(defined('DONOTCACHEPAGE')&&DONOTCACHEPAGE===true,'logged-in output is marked not cacheable');
});

test_case('identity JSON cannot break out of the script and cannot meet the loader tag filter',function(){
    $c=cto_widget_ready();cto_user(array('display_name'=>'</script><script>alert(1)</script> x src=evil "q" \'a\' & b','user_login'=>'a=b'));
    $c->enqueue_widget();
    list($json,$id)=cto_identity_json($GLOBALS['cto_inline'][0]);
    foreach(array('<','>','=',"'",'&') as $ch){assert_not_contains($ch,$json,$ch);}
    assert_same('</script><script>alert(1)</script> x src=evil "q" \'a\' & b',$id['name'],'the value round-trips exactly');
    assert_same('a=b',$id['login']);
    assert_same(MetisBot_AI_Platform::widget_identity_signature('test-token',$id['uid'],$id['login'],$id['email'],$id['name'],$id['registered'],$id['ts']),$id['sig'],'signed over the decoded values');
    // The loader filter only edits the script tag itself.
    $tag="<script id=\"metisbot-ai-widget-js-before\">".$GLOBALS['cto_inline'][0][1]."</script>\n<script src='https://shop.example.test/boot.js' id='metisbot-ai-widget-js'></script>";
    $filtered=$c->filter_widget_script_tag($tag,MetisBot_AI_Connector::HANDLE,'https://shop.example.test/boot.js');
    assert_contains($GLOBALS['cto_inline'][0][1],$filtered,'inline identity unchanged by the tag filter');
});

test_case('identity keeps Persian names exactly and uses 0 for a missing registration date',function(){
    $c=cto_widget_ready();cto_user(array('display_name'=>'سارا کریمی','user_registered'=>'0000-00-00 00:00:00'));
    $id=invoke_private($c,'get_widget_identity',array());
    assert_same('سارا کریمی',$id['name']);assert_same(0,$id['registered']);
    $c=cto_widget_ready();cto_user(array('user_registered'=>array('bad'),'user_email'=>null));
    $id=invoke_private($c,'get_widget_identity',array());assert_same(0,$id['registered']);assert_same('',$id['email']);
});

test_case('shortcode mode prints the identity once with the widget',function(){
    $c=cto_widget_ready(array(),array('load_mode'=>'shortcode'));cto_user();
    assert_same('',$c->shortcode_widget());assert_same('',$c->shortcode_widget());
    assert_count(1,$GLOBALS['cto_inline']);cto_identity_json($GLOBALS['cto_inline'][0]);
    assert_true(invoke_private($c,'add_widget_identity_script',array(invoke_private($c,'get_options'))));
});

test_case('identity is not printed when JSON encoding fails',function(){
    $c=cto_widget_ready();cto_user();$GLOBALS['wp_json_encode_handler']=function(){return false;};
    assert_false(invoke_private($c,'add_widget_identity_script',array()));assert_count(0,$GLOBALS['cto_inline']);
    $GLOBALS['wp_json_encode_handler']=null;
});

exit(run_registered_tests());
