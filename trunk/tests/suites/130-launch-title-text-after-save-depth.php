<?php
// Launch E2E fixes (9 Dec 2026): metisbot-ai#19 (titles and names reached MetisBot with HTML entities,
// "Can&#8217;t") and #20 (a post published with its builder meta in one request synced empty text, because the
// payload was built at transition_post_status before REST / importers / WP-CLI saved the meta).
require_once __DIR__.'/../harness/load-plugin.php';
require_once __DIR__.'/../harness/framework.php';

function tas_reset($over=array()){
    metisbot_test_reset_all();
    set_private(metisbot_test_connector(),'deferred_content_rebuilds',array());
    return metisbot_test_options(array_replace_recursive(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'15','woo_endpoint_enabled'=>'0',
        'capabilities'=>array('woocommerce_basic'=>true,'woocommerce_pro'=>true,'wordpress_content'=>true,'expires_at_gmt'=>gmdate('c',time()+3600)),
        'remote_policy'=>array('woocommerce_products_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600))),$over));
}
function tas_c(){return metisbot_test_connector();}
function tas_q(){return array_values($GLOBALS['wpdb']->queue);}
// Slugs are what WooCommerce stores and accepts (#9); they stay exactly as stored.
function tas_without_slugs($v){if(!is_array($v))return $v;$out=array();foreach($v as $k=>$x){if(in_array($k,array('slug','option_slug','option_slugs'),true))continue;$out[$k]=tas_without_slugs($x);}return $out;}
function tas_content($row){$p=json_decode((string)$row['payload'],true);return is_array($p)&&isset($p['content'])?$p['content']:array();}
function tas_elementor($marker){return wp_json_encode(array(array('elements'=>array(
    array('settings'=>array('title'=>'Opening hours '.$marker)),
    array('settings'=>array('tabs'=>array(array('tab_title'=>'Delivery','tab_content'=>'Free delivery code '.$marker)))),
))));}

// ---- #19: titles and names are plain text ----

test_case('#19 the live post 26: get_the_title() entities are decoded and tags stripped in the synced title',function(){
    tas_reset();
    $p=metisbot_test_wp_post(26,'post','publish','What AI Can—and Can&#8217;t—Do at Work','<p>Body</p>','');
    $m=invoke_private(tas_c(),'map_wordpress_content_for_ai',array($p));
    assert_same('What AI Can—and Can’t—Do at Work',$m['title']);
    $checksum=$m['checksum'];unset($m['checksum']);
    assert_same(hash('sha256',wp_json_encode($m,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),$checksum,'the checksum covers the plain title');
    $p2=metisbot_test_wp_post(27,'post','publish','&#8220;Tea&#8221; &amp; <em>Coffee</em>&nbsp;Guide <script>x()</script>','<p>Body</p>','');
    assert_same('“Tea” & Coffee Guide',invoke_private(tas_c(),'map_wordpress_content_for_ai',array($p2))['title']);
});

test_case('#19 term names are plain text in post taxonomies and in taxonomy events',function(){
    tas_reset();
    $p=metisbot_test_wp_post(28,'post','publish','T','<p>Body</p>','');
    $t=metisbot_test_wp_term(40,'category','Tips &amp; Tricks','tips-tricks');
    $GLOBALS['wp_object_terms'][28]['category']=array($t);
    $m=invoke_private(tas_c(),'map_wordpress_content_for_ai',array($p));
    $tax=(array)$m['taxonomies'];
    assert_same('Tips & Tricks',$tax['category'][0]['name']);
    assert_same('tips-tricks',$tax['category'][0]['slug'],'slugs are untouched');
    $term=invoke_private(tas_c(),'map_taxonomy_term_for_ai',array(metisbot_test_wp_term(41,'product_cat','Beans &amp; <b>Grounds</b>','beans'),'product_cat'));
    assert_same('Beans & Grounds',$term['name']);
});

test_case('#19 product names, categories, attribute labels and options, image and grouped child names are plain text',function(){
    tas_reset();
    metisbot_test_wp_post(700,'product','publish','Coffee &amp; Tea Set');
    $parent=new WC_Product(700,array('name'=>'Coffee &amp; Tea Set','type'=>'variable','children'=>array(701),'image_id'=>80,
        'attributes'=>array(new WC_Product_Attribute(0,'Size &amp; Fit',array('Small &#8211; Medium','Large'),false,true))));
    $GLOBALS['wc_products'][700]=$parent;
    $v=new WC_Product_Variation(701,array('parent_id'=>700,'name'=>'Coffee &amp; Tea Set &#8211; Small','variation_attributes'=>array('attribute_size'=>'Small &#8211; Medium')));
    $GLOBALS['wc_products'][701]=$v;metisbot_test_wp_post(701,'product_variation');
    metisbot_test_wp_post(80,'attachment','inherit','Can&#8217;t miss');
    $GLOBALS['wp_post_meta'][80]['_wp_attachment_image_alt']='Mug &amp; saucer';
    $cat=metisbot_test_wp_term(132,'product_cat','Beans &amp; Grounds');$GLOBALS['wp_object_terms'][700]['product_cat']=array($cat);
    $m=invoke_private(tas_c(),'map_product_for_ai',array($parent));
    assert_same('Coffee & Tea Set',$m['name']);
    assert_same('Beans & Grounds',$m['categories'][0]['name']);
    $json=wp_json_encode(tas_without_slugs($m),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    foreach(array('&amp;','&#8211;','&#8217;') as $entity)assert_not_contains($entity,$json,$entity);
    assert_same('Size &amp; Fit',$m['attributes'][0]['slug'],'a local attribute slug stays as WooCommerce stores it');
    assert_contains('Can’t miss',$json);assert_contains('Mug & saucer',$json);assert_contains('Size & Fit',$json);assert_contains('Small – Medium',$json);
    $vm=invoke_private(tas_c(),'map_product_for_ai',array($v));
    assert_same('Coffee & Tea Set – Small',$vm['name']);assert_same('Coffee & Tea Set',$vm['parent_name']);
    $grouped=new WC_Product(702,array('type'=>'grouped','children'=>array(703)));$GLOBALS['wc_products'][702]=$grouped;metisbot_test_wp_post(702,'product');
    $GLOBALS['wc_products'][703]=new WC_Product(703,array('name'=>'Child &amp; More'));metisbot_test_wp_post(703,'product','publish','Child &amp; More');
    $gm=invoke_private(tas_c(),'map_product_for_ai',array($grouped));
    assert_contains('Child & More',wp_json_encode($gm,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
});

test_case('#19 plain_text_for_ai decodes entities, never lets an encoded tag through and keeps literal comparisons',function(){
    assert_same('Can’t',MetisBot_AI_Connector::plain_text_for_ai('Can&#8217;t'));
    assert_same('Title',MetisBot_AI_Connector::plain_text_for_ai('&lt;script&gt;alert(1)&lt;/script&gt; Title'));
    assert_same('bold',MetisBot_AI_Connector::plain_text_for_ai('&lt;b&gt;bold&lt;/b&gt;'));
    assert_same('5 < 6 & 7 > 2',MetisBot_AI_Connector::plain_text_for_ai('5 &lt; 6 &amp; 7 &gt; 2'));
    assert_same('A B',MetisBot_AI_Connector::plain_text_for_ai("  A&nbsp;\n\t B  "));
    assert_same('&amp;',MetisBot_AI_Connector::plain_text_for_ai('&amp;amp;'),'one decoding pass only');
    assert_same('نقل‌قول',MetisBot_AI_Connector::plain_text_for_ai('نقل‌قول'),'the Persian zero-width non-joiner stays');
    assert_same('',MetisBot_AI_Connector::plain_text_for_ai(null));assert_same('',MetisBot_AI_Connector::plain_text_for_ai(array('x')));
});

// ---- #20: the payload is built again once the request has saved the meta ----

test_case('#20 the live post 46: an Elementor-only post created over REST with its meta is queued with the builder text at shutdown',function(){
    tas_reset();
    $p=metisbot_test_wp_post(46,'post','publish','Elementor only','','');
    $GLOBALS['wp_post_meta'][46]['_elementor_edit_mode']='builder';
    // wp_insert_post fires the status change before the REST controller writes _elementor_data.
    tas_c()->handle_wordpress_content_transition('publish','draft',$p);
    assert_count(0,tas_q(),'no text yet, nothing to queue at the status change');
    $GLOBALS['wp_post_meta'][46]['_elementor_data']=tas_elementor('WP-EL-305');
    do_action('shutdown');
    assert_count(1,tas_q());
    assert_same('wordpress.content.created',tas_q()[0]['event_name']);
    assert_same('wordpress_content:46',tas_q()[0]['dedupe_key']);
    assert_contains('Free delivery code WP-EL-305',tas_content(tas_q()[0])['content']);
    assert_same(array(),get_private(tas_c(),'deferred_content_rebuilds'),'the list is emptied');
});

test_case('#20 a header-only first payload is replaced in the same queue item, not sent twice',function(){
    tas_reset();
    $p=metisbot_test_wp_post(47,'post','publish','Header only','<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->','');
    $GLOBALS['wp_post_meta'][47]['_elementor_edit_mode']='builder';
    tas_c()->handle_wordpress_content_transition('publish','draft',$p);
    assert_count(1,tas_q());$first_cursor=(int)tas_q()[0]['event_cursor'];
    assert_not_contains('WP-EL-306',tas_content(tas_q()[0])['content']);
    $GLOBALS['wp_post_meta'][47]['_elementor_data']=tas_elementor('WP-EL-306');
    tas_c()->flush_deferred_wordpress_content();
    assert_count(1,tas_q(),'one queue item per post');
    $row=tas_q()[0];
    assert_same('pending',$row['status']);assert_true((int)$row['event_cursor']>$first_cursor,'the newer state wins');
    assert_same('wordpress.content.created',$row['event_name']);
    assert_contains('WP-EL-306',tas_content($row)['content']);
});

test_case('#20 the normal editor flow is not queued again: unchanged text keeps the first queue item',function(){
    tas_reset();
    $p=metisbot_test_wp_post(48,'post','publish','Editor','','');
    $GLOBALS['wp_post_meta'][48]['_elementor_edit_mode']='builder';
    $GLOBALS['wp_post_meta'][48]['_elementor_data']=tas_elementor('WP-EL-307');
    tas_c()->handle_wordpress_content_transition('publish','publish',$p);
    assert_count(1,tas_q());$cursor=tas_q()[0]['event_cursor'];$payload=tas_q()[0]['payload'];
    tas_c()->flush_deferred_wordpress_content();
    assert_count(1,tas_q());assert_same($cursor,tas_q()[0]['event_cursor']);assert_same($payload,tas_q()[0]['payload']);
    // A second flush (shutdown fired twice) does nothing either.
    tas_c()->flush_deferred_wordpress_content();assert_same($cursor,tas_q()[0]['event_cursor']);
});

test_case('#20 two status changes in one request keep the first event and rebuild once',function(){
    tas_reset();
    $p=metisbot_test_wp_post(49,'post','publish','Twice','<p>Draft text</p>','');
    $c=tas_c();
    $c->handle_wordpress_content_transition('publish','draft',$p);
    $c->handle_wordpress_content_transition('publish','publish',$p);
    $pending=get_private($c,'deferred_content_rebuilds');
    assert_count(1,$pending);assert_same('wordpress.content.created',$pending[49]['event']);
    $GLOBALS['wp_posts'][49]->post_content='<p>Final text</p>';
    $c->flush_deferred_wordpress_content();
    assert_count(1,tas_q());
    assert_same('wordpress.content.created',tas_q()[0]['event_name']);
    assert_contains('Final text',tas_content(tas_q()[0])['content']);
});

test_case('#20 posts that were unpublished, protected, deleted or turned content-free by shutdown are not queued again',function(){
    tas_reset();$c=tas_c();
    foreach(array(50,51,52,53) as $id){$GLOBALS['wp_post_meta'][$id]['_elementor_edit_mode']='builder';$c->handle_wordpress_content_transition('publish','draft',metisbot_test_wp_post($id,'post','publish','P'.$id,'',''));}
    assert_count(0,tas_q());
    foreach(array(50,51,52,53) as $id)$GLOBALS['wp_post_meta'][$id]['_elementor_data']=tas_elementor('M'.$id);
    $GLOBALS['wp_posts'][50]->post_status='draft';
    $GLOBALS['wp_posts'][51]->post_password='secret-for-test';
    unset($GLOBALS['wp_posts'][52]);
    $GLOBALS['wp_post_meta'][53]['_elementor_data']='';
    $c->flush_deferred_wordpress_content();
    assert_count(0,tas_q());
});

test_case('#20 nothing is rebuilt when content sync is off by shutdown, and a post whose status change could not be queued gets a second chance',function(){
    tas_reset();$c=tas_c();
    $c->handle_wordpress_content_transition('publish','draft',metisbot_test_wp_post(54,'post','publish','Off','<p>Text</p>',''));
    assert_count(1,tas_q());$GLOBALS['wpdb']->queue=array();
    metisbot_test_options(array('wordpress_sync_enabled'=>'0'));
    $c->flush_deferred_wordpress_content();
    assert_count(0,tas_q());assert_same(array(),get_private($c,'deferred_content_rebuilds'));
    // When the queue write failed at the status change, nothing was queued (empty fingerprint): the shutdown rebuild queues it.
    tas_reset();$c=tas_c();
    metisbot_test_wp_post(55,'post','publish','Retry','<p>Text</p>','');
    set_private($c,'deferred_content_rebuilds',array(55=>array('event'=>'wordpress.content.created','fingerprint'=>'')));
    $c->flush_deferred_wordpress_content();
    assert_count(1,tas_q());assert_same('wordpress.content.created',tas_q()[0]['event_name']);
});

test_case('#20 the shutdown hook is registered once per request, early, and only when a post was published',function(){
    tas_reset();$c=tas_c();
    $GLOBALS['wp_actions']['shutdown']=array();
    $c->handle_wordpress_content_transition('draft','draft',metisbot_test_wp_post(56,'post','draft','D','<p>Text</p>',''));
    assert_count(0,$GLOBALS['wp_actions']['shutdown']);
    $c->handle_wordpress_content_transition('publish','draft',metisbot_test_wp_post(57,'post','publish','A','<p>Text</p>',''));
    $c->handle_wordpress_content_transition('publish','draft',metisbot_test_wp_post(58,'post','publish','B','<p>Text</p>',''));
    assert_count(1,$GLOBALS['wp_actions']['shutdown']);
    assert_same(1,$GLOBALS['wp_actions']['shutdown'][0][0]);
    assert_same(array($c,'flush_deferred_wordpress_content'),$GLOBALS['wp_actions']['shutdown'][0][1]);
    assert_count(2,get_private($c,'deferred_content_rebuilds'));
    assert_same('',invoke_private_static('MetisBot_AI_Connector','content_payload_fingerprint',array(null)));
    $a=invoke_private_static('MetisBot_AI_Connector','content_payload_fingerprint',array(array('title'=>'x','modified_gmt'=>'1','checksum'=>'a')));
    assert_same($a,invoke_private_static('MetisBot_AI_Connector','content_payload_fingerprint',array(array('title'=>'x','modified_gmt'=>'2','checksum'=>'b'))),'time stamp and checksum are left out');
    invoke_private($c,'defer_wordpress_content_rebuild',array(0,'wordpress.content.created',null));
    assert_count(2,get_private($c,'deferred_content_rebuilds'),'an invalid id is ignored');
});

exit(run_registered_tests());
