<?php
use EspacioSutil\Mobile\Membership;
use EspacioSutil\Mobile\SharedTrial;
use EspacioSutil\Mobile\Registration;
use EspacioSutil\Mobile\Access;
use EspacioSutil\Mobile\Schema;
if(WP_ENV!=='staging'||gethostname()!=='espacio-sutil-staging'||!defined('WP_CLI'))throw new RuntimeException('Sólo staging CLI');
global $wpdb;
if ((string)$wpdb->get_var("SELECT COUNT(*) FROM ".Schema::table('subscriptions'))!=='0')throw new RuntimeException('Este ensayo exige cero referencias nativas preexistentes.');
add_filter('pre_http_request',static fn()=>new WP_Error('synthetic_only','Sin conexiones externas'),PHP_INT_MAX);
$_SERVER['HTTPS']='on';$_SERVER['REMOTE_ADDR']='198.51.100.'.random_int(1,250);
$GLOBALS['billing_checks']=[];$created=[];$code='';$suffix=strtolower(wp_generate_password(12,false));$email='cde-billing-'.$suffix.'@example.invalid';$password=wp_generate_password(32,false).'4@';
$cfg=tempnam(sys_get_temp_dir(),'cde-billing-fixture-');chmod($cfg,0600);
file_put_contents($cfg,json_encode(['google'=>['enabled'=>false,'environment'=>'sandbox','products'=>['synthetic.month'=>['level_id'=>11,'base_plan_id'=>'month','billing_period'=>'P1M','trial_offer_id'=>'prueba-7-dias']]],'apple'=>['enabled'=>false],'stripe'=>['enabled'=>false]]));putenv('CDE_BILLING_CONFIG_FILE='.$cfg);
$mail=static function($pre,$attributes)use(&$code,$email){if($attributes['to']===$email&&preg_match('/\b([0-9]{6})\b/',$attributes['message'],$m))$code=$m[1];return true;};add_filter('pre_wp_mail',$mail,PHP_INT_MAX,2);
function check_billing($condition,$name){if(!$condition)throw new RuntimeException('FAIL: '.$name);$GLOBALS['billing_checks'][]=$name;}
function request_billing($path,$body=null,$token=null,$method=null){$r=new WP_REST_Request($method??($body===null?'GET':'POST'),'/cde-mobile/v1'.$path);$r->set_header('content-type','application/json');if($token)$r->set_header('authorization','Bearer '.$token);if($body!==null)$r->set_body(wp_json_encode($body));return rest_do_request($r);}
try {
 check_billing(request_billing('/membership')->get_status()===401,'membership requires session');
 foreach (['apple'=>['signedPayload'=>'synthetic'],'google'=>['message'=>['data'=>'e30=']]] as $provider=>$payload) {
  $notice=request_billing('/membership/notifications/'.$provider,$payload);
  check_billing($notice->get_status()===503&&$notice->get_data()['code']==='store_unavailable',$provider.' notification without authorization reaches disabled provider');
 }
 check_billing(request_billing('/auth/register',['name'=>'Prueba sintética','email'=>$email,'consent'=>false])->get_status()===422,'consent required');
 $start=request_billing('/auth/register',['name'=>'Prueba sintética','email'=>$email,'consent'=>true]);check_billing($start->get_status()===200,'registration challenge');
 check_billing(!email_exists($email)&&strlen($code)===6,'no account before email verification (mail captured, not sent)');$reg=$start->get_data()['registration_token'];
 check_billing(request_billing('/auth/register/confirm',['registration_token'=>$reg,'code'=>'000000','password'=>$password])->get_status()===422,'incorrect code rejected');
 $confirm=request_billing('/auth/register/confirm',['registration_token'=>$reg,'code'=>$code,'password'=>$password]);check_billing($confirm->get_status()===200,'registration confirmed');$user=(int)email_exists($email);$created[]=$user;
 check_billing($user>0&&get_userdata($user)->roles===['subscriber'],'new account is subscriber');
 check_billing(request_billing('/auth/register/confirm',['registration_token'=>$reg,'code'=>$code,'password'=>$password])->get_status()===422,'registration cannot replay');
 $login=request_billing('/auth/login',['login'=>$email,'password'=>$password,'device_label'=>'Synthetic billing QA']);check_billing($login->get_status()===200,'login after registration');$token=$login->get_data()['access_token'];
 $supportId=wp_generate_uuid4();$support=request_billing('/account/support',['operation_id'=>$supportId,'subject'=>'Uso de la app','message'=>'Consulta sintética temporal para comprobar eliminación de datos.','privacy_consent'=>true],$token);check_billing($support->get_status()===200,'synthetic support stored');
 $me=request_billing('/me',null,$token);check_billing(!$me->get_data()['access']['granted'],'registration alone grants no course');
 $membership=request_billing('/membership',null,$token);check_billing($membership->get_status()===200,'membership read');$data=$membership->get_data();check_billing($data['store_ready']===['apple'=>false,'google'=>false]&&$data['products']===[],'stores fail closed without accounts');
 wp_set_current_user($user);
 $webLevel=pmpro_getLevel(11);
 check_billing(EspacioSutil\Mobile\SharedTrial::webCheck(true,$webLevel,true)===true&&!get_user_meta($user,'cde_purchase_intent',true),'disabled stores leave web checkout unreserved');
 wp_set_current_user(0);
 check_billing(request_billing('/membership/purchase',['provider'=>'google','reference'=>'synthetic-token','user_id'=>1],$token)->get_status()===422,'client cannot set purchase owner');
 check_billing(request_billing('/membership/purchase',['provider'=>'google','reference'=>'synthetic-token'],$token)->get_status()===503,'unconfigured verification never succeeds');
 check_billing(request_billing('/membership/intent',['provider'=>'google','product_id'=>'synthetic.month'],$token)->get_status()===503,'unconfigured checkout never starts');
 check_billing(request_billing('/account/delete',['current_password'=>'incorrect','confirm'=>true,'understands_subscriptions'=>true],$token)->get_status()===422,'deletion requires current password');
 check_billing(request_billing('/membership/manage',['id'=>'web:1','action'=>'cancel_renewal','current_password'=>$password],$token)->get_status()===404,'subscription management scoped to owner');
 $other=wp_insert_user(['user_login'=>'cde_synthetic_'.$suffix,'user_email'=>'other-'.$email,'user_pass'=>$password,'role'=>'subscriber']);if(is_wp_error($other))throw new RuntimeException('fixture user');$created[]=$other;
 $snapshot=['provider'=>'google','environment'=>'sandbox','account_token'=>$data['account_token'],'reference'=>'synthetic-'.$suffix,'product_id'=>'synthetic.month','base_plan_id'=>'month','offer_id'=>'','trial_used'=>false,'status'=>'active','expires_at'=>time()+3600,'auto_renew'=>true,'checked_at'=>time()];
 check_billing(Membership::validate($snapshot,'google',$data['account_token'],['synthetic.month'=>['level_id'=>11,'base_plan_id'=>'month']]),'synthetic verified shape');
 $saved=Membership::persist($user,$snapshot);check_billing(!is_wp_error($saved),'synthetic entitlement persisted');check_billing(Access::member($user)===true,'native entitlement reaches shared PMPro access');
 wp_set_current_user($user);$GLOBALS['pmpro_level']=pmpro_getLevel(12);check_billing(apply_filters('pmpro_checkout_checks',true)===false,'native membership blocks duplicate web checkout');wp_set_current_user(0);
 check_billing(count(Membership::webSubscriptions($user))===0,'native entitlement creates no Stripe subscription');
 check_billing(!is_wp_error(Membership::persist($user,$snapshot))&&count(Membership::rows($user))===1,'purchase persistence idempotent');
 check_billing(is_wp_error(Membership::persist($other,$snapshot)),'reference cannot move to another account');
 // Trial consumption uses the same WordPress flag as checkout, committed with the entitlement.
 $trial=$snapshot;$trial['reference']='trial-'.$suffix;$trial['offer_id']='prueba-7-dias';$trial['trial_used']=true;
 check_billing(!EspacioSutil\Mobile\SharedTrial::used($user),'paid fixture did not consume trial');
 $trial['status']='pending';$trial['trial_used']=false;
 check_billing(!is_wp_error(Membership::persist($user,$trial))&&!EspacioSutil\Mobile\SharedTrial::used($user),'pending receipt does not consume trial');
 $trial['status']='active';$trial['trial_used']=true;
 check_billing(!is_wp_error(Membership::persist($user,$trial)),'verified trial persists');
 check_billing(!espaciosutil_pmpro_user_is_eligible_for_trial($user,11),'web sees Google trial used');
 check_billing(!is_wp_error(Membership::persist($user,$trial)),'trial restoration is idempotent');
 $second=$trial;$second['reference']='second-trial-'.$suffix;
 check_billing(is_wp_error(Membership::persist($user,$second)),'second trial rejected');
 $secondHash=Membership::referenceHash('google',$second['reference']);global $wpdb;
 check_billing(!$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Schema::table('subscriptions').' WHERE reference_hash=%s',$secondHash)),'rejected second trial rolls back entitlement');
 espaciosutil_pmpro_mark_trial_used($other);
 $otherTrial=$trial;$otherTrial['reference']='web-used-trial-'.$suffix;$otherTrial['account_token']=Membership::accountToken($other);
 check_billing(is_wp_error(Membership::persist($other,$otherTrial)),'prior web trial rejects Google trial');
 check_billing(Membership::read($other)['review_required']&&strpos(wp_json_encode(get_user_meta($other,'cde_billing_review',true)),$otherTrial['reference'])===false,'trial conflict retained for support without receipt');
 check_billing(!$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Schema::table('subscriptions').' WHERE reference_hash=%s',Membership::referenceHash('google',$otherTrial['reference']))),'prior web trial rejection leaves no entitlement');
 $trial['status']='revoked';check_billing(!is_wp_error(Membership::persist($user,$trial)),'trial revocation remains consumed');
 check_billing(EspacioSutil\Mobile\SharedTrial::used($user),'revocation does not restore trial eligibility');
 $snapshot['status']='revoked';check_billing(!is_wp_error(Membership::persist($user,$snapshot))&&Access::member($user)!==true,'revocation withdraws only native right');
 // A synthetic PMPro grant exercises coexistence without invoking checkout or a gateway.
 pmpro_changeMembershipLevel(11,$user);check_billing(Access::member($user)===true,'independent web right survives native revocation');
 $snapshot['reference']='replacement-'.$suffix;$snapshot['linked_reference']='missing-old-'.$suffix;$snapshot['status']='active';Membership::persist($user,$snapshot);
 $old=$snapshot;unset($old['linked_reference']);$old['reference']='missing-old-'.$suffix;check_billing(is_wp_error(Membership::persist($user,$old)),'unseen replaced reference remains unusable');
 // Exercise the real intent/read methods with a deliberately unusable verifier: no store calls possible.
 $fresh=wp_insert_user(['user_login'=>'cde_trial_'.$suffix,'user_email'=>'trial-'.$email,'user_pass'=>$password,'role'=>'subscriber']);if(is_wp_error($fresh))throw new RuntimeException('trial fixture user');$created[]=$fresh;
 $originalCfg=file_get_contents($cfg);$originalPython=getenv('CDE_BILLING_PYTHON');$originalVerifier=getenv('CDE_BILLING_VERIFIER');
 try {
  $testCfg=json_decode($originalCfg,true);$testCfg['google']['enabled']=true;$testCfg['google']['package_id']='org.example.synthetic';$testCfg['google']['service_account_file']=$cfg;
  file_put_contents($cfg,json_encode($testCfg));putenv('CDE_BILLING_PYTHON=/usr/bin/false');putenv('CDE_BILLING_VERIFIER='.__FILE__);
  $pushCfg=$testCfg;
  $rehearsal=$testCfg;
  $rehearsal['rehearsal_registration']=true;
  $rehearsal['google']['rehearsal_enabled']=true;
  $rehearsal['apple']=['enabled'=>true,'rehearsal_enabled'=>true,'environment'=>'sandbox','bundle_id'=>'org.example.synthetic',
    'issuer_id'=>'synthetic','key_id'=>'synthetic','subscription_group_id'=>'group','private_key_file'=>$cfg,'root_certificates'=>[$cfg],
    'products'=>['synthetic.month'=>['level_id'=>11,'billing_period'=>'P1M','trial_offer_id'=>'prueba-7-dias']]];
  file_put_contents($cfg,json_encode($rehearsal));
  check_billing(!Membership::salesOpen('apple',$fresh)&&!Membership::salesOpen('google',$fresh),'regular accounts cannot start a rehearsal');
  $address='cde-'.bin2hex(random_bytes(6)).'@example.invalid';
  $signup=['name'=>'Cuenta sintética','email'=>$address,'consent'=>true];
  $delivery=request_billing('/auth/register',$signup)->get_data();
  check_billing(strlen($delivery['sandbox_code']??'')===6&&!email_exists($address),'only simulated mailbox, no access yet');
  $confirmBody=['code'=>$delivery['sandbox_code'],'registration_token'=>$delivery['registration_token'],'password'=>$password];
  $confirmed=request_billing('/auth/register/confirm',$confirmBody);
  $sandboxUser=(int)email_exists($address);$created[]=$sandboxUser;
  check_billing($confirmed->get_status()===200&&$sandboxUser&&!get_user_meta($sandboxUser,'cde_email_verified_at',true),'simulated address never marked as a verified email');
  check_billing(!isset(request_billing('/auth/register',$signup)->get_data()['sandbox_code']),'existing account never receives a simulated code');
  check_billing(!isset(request_billing('/auth/register',['email'=>$email]+$signup)->get_data()['sandbox_code']),'other addresses never receive a simulated code');
  $sandboxState=Membership::read($sandboxUser);
  check_billing($sandboxState['sales_open']===['apple'=>true,'google'=>true]&&$sandboxState['purchase_available']&&!$sandboxState['access'],'both sandboxes available only for new synthetic user');
  $appleIntent=['protocol'=>2,'provider'=>'apple','product_id'=>'synthetic.month','base_plan_id'=>'','offer_id'=>'prueba-7-dias'];
  check_billing(is_wp_error(Membership::intent($sandboxUser,$appleIntent)),'installation required');
  $appleIntent['app_transaction_id']='test-installation';
  $reservation=Membership::intent($sandboxUser,$appleIntent);
  check_billing(!is_wp_error($reservation)&&$reservation['trial_days']===7&&!isset($reservation['introductory_offer_jws']),'Apple eligible without forcing an additional offer');
  check_billing(is_wp_error(Membership::intent($sandboxUser,['provider'=>'google','base_plan_id'=>'month']+$appleIntent)),'Apple checkout blocks simultaneous Play checkout');
  check_billing(!is_wp_error(SharedTrial::cancel($sandboxUser,['intent_id'=>$reservation['intent_id'],'reason'=>'not_started'])),'release Apple checkout');
  $appleProof=['provider'=>'apple','account_token'=>$sandboxState['account_token'],'reference'=>'apple-trial-'.$suffix,
    'environment'=>'sandbox','product_id'=>'synthetic.month','base_plan_id'=>'','offer_id'=>'prueba-7-dias',
    'trial_used'=>true,'auto_renew'=>true,'linked_reference'=>null,'checked_at'=>time()];
  $appleMock=tempnam(sys_get_temp_dir(),'cde-apple-');
  try {
   file_put_contents($appleMock,'<?php $r=json_decode(stream_get_contents(STDIN),true);$p=json_decode(file_get_contents($argv[1]),true)["fixture"];if($r["environment"]!=="sandbox"||$r["provider"]!=="apple"||$r["action"]!=="verify"||$r["reference"]!==$p["reference"])exit(3);echo json_encode($p);');
   putenv('CDE_BILLING_PYTHON='.PHP_BINARY);putenv('CDE_BILLING_VERIFIER='.$appleMock);
   $purchase=['provider'=>'apple','reference'=>$appleProof['reference']];
   $appleStart=Membership::intent($sandboxUser,$appleIntent);
   check_billing(!is_wp_error($appleStart),'retry Apple after cancellation');
   foreach(['active'=>true,'grace'=>true,'hold'=>false,'active_again'=>true,'expired'=>false] as $status=>$expectedAccess) {
    $appleProof['status']=$status==='active_again'?'active':$status;
    $appleProof['expires_at']=$status==='expired'?time()-1:time()+3600;
    $rehearsal['fixture']=$appleProof;
    file_put_contents($cfg,json_encode($rehearsal));
    $saved=Membership::purchase($sandboxUser,$purchase);
    check_billing(!is_wp_error($saved)&&$saved['finishable']===($status!=='hold'),'Apple finish '.$status);
    $state=Membership::read($sandboxUser);
    check_billing($state['access']===$expectedAccess,'Apple PMPro '.$status);
    check_billing(count($state['subscriptions'])===1&&!$state['purchase_in_progress'],'Apple single contract '.$status);
    check_billing(!espaciosutil_pmpro_user_is_eligible_for_trial($sandboxUser,11)&&!$state['products'][1]['trial']['eligible'],'Apple trial shared with Play and web '.$status);
   }
   check_billing(is_wp_error(Membership::purchase($fresh,$purchase)),'Apple receipt cannot move to another account');
   check_billing(count(Membership::webSubscriptions($sandboxUser))===0,'Apple creates no Stripe contract');
  } finally {
   putenv('CDE_BILLING_PYTHON=/usr/bin/false');putenv('CDE_BILLING_VERIFIER='.__FILE__);
   unlink($appleMock);
   $wpdb->delete(Schema::table('subscriptions'),['provider'=>'apple','user_id'=>$sandboxUser,'reference_hash'=>Membership::referenceHash('apple',$appleProof['reference'])]);
  }
  check_billing(is_wp_error(Membership::intent($sandboxUser,$appleIntent)),'used trial prevents second Apple trial');
  $appleIntent['offer_id']='';
  check_billing(is_wp_error(Membership::intent($sandboxUser,$appleIntent))&&!SharedTrial::reservation($sandboxUser),'unavailable signer leaves no reservation');
  $pushCfg['google']['enabled']=false;
  $pushCfg['google']['notifications_enabled']=true;
  $pushCfg['google']['notification_audience']='https://example.invalid/google';
  $pushCfg['google']['notification_service_account']='push@example.invalid';
  file_put_contents($cfg,json_encode($pushCfg));
  $closed=Membership::read($fresh);
  check_billing(!$closed['store_ready']['google']&&$closed['products']===[],'notification mode hides purchase products');
  foreach(['verify','acknowledge'] as $action){
   $denied=Membership::verify('google','synthetic',$action);
   check_billing(is_wp_error($denied)&&$denied->get_error_code()==='store_unavailable','notification mode rejects '.$action);
  }
  $unsigned=Membership::notification('google',['message'=>['data'=>'e30=']],'');
  check_billing(is_wp_error($unsigned)&&$unsigned->get_error_code()==='verification_unavailable','notification mode requires authenticated verifier');
  file_put_contents($cfg,json_encode($testCfg));
  $newRead=Membership::read($fresh);check_billing($newRead['products'][0]['trial']['eligible']===true,'membership exposes eligibility from WordPress');
  $intentBody=['protocol'=>2,'provider'=>'google','product_id'=>'synthetic.month','base_plan_id'=>'month','offer_id'=>'prueba-7-dias'];
  check_billing(!$newRead['sales_open']['google']&&!$newRead['purchase_available']&&$newRead['store_ready']['google'],'closed sales keep restoration available');
  check_billing(is_wp_error(Membership::intent($fresh,$intentBody)),'sales closed by default');
  $testCfg['google']['sales_enabled']=true;
  file_put_contents($cfg,json_encode($testCfg));
  $closedApple=Membership::intent($fresh,['provider'=>'apple']+$intentBody);
  check_billing(is_wp_error($closedApple)&&$closedApple->get_error_code()==='store_unavailable','apple not offered without sandbox configuration');
  $legacy=$intentBody;unset($legacy['protocol']);
  check_billing(Membership::intent($fresh,$legacy)->get_error_code()==='update_required','pre-protocol version cannot start');
  $legacy=$intentBody;unset($legacy['offer_id']);check_billing(is_wp_error(Membership::intent($fresh,$legacy)),'legacy request cannot silently buy without trial policy');
  $userData=get_userdata($fresh);
  $trialLogin=request_billing('/auth/login',['login'=>$userData->user_email,'password'=>$password,'device_label'=>'Synthetic QA']);
  $trialToken=$trialLogin->get_data()['access_token'];
  $apiIntent=request_billing('/membership/intent',$intentBody,$trialToken);
  check_billing($apiIntent->get_status()===200&&!empty($apiIntent->get_data()['intent_id']),'REST intent protocol accepted');
  $apiCancel=request_billing('/membership/intent/cancel',['intent_id'=>$apiIntent->get_data()['intent_id'],'reason'=>'not_started'],$trialToken);
  check_billing($apiCancel->get_status()===200&&$apiCancel->get_data()===['released'=>true],'REST cancellation by owner');
  $intent=Membership::intent($fresh,$intentBody);check_billing(!is_wp_error($intent)&&$intent['trial_days']===7,'new account gets authorized trial intent');
  check_billing(is_wp_error(Membership::intent($fresh,$intentBody))&&!Membership::read($fresh)['purchase_available'],'identical concurrent intent refused');
  $cancel=['reason'=>'user_cancelled','intent_id'=>$intent['intent_id']];
  check_billing(request_billing('/membership/intent/cancel',$cancel,$token)->get_status()===409,'other account cannot release intent');
  check_billing(request_billing('/membership/intent/cancel',$cancel)->get_status()===401,'anonymous cancel rejected');
  check_billing(!EspacioSutil\Mobile\SharedTrial::used($fresh),'opening or abandoning intent does not consume');
  wp_set_current_user($fresh);$GLOBALS['pmpro_level']=pmpro_getLevel(11);check_billing(apply_filters('pmpro_checkout_checks',true)===false,'native intent blocks actual one-argument PMPro hook');wp_set_current_user(0);
  check_billing(SharedTrial::cancel($fresh,$cancel)['released']&&Membership::read($fresh)['purchase_available'],'explicit cancellation releases only own reservation');
  wp_set_current_user($fresh);$_REQUEST['tos']=1;$_REQUEST['legal_immediate_access']=1;check_billing(apply_filters('pmpro_checkout_order_creation_checks',true,pmpro_getLevel(11))===true,'web reserves after account creation with synthetic consent');unset($_REQUEST['tos'],$_REQUEST['legal_immediate_access']);wp_set_current_user(0);
  check_billing(is_wp_error(Membership::intent($fresh,$intentBody)),'web reservation blocks native intent');
  check_billing(is_wp_error(SharedTrial::cancel($fresh,$cancel)),'stale cancellation cannot unlock web');
  espaciosutil_pmpro_mark_trial_used($fresh);
  SharedTrial::webCompleted($fresh,(object)['status'=>'success','user_id'=>$fresh,'membership_id'=>11,'gateway_environment'=>'sandbox','timestamp'=>time()]);
  check_billing(SharedTrial::reservation($fresh)===null,'web checkout clears own reservation');
  check_billing(is_wp_error(Membership::intent($fresh,$intentBody)),'stale trial selection rejected after web consumption');
  $intentBody['offer_id']='';$normal=Membership::intent($fresh,$intentBody);check_billing(!is_wp_error($normal)&&$normal['trial_days']===0,'used trial authorizes base plan only');
  delete_user_meta($fresh,'cde_purchase_intent');delete_user_meta($fresh,'espaciosutil_pmpro_trial_used');
  $failed=$trial;$failed['reference']='failed-trial-'.$suffix;$failed['account_token']=Membership::accountToken($fresh);$failed['status']='active';
  $failMeta=static fn($check,$uid,$key)=>$uid===$fresh&&$key==='espaciosutil_pmpro_trial_used'?false:$check;
  add_filter('update_user_metadata',$failMeta,10,3);
  $caught=false;try {Membership::persist($fresh,$failed);}catch(RuntimeException $e){$caught=true;}finally{remove_filter('update_user_metadata',$failMeta,10);}
  check_billing($caught,'metadata storage failure detected');
  check_billing(!get_user_meta($fresh,'cde_trial_reference',true)&&!EspacioSutil\Mobile\SharedTrial::used($fresh),'metadata rollback removes claim and consumption');
  check_billing(!$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Schema::table('subscriptions').' WHERE reference_hash=%s',Membership::referenceHash('google',$failed['reference']))),'metadata failure rolls back entitlement');
  // The verifier runs in a separate process that reads only a generated fixture.
  $mock=tempnam(sys_get_temp_dir(),'cde-mock-');
  $proof=$snapshot;unset($proof['linked_reference']);$proof['reference']='renew-'.$suffix;
  $proof['account_token']=Membership::accountToken($fresh);$proof['expires_at']=time()+7200;$proof['checked_at']=time();
  $testCfg['google']['sales_enabled']=false;
  $testCfg['fixture']=$proof;
  file_put_contents($cfg,json_encode($testCfg));
  file_put_contents($mock,'<?php $r=json_decode(stream_get_contents(STDIN),true);$p=json_decode(file_get_contents($argv[1]),true)["fixture"];if($r["environment"]!=="sandbox"||$r["reference"]!==$p["reference"])exit(3);echo json_encode($p);');
  putenv('CDE_BILLING_PYTHON='.PHP_BINARY);putenv('CDE_BILLING_VERIFIER='.$mock);
  try {
   $pending=$proof;$pending['status']='pending';$pending['expires_at']=0;
   $wait=Membership::persist($fresh,$pending);
   check_billing(!$wait['finishable']&&Access::member($fresh)!==true,'pending cannot finish or grant access');
   $wpdb->update(Schema::table('subscriptions'),['last_attempt'=>time()-620],['user_id'=>$fresh]);
   do_action('cde_mobile_reconcile_memberships');
   $after=Membership::rows($fresh);
   check_billing(count($after)===1&&(int)$after[0]['expires_at']===$proof['expires_at']&&Access::member($fresh)===true,'missing notification recovered by scheduled callback while sales closed');
   $restored=Membership::purchase($fresh,['provider'=>'google','reference'=>$proof['reference']]);
   check_billing($restored===['verified'=>true,'finishable'=>true]&&count(Membership::rows($fresh))===1,'repeat restore while sales closed');
   $testCfg['google']['sales_enabled']=true;
   $testCfg['google']['products']['synthetic.year']=['level_id'=>13,'billing_period'=>'P1Y','trial_offer_id'=>'prueba-7-dias','base_plan_id'=>'year'];
   file_put_contents($cfg,json_encode($testCfg));
   $change=['protocol'=>2,'provider'=>'google','product_id'=>'synthetic.year','base_plan_id'=>'year','subscription_id'=>$after[0]['id'],'offer_id'=>''];
   check_billing(is_wp_error(Membership::intent($fresh,$change)),'replacement demands proof of former plan');
   $change['previous_reference']='other-account';
   check_billing(is_wp_error(Membership::intent($fresh,$change)),'foreign change token refused');
   $change['previous_reference']=$proof['reference'];
   $replacement=Membership::intent($fresh,$change);
   check_billing(!is_wp_error($replacement)&&$replacement['trial_days']===0&&is_wp_error(Membership::intent($fresh,$change)),'one change only without a new trial');
  } finally {unlink($mock);}
 } finally {
  file_put_contents($cfg,$originalCfg);putenv($originalPython===false?'CDE_BILLING_PYTHON':'CDE_BILLING_PYTHON='.$originalPython);putenv($originalVerifier===false?'CDE_BILLING_VERIFIER':'CDE_BILLING_VERIFIER='.$originalVerifier);wp_set_current_user(0);
 }
 // Verify deletion suppression even when PMPro's optional hook is enabled elsewhere.
 $GLOBALS['billing_cancelled']=0;$onChange=static function(){$GLOBALS['billing_cancelled']++;};add_action('pmpro_after_change_membership_level',$onChange);$cancelFilter=static fn()=>true;add_filter('pmpro_user_deletion_cancel_active_subscriptions',$cancelFilter,10,2);
 $deleted=request_billing('/account/delete',['current_password'=>$password,'confirm'=>true,'understands_subscriptions'=>true],$token);remove_filter('pmpro_user_deletion_cancel_active_subscriptions',$cancelFilter,10);
 remove_action('pmpro_after_change_membership_level',$onChange);check_billing($GLOBALS['billing_cancelled']===0,'deletion does not invoke membership cancellation');
 check_billing($deleted->get_status()===200&&!get_userdata($user),'account deletion completed');
 check_billing(request_billing('/me',null,$token)->get_status()===401,'deleted account token invalid');
 global $wpdb;check_billing((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}hf_submissions WHERE data LIKE %s",'%'.$wpdb->esc_like($supportId).'%'))===0,'support data erased with account');$table=Schema::table('subscriptions');check_billing((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE user_id=%d",$user))===0,'native records no longer identify deleted user');
 check_billing(is_wp_error(Membership::persist($other,$snapshot)),'deleted purchase cannot be rebound');
 echo wp_json_encode(['environment'=>'staging','store_calls'=>0,'email_delivery'=>'captured-only','passed'=>count($GLOBALS['billing_checks']),'checks'=>$GLOBALS['billing_checks']],JSON_PRETTY_PRINT)."\n";
} finally {
 require_once ABSPATH.'wp-admin/includes/user.php';
 foreach($created as $id)if($id&&get_userdata($id)){$_REQUEST['pmpro_delete_member_history']='1';wp_delete_user($id);}unset($_REQUEST['pmpro_delete_member_history']);
 global $wpdb;$table=Schema::table('subscriptions');$wpdb->query($wpdb->prepare("DELETE FROM $table WHERE product_id='synthetic.month' AND (reference_hash IN (%s,%s,%s,%s,%s,%s,%s,%s))",Membership::referenceHash('google','renew-'.$suffix),Membership::referenceHash('google','synthetic-'.$suffix),Membership::referenceHash('google','replacement-'.$suffix),Membership::referenceHash('google','missing-old-'.$suffix),Membership::referenceHash('google','trial-'.$suffix),Membership::referenceHash('google','second-trial-'.$suffix),Membership::referenceHash('google','web-used-trial-'.$suffix),Membership::referenceHash('google','failed-trial-'.$suffix)));
 foreach($created as $id){foreach(['sessions','revisions','receipts'] as $t)$wpdb->delete(Schema::table($t),['user_id'=>$id]);$wpdb->delete($wpdb->prefix.'pmpro_memberships_users',['user_id'=>$id]);}
 remove_filter('pre_wp_mail',$mail,PHP_INT_MAX);putenv('CDE_BILLING_CONFIG_FILE');unlink($cfg);
}
