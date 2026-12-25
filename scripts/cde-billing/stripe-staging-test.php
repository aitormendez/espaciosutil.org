<?php
use EspacioSutil\Mobile\StripeMembership;
use EspacioSutil\Mobile\Schema;
use EspacioSutil\Mobile\Membership;
use EspacioSutil\Mobile\SharedTrial;
if(WP_ENV!=='staging'||gethostname()!=='espacio-sutil-staging'||!defined('WP_CLI'))throw new RuntimeException('Sólo staging CLI');
$checks=[];$user=0;$sub=null;$keyFile=tempnam(sys_get_temp_dir(),'cde-key-fixture-');$config=tempnam(sys_get_temp_dir(),'cde-config-fixture-');chmod($keyFile,0600);chmod($config,0600);
file_put_contents($keyFile,'sk_test_'.str_repeat('0',24));file_put_contents($config,wp_json_encode(['stripe'=>['enabled'=>true,'checkout_checks_enabled'=>true,'environment'=>'sandbox','secret_key_file'=>$keyFile]]));putenv('CDE_BILLING_CONFIG_FILE='.$config);
$identifier='sub_synthetic'.str_replace('-','',wp_generate_uuid4());$live=false;$cancel=false;$posts=[];
$order=0;$session='cs_test_'.str_replace('-','',wp_generate_uuid4());$expiry=[];$calls=0;
$providerStatus='active';$broken=false;$ignoreChange=false;
$transport=static function($pre,$args,$url)use($identifier,&$live,&$cancel,&$posts,$session,&$expiry,&$calls,&$providerStatus,&$broken,&$ignoreChange){
 if($url==='https://api.stripe.com/v1/checkout/sessions/'.$session){
  $calls++;if(!StripeMembership::allowsTestRequest($args,$url))throw new RuntimeException('Unexpected checkout transport');
  return ['response'=>['code'=>200,'message'=>'OK'],'headers'=>[],'body'=>wp_json_encode($expiry),'cookies'=>[]];
 }
 if($url!=='https://api.stripe.com/v1/subscriptions/'.$identifier)return new WP_Error('synthetic_transport_only','External transport blocked in test');
 if(($args['method']??'GET')==='POST'){$posts[]=$args['body'];if(!$ignoreChange)$cancel=$args['body']['cancel_at_period_end']==='true';}
 return ['response'=>['code'=>200,'message'=>'OK'],'headers'=>[],'body'=>wp_json_encode(['id'=>$identifier,'livemode'=>$live,'status'=>$providerStatus,'cancel_at_period_end'=>$broken?null:$cancel,'current_period_end'=>time()+3600]),'cookies'=>[]];
};
add_filter('pre_http_request',$transport,PHP_INT_MAX,3);add_filter('pre_wp_mail','__return_false',PHP_INT_MAX);
function stripe_check($yes,$label){if(!$yes)throw new RuntimeException('FAIL: '.$label);}
try {
 $password=wp_generate_password(32,false).'4@';$user=wp_insert_user(['user_login'=>'cde_stripe_'.str_replace('-','',wp_generate_uuid4()),'user_email'=>'cde-stripe-'.wp_generate_uuid4().'@example.invalid','user_pass'=>$password,'role'=>'subscriber']);if(is_wp_error($user))throw new RuntimeException('fixture');
 global $wpdb;
 $orders=$wpdb->pmpro_membership_orders;
 $row=['code'=>substr(md5($session),0,10),'user_id'=>$user,'membership_id'=>11,'gateway'=>'stripe','gateway_environment'=>'sandbox','status'=>'token','timestamp'=>gmdate('Y-m-d H:i:s',time()-172800)];
 stripe_check($wpdb->insert($orders,$row)!==false,'fixture order');$order=(int)$wpdb->insert_id;
 update_pmpro_membership_order_meta($order,'stripe_checkout_session_id',$session);
 $expired=['object'=>'checkout.session','id'=>$session,'livemode'=>false,'status'=>'expired','payment_status'=>'unpaid','invoice'=>null,'subscription'=>null,'setup_intent'=>null,'payment_intent'=>null];
 $partial=$expired;unset($partial['invoice']);
 foreach([[],['status'=>'open'],['status'=>'complete'],['livemode'=>true],['id'=>'cs_test_other'],['subscription'=>'sub_bad'],['invoice'=>'in_bad'],['payment_intent'=>'pi_bad'],['setup_intent'=>'seti_bad'],['payment_status'=>'paid'],$partial] as $v){
  $expiry=($v===[]||$v===$partial)?$v:($v+$expired);
  stripe_check(SharedTrial::pendingWebOrder($user),'unresolved order stays pending');
 }
 $checks[]='old open, wrong environment, incomplete or paid checkout blocks';
 $expiry=$expired;
 stripe_check(!SharedTrial::pendingWebOrder($user)&&$calls===12,'expired unpaid only');
 $checks[]='expired unpaid session releases old token';
 stripe_check(!SharedTrial::pendingWebOrder($user)&&$calls===12,'expiry cache');
 $wpdb->update($orders,['status'=>'review'],['id'=>$order]);
 stripe_check(SharedTrial::pendingWebOrder($user),'review never released');
 $wpdb->update($orders,['status'=>'pending'],['id'=>$order]);
 stripe_check(SharedTrial::pendingWebOrder($user),'pending never released');
 $wpdb->update($orders,['gateway_environment'=>'live'],['id'=>$order]);
 stripe_check(!SharedTrial::pendingWebOrder($user)&&$calls===12,'ignore live on sandbox');
 $checks[]='review and pending protected, opposite environment excluded';
 $sub=PMPro_Subscription::create(['user_id'=>$user,'membership_level_id'=>11,'gateway'=>'stripe','gateway_environment'=>'sandbox','subscription_transaction_id'=>$identifier,'status'=>'active']);stripe_check($sub!==null,'PMPro fixture');
 $state=Membership::read($user);
 stripe_check(!$state['purchase_available']&&!$state['change_subscription_id']&&count($state['subscriptions'])===1,'web contract detected');
 $checks[]='active web contract recognized';
 $cfg=json_decode(file_get_contents($config),true);
 $cfg['google']=['enabled'=>true,'sales_enabled'=>true,'environment'=>'sandbox','service_account_file'=>$config,'package_id'=>'org.example.synthetic','products'=>['synthetic.month'=>['level_id'=>11,'base_plan_id'=>'month','billing_period'=>'P1M','trial_offer_id'=>'prueba-7-dias']]];
 file_put_contents($config,wp_json_encode($cfg));putenv('CDE_BILLING_PYTHON=/usr/bin/false');putenv('CDE_BILLING_VERIFIER='.$config);
 $state=Membership::read($user);
 $intent=Membership::intent($user,['protocol'=>2,'provider'=>'google','product_id'=>'synthetic.month','base_plan_id'=>'month','offer_id'=>'prueba-7-dias']);
 stripe_check($state['sales_open']['google']&&!$state['purchase_available']&&is_wp_error($intent)&&$intent->get_error_code()==='already_subscribed','active contract without level protects against duplicate signup');
 $checks[]='Stripe subscription without access prevents duplicate mobile purchase';
 $cfg['apple']=['enabled'=>true,'environment'=>'sandbox','bundle_id'=>'org.example.synthetic','issuer_id'=>'synthetic',
   'key_id'=>'synthetic','subscription_group_id'=>'group','private_key_file'=>$config,'root_certificates'=>[$config],
   'products'=>['synthetic.month'=>['level_id'=>11,'billing_period'=>'P1M','trial_offer_id'=>'prueba-7-dias']]];
 file_put_contents($config,wp_json_encode($cfg));
 stripe_check(Membership::enabled('apple')&&!Membership::salesOpen('apple',$user),'verification alone cannot enable sales');
 $cfg['apple']['sales_enabled']=true;
 file_put_contents($config,wp_json_encode($cfg));
 foreach(['active','trialing','past_due','unpaid','paused','incomplete'] as $providerStatus){
  $state=Membership::read($user);
  stripe_check(!$state['purchase_available']&&!$state['change_subscription_id']&&$state['subscriptions'][0]['status']===$providerStatus,'existing Stripe contract');
  foreach(['google','apple'] as $provider){
   $attempt=Membership::intent($user,['protocol'=>2,'provider'=>$provider,'product_id'=>'synthetic.month','base_plan_id'=>$provider==='apple'?'':'month','app_transaction_id'=>'synthetic','offer_id'=>'prueba-7-dias']);
   stripe_check(is_wp_error($attempt)&&$attempt->get_error_code()==='already_subscribed'&&!SharedTrial::reservation($user),'no parallel checkout '.$provider);
  }
  $checks[]='Stripe '.$providerStatus.' prevents both mobile checkouts';
 }
 $providerStatus='active';
 $id='web:'.$sub->get_id();
 $result=StripeMembership::manage($user,['id'=>$id,'action'=>'cancel_renewal','current_password'=>'wrong']);stripe_check(is_wp_error($result)&&count($posts)===0,'password prevents mutation');$checks[]='password prevents mutation';
 $result=StripeMembership::manage($user,['id'=>$id,'action'=>'cancel_renewal','current_password'=>$password]);stripe_check(!is_wp_error($result)&&$result['auto_renew']===false&&$posts===[['cancel_at_period_end'=>'true']],'cancellation defers to period end');$checks[]='cancellation defers to period end';
 $state=StripeMembership::snapshot($identifier);stripe_check(!is_wp_error($state)&&$state['auto_renew']===false,'state reads provider');$checks[]='state reads provider';
 StripeMembership::manage($user,['id'=>$id,'action'=>'cancel_renewal','current_password'=>$password]);stripe_check(count($posts)===1,'same cancellation is idempotent');$checks[]='same cancellation is idempotent';
 $result=StripeMembership::manage($user,['id'=>$id,'action'=>'resume_renewal','current_password'=>$password]);stripe_check(!is_wp_error($result)&&$result['auto_renew']===true&&$posts[1]===['cancel_at_period_end'=>'false'],'renewal resumes');$checks[]='renewal resumes';
 $live=true;$result=StripeMembership::manage($user,['id'=>$id,'action'=>'cancel_renewal','current_password'=>$password]);stripe_check(is_wp_error($result)&&count($posts)===2,'live response cannot mutate');$checks[]='live response cannot mutate';
 $live=false;$broken=true;
 $change=['id'=>$id,'action'=>'cancel_renewal','current_password'=>$password];
 stripe_check(is_wp_error(StripeMembership::manage($user,$change))&&count($posts)===2,'unknown renewal cannot mutate');
 $state=Membership::read($user);
 stripe_check(!$state['purchase_available']&&$state['subscriptions'][0]['manage']==='support','incomplete response disables actions');
 $checks[]='missing renewal state blocks mutation and parallel signup';
 $broken=false;$ignoreChange=true;
 $result=StripeMembership::manage($user,$change);
 stripe_check(is_wp_error($result)&&$result->get_error_code()==='stripe_unconfirmed'&&count($posts)===3,'contradictory response');
 stripe_check(is_wp_error(StripeMembership::manage($user,['action'=>'unknown']+$change))&&count($posts)===3,'unknown action');
 $checks[]='a successful HTTP status alone never confirms cancellation';
 $args=['method'=>'POST','redirection'=>0,'headers'=>['Authorization'=>'Bearer '.file_get_contents($keyFile)],'body'=>['cancel_at_period_end'=>'true']];$url='https://api.stripe.com/v1/subscriptions/'.$identifier;
 stripe_check(StripeMembership::allowsTestRequest($args,$url),'specific test request allowed');
 foreach(['refunds','charges'] as $path)stripe_check(!StripeMembership::allowsTestRequest($args,'https://api.stripe.com/v1/'.$path),'no '.$path);$checks[]='network exception excludes charges and refunds';
 $args['body']=['items'=>[]];stripe_check(!StripeMembership::allowsTestRequest($args,$url),'no price changes through renewal endpoint');$checks[]='network exception excludes unapproved changes';
 echo wp_json_encode(['environment'=>'staging','provider'=>'Stripe','verification'=>'HTTP responses simulated; no Stripe requests','passed'=>count($checks),'checks'=>$checks],JSON_PRETTY_PRINT)."\n";
}finally{
 remove_filter('pre_http_request',$transport,PHP_INT_MAX);global $wpdb;if($sub)$wpdb->delete($wpdb->prefix.'pmpro_subscriptions',['id'=>$sub->get_id()]);
 if($order){
  delete_transient('cde_expired_'.hash('sha256',implode(':',[$order,$user,11,'sandbox',$session])));
  delete_pmpro_membership_order_meta($order,'stripe_checkout_session_id');
  $wpdb->delete($orders,['id'=>$order,'user_id'=>$user]);
 }
 if(is_int($user)&&$user>0){require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($user);$wpdb->delete(Schema::table('limits'),['bucket'=>'unused-fixture']);}
 putenv('CDE_BILLING_CONFIG_FILE');unlink($keyFile);unlink($config);
}
