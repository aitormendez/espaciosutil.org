<?php
namespace {
    define('WP_ENV','staging');
    class WP_Error { public function __construct(public $code,public $message,public $data=[]){} public function get_error_message(){return $this->message;} }
    function is_wp_error($v){return $v instanceof WP_Error;}
    function add_filter(...$args){} function add_action(...$args){} function wp_cache_delete(...$args){}
    define('ARRAY_A','ARRAY_A');
    function wp_generate_uuid4(){return uniqid('fixture-');}
    function delete_user_meta($u,$k,$v){if(get_user_meta($u,$k)!==$v)return false;unset($GLOBALS['meta'][$u][$k]);return true;}
    $meta=[];$writeFailure=false;
    function get_user_meta($u,$k,$single=true){return $GLOBALS['meta'][$u][$k]??'';}
    function update_user_meta($u,$k,$v){if($GLOBALS['writeFailure'])return false;$GLOBALS['meta'][$u][$k]=$v;return true;}
    function espaciosutil_pmpro_get_trial_config($id){return in_array($id,[11,12,13],true)?['delay_days'=>7]:null;}
    class FakeDatabase {
        public $pmpro_membership_orders='wp_pmpro_membership_orders';public $last_error='';public $pending=null;
        function prepare($sql,...$args){return $sql;}
        function get_results($sql,$format){return $this->pending===null?[]:[['id'=>1,'gateway_environment'=>$this->pending,'status'=>'review']];}
        function get_var($sql){return 1;}
    }
    $wpdb=new FakeDatabase();
}
namespace EspacioSutil\Mobile {
    require __DIR__.'/../../site/web/app/mu-plugins/cde-mobile/membership.php';
    require __DIR__.'/../../site/web/app/mu-plugins/cde-mobile/stripe-membership.php';
    $checks=0;
    function expect($condition,$label){$GLOBALS['checks']++;if(!$condition)throw new \RuntimeException($label);}
    $p=['level_id'=>11,'billing_period'=>'P1M','trial_offer_id'=>'prueba-7-dias'];
    expect(SharedTrial::offer(1,$p)['eligible'],'new account');
    $GLOBALS['meta'][1]['espaciosutil_pmpro_trial_used']=1;
    expect(SharedTrial::offer(1,$p)['offer_id']==='','web trial already used');
    expect(!SharedTrial::offer(2,$p,true)['eligible'],'plan change is never a new trial');
    expect(SharedTrial::offer(2,['level_id'=>11])===null,'missing config fails closed');
    $intent=SharedTrial::reserve(2,'google','month','monthly','prueba-7-dias');
    expect(!empty($intent['intent_id']),'reserve first choice');
    expect(!SharedTrial::used(2),'intent does not consume trial');
    expect(is_wp_error(SharedTrial::reserve(2,'google','month','monthly','prueba-7-dias')),'same choice cannot race');
    expect(is_wp_error(SharedTrial::reserve(2,'google','year','yearly','prueba-7-dias')),'different plan cannot race');
    expect(is_wp_error(SharedTrial::reserve(2,'web','11','','')),'web cannot race app');
    expect(SharedTrial::consume(2,'purchase-hash')===true,'verified purchase consumes');
    expect(SharedTrial::used(2),'web sees native trial used');
    expect(SharedTrial::consume(2,'purchase-hash')===true,'restore is idempotent');
    expect(is_wp_error(SharedTrial::consume(2,'another-purchase')),'second reference cannot consume');
    expect(is_wp_error(SharedTrial::consume(1,'native-after-web')),'web trial excludes native trial');
    expect(is_array(SharedTrial::reserve(3,'web','11','','')),'reserve web first');
    expect(is_wp_error(SharedTrial::reserve(3,'google','month','monthly','prueba-7-dias')),'app cannot race web');
    expect(is_wp_error(SharedTrial::consume(3,'late-native')),'late native receipt cannot override web reservation');
    $GLOBALS['wpdb']->pending='live';
    expect(!SharedTrial::pendingWebOrder(4),'sandbox excludes live');
    $GLOBALS['wpdb']->pending='sandbox';
    expect(is_wp_error(SharedTrial::consume(4,'native')),'pending web token blocks trial even without recent reservation');
    $GLOBALS['wpdb']->pending=null;$GLOBALS['writeFailure']=true;
    expect(is_wp_error(SharedTrial::reserve(5,'google','month','monthly','prueba-7-dias')),'reservation write failure');
    try {SharedTrial::consume(6,'hash');throw new \LogicException('write failure not detected');}catch(\RuntimeException $e){expect(!SharedTrial::used(6),'failed persistence cannot claim trial');}
    $GLOBALS['writeFailure']=false;
    foreach([['offer_id'=>'other','trial_used'=>true,'status'=>'active'],['offer_id'=>'','trial_used'=>true,'status'=>'active'],['offer_id'=>'prueba-7-dias','trial_used'=>true,'status'=>'pending']] as $bad)expect(!SharedTrial::validSnapshot($bad,$p),'reject invalid snapshot');
    expect(SharedTrial::validSnapshot(['offer_id'=>'prueba-7-dias','trial_used'=>true,'status'=>'active'],$p),'verified trial snapshot');
    $cancel=['reason'=>'not_started','intent_id'=>$intent['intent_id']];
    expect(is_wp_error(SharedTrial::cancel(1,$cancel)),'cannot release another account');
    expect(is_wp_error(SharedTrial::cancel(2,['reason'=>'unknown']+$cancel)),'ambiguous reason');
    expect(SharedTrial::cancel(2,$cancel)['released'],'cancel own reservation');
    $next=SharedTrial::reserve(2,'google','year','yearly','');
    expect(is_wp_error(SharedTrial::cancel(2,$cancel)),'delayed cancellation keeps new reservation');
    $purchase=['provider'=>'google','product_id'=>'year','status'=>'active'];
    SharedTrial::settle(2,$purchase,'unrelated',false);
    expect(SharedTrial::reservation(2)===$next,'historical restore keeps current reservation');
    SharedTrial::settle(2,['status'=>'pending']+$purchase,'pending',true);
    expect(is_wp_error(SharedTrial::cancel(2,['reason'=>'user_cancelled','intent_id'=>$next['intent_id']])),'pending payment protected');
    expect(is_wp_error(SharedTrial::cancel(2,['reason'=>'payment_declined','intent_id'=>$next['intent_id']])),'decline cannot clear pending payment');
    expect(is_wp_error(SharedTrial::cancel(2,['reason'=>'billing_unavailable','intent_id'=>$next['intent_id']])),'billing error cannot clear pending payment');
    foreach (['apple','web','google'] as $index=>$provider) {
        $uid=81+$index;
        $reserved=SharedTrial::reserve($uid,$provider,'month','monthly','',$provider==='google'?'previous':'');
        expect(is_wp_error(SharedTrial::cancel($uid,['reason'=>'payment_declined','intent_id'=>$reserved['intent_id']]))
            && SharedTrial::reservation($uid)===$reserved,'decline excludes other stores and plan changes');
        expect(is_wp_error(SharedTrial::cancel($uid,['reason'=>'billing_unavailable','intent_id'=>$reserved['intent_id']]))
            && SharedTrial::reservation($uid)===$reserved,'billing error excludes other stores and plan changes');
    }
    $initial=SharedTrial::reserve(84,'google','month','monthly','prueba-7-dias');
    $decline=['reason'=>'payment_declined','intent_id'=>$initial['intent_id']];
    expect(is_wp_error(SharedTrial::cancel(1,$decline)),'decline cannot release another account');
    expect(SharedTrial::cancel(84,$decline)['released']&&!SharedTrial::used(84),'decline keeps unused trial');
    $retry=SharedTrial::reserve(84,'google','month','monthly','prueba-7-dias');
    expect(is_wp_error(SharedTrial::cancel(84,$decline))&&SharedTrial::reservation(84)===$retry,'late decline cannot clear new intent');
    $unavailable=['reason'=>'billing_unavailable','intent_id'=>$retry['intent_id']];
    expect(is_wp_error(SharedTrial::cancel(1,$unavailable)),'billing error cannot release another account');
    expect(SharedTrial::cancel(84,$unavailable)['released']&&!SharedTrial::used(84),'billing error keeps unused trial');
    SharedTrial::settle(2,$purchase,'pending',false);
    expect(SharedTrial::reservation(2)===null,'confirmed payment releases reservation');
    // Google first returns the current product under the replacement token.
    $previous=Membership::referenceHash('google','old');
    $change=SharedTrial::reserve(7,'google','year','yearly','',$previous);
    $current=['provider'=>'google','product_id'=>'semester','base_plan_id'=>'semester','status'=>'active',
        'auto_renew'=>false,'linked_reference'=>'old','expires_at'=>time()+300];
    $target=['product_id'=>'year','base_plan_id'=>'yearly','auto_renew'=>true]+$current;
    SharedTrial::settle(7,['linked_reference'=>'other']+$current,'foreign',true,'semester');
    SharedTrial::settle(7,$current,'foreign',true,'month');
    expect(SharedTrial::reservation(7)===$change,'unrelated purchase cannot bind');
    SharedTrial::settle(7,$current,'replacement',true,'semester');
    expect((SharedTrial::reservation(7)['pending_hash']??null)==='replacement','deferred purchase bound before activation');
    $bound=SharedTrial::reservation(7);
    $active=['id'=>'active-id','reference_hash'=>'replacement','state'=>'active']+$current;
    $catalog=[['provider'=>'google','product_id'=>'year','base_plan_id'=>'yearly']];
    $now=time();
    expect(Membership::scheduledChange($bound,[$active],$catalog,$now)===
        ['subscription_id'=>'active-id','product_id'=>'year'],'only public change details on linked purchase');
    foreach ([null,$change,['awaiting_link'=>true]+$bound,['pending_hash'=>'unrelated']+$bound,
        ['previous_hash'=>'replacement']+$bound,['offer_id'=>'trial']+$bound,['expires'=>$now]+$bound,
        ['base_plan_id'=>'other']+$bound,['provider'=>'apple']+$bound] as $invalid) {
        expect(Membership::scheduledChange($invalid,[$active],$catalog,$now)===null,'unconfirmed change is not scheduled');
    }
    foreach ([[],[$active,$active],[['state'=>'pending']+$active],[['auto_renew'=>true]+$active],
        [['expires_at'=>$now]+$active],[['product_id'=>'year']+$active],[['provider'=>'apple']+$active]] as $rows) {
        expect(Membership::scheduledChange($bound,$rows,$catalog,$now)===null,'ambiguous or finished change');
    }
    expect(Membership::scheduledChange($bound,[$active],[],$now)===null,'missing target catalog');
    SharedTrial::settle(7,$target,'other',true);
    SharedTrial::settle(7,['base_plan_id'=>'other']+$target,'replacement',false);
    SharedTrial::settle(7,['linked_reference'=>'wrong']+$target,'replacement',false);
    expect(SharedTrial::reservation(7)!==null,'unrelated token, plan or link cannot finish change');
    SharedTrial::settle(7,['linked_reference'=>null]+$target,'replacement',false);
    expect(SharedTrial::reservation(7)===null,'verified transition on previously bound token');
    SharedTrial::reserve(7,'google','month','monthly','',Membership::referenceHash('google','replacement'));
    SharedTrial::settle(7,$target,'replacement',false);
    expect(SharedTrial::reservation(7)!==null,'late restore cannot release next change');
    // Already persisted before the fix. Only an exact verified link can recover it.
    SharedTrial::reserve(8,'google','year','yearly','',$previous);
    SharedTrial::settle(8,['linked_reference'=>null]+$target,'legacy',false,'semester');
    SharedTrial::settle(8,$target,'legacy',false);
    expect(SharedTrial::reservation(8)!==null,'no retroactive match by product alone');
    SharedTrial::settle(8,$target,'legacy',false,'semester');
    expect(SharedTrial::reservation(8)===null,'linked target releases legacy change');
    SharedTrial::reserve(9,'google','year','yearly','',$previous);
    SharedTrial::settle(9,$target,'new',true,'semester');
    expect(SharedTrial::reservation(9)===null,'first notification after transition also settles');
    $origin=['provider'=>'google','reference_hash'=>$previous,'product_id'=>'semester','state'=>'active',
        'expires_at'=>$current['expires_at'],'account_token'=>'owner','environment'=>'sandbox'];
    $continued=$current+['account_token'=>'owner','environment'=>'sandbox'];
    SharedTrial::reserve(31,'google','year','yearly','',$previous);
    expect(SharedTrial::consume(31,$previous)===true,'original trial');
    foreach ([['auto_renew'=>true],['expires_at'=>$origin['expires_at']+1],['product_id'=>'year'],
        ['environment'=>'production'],['account_token'=>'other'],['status'=>'hold']] as $invalid) {
        expect(is_wp_error(SharedTrial::consume(31,'replacement',$invalid+$continued,$origin)),'cannot transfer trial with different '.key($invalid));
    }
    expect(SharedTrial::consume(31,'replacement',$continued,$origin)===true,'same plan and period continue on authorized token');
    expect(is_wp_error(SharedTrial::consume(31,$previous)),'cannot reuse replaced trial');
    $expired=['state'=>'expired','expires_at'=>time()-1,'account_token'=>'owner','environment'=>'sandbox'];
    $paid=['provider'=>'apple','account_token'=>'owner','environment'=>'sandbox','product_id'=>'year',
        'offer_id'=>'','status'=>'active','expires_at'=>time()+60];
    SharedTrial::reserve(32,'apple','year','','');
    foreach ([['status'=>'expired'],['expires_at'=>time()-1],['account_token'=>'other'],['environment'=>'production'],
        ['product_id'=>'month'],['offer_id'=>'prueba-7-dias']] as $invalid) {
        SharedTrial::settle(32,$invalid+$paid,'original',false,null,$expired);
        expect(SharedTrial::reservation(32)!==null,'Apple cannot settle on '.key($invalid));
    }
    SharedTrial::settle(32,$paid,'original',false,null,$expired);
    expect(SharedTrial::reservation(32)===null,'Apple paid reactivation after expiry');
    $historical=['offer_id'=>'prueba-7-dias','trial_used'=>true,'current_offer_id'=>'']+$paid;
    $reserved=SharedTrial::reserve(34,'apple','year','','');
    expect(SharedTrial::consume(34,'original')===true,'original trial recorded');
    foreach ([['current_offer_id'=>'prueba-7-dias'],['current_offer_id'=>null],['current_offer_id'=>false],
        ['account_token'=>'other'],['product_id'=>'month'],['status'=>'hold'],['status'=>'expired']] as $invalid) {
        SharedTrial::settle(34,$invalid+$historical,'original',false,null,$expired);
        expect(SharedTrial::reservation(34)===$reserved,'historical trial rejects '.key($invalid));
    }
    SharedTrial::settle(34,$historical,'original',false,null,['state'=>'active']+$expired);
    expect(SharedTrial::reservation(34)===$reserved,'old active restore never closes a newer request');
    SharedTrial::settle(34,$historical,'original',false,null,$expired);
    expect(SharedTrial::reservation(34)===null && SharedTrial::used(34),'paid Apple rejoin after previous free trial');
    $pending=['status'=>'pending','linked_reference'=>null]+$target;
    $held=SharedTrial::reserve(33,'google','year','yearly','',$previous);
    SharedTrial::settle(33,$pending,'in-progress',true);
    expect(!empty(SharedTrial::reservation(33)['awaiting_link']),'pending change is not a verified replacement');
    expect(is_wp_error(SharedTrial::cancel(33,['reason'=>'user_cancelled','intent_id'=>$held['intent_id']])),'pending change cannot be released by client');
    SharedTrial::settle(33,['linked_reference'=>null]+$target,'in-progress',false,null,['state'=>'pending']);
    SharedTrial::settle(33,['linked_reference'=>'wrong']+$target,'in-progress',false,null,['state'=>'pending']);
    SharedTrial::settle(33,['status'=>'expired']+$pending,'other',false,null,['state'=>'pending']);
    expect(!empty(SharedTrial::reservation(33)['awaiting_link']),'missing or unrelated link does not confirm change');
    SharedTrial::settle(33,$current,'in-progress',false,'semester',['state'=>'pending']);
    expect(empty(SharedTrial::reservation(33)['awaiting_link']) && !empty(SharedTrial::reservation(33)['pending_hash']),'verified bridge binds after pending payment');
    SharedTrial::settle(33,['linked_reference'=>null]+$target,'in-progress',false);
    expect(SharedTrial::reservation(33)===null,'confirmed target after verified bridge');
    SharedTrial::reserve(10,'google','year','yearly','',$previous);
    $later=time()+90*86400;
    SharedTrial::settle(10,['expires_at'=>$later]+$current,'deferred',true,'semester');
    expect(SharedTrial::reservation(10)['expires']===$later+300,'verified replacement survives a long billing period');
    SharedTrial::settle(10,$target,'deferred',false,'semester');
    expect(SharedTrial::reservation(10)===null,'long replacement releases on verified target');
    $GLOBALS['meta'][3]['cde_purchase_intent']['expires']=time()-1;
    expect(SharedTrial::reservation(3)===null,'abandoned checkout expires');
    foreach(['active','grace','hold','pending','paused','unknown'] as $state)expect(Membership::blocksPurchase(['state'=>$state,'expires_at'=>1]),'protect '.$state);
    foreach(['cancelled','revoked','replaced','expired'] as $state)expect(!Membership::blocksPurchase(['state'=>$state,'expires_at'=>1]),'allow after '.$state);
    echo "shared-trial: $checks checks passed (synthetic)\n";
}
