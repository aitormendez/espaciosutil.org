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
    SharedTrial::settle(2,$purchase,'pending',false);
    expect(SharedTrial::reservation(2)===null,'confirmed payment releases reservation');
    $GLOBALS['meta'][3]['cde_purchase_intent']['expires']=time()-1;
    expect(SharedTrial::reservation(3)===null,'abandoned checkout expires');
    foreach(['active','grace','hold','pending','paused','unknown'] as $state)expect(Membership::blocksPurchase(['state'=>$state,'expires_at'=>1]),'protect '.$state);
    foreach(['cancelled','revoked','replaced','expired'] as $state)expect(!Membership::blocksPurchase(['state'=>$state,'expires_at'=>1]),'allow after '.$state);
    echo "shared-trial: $checks checks passed (synthetic)\n";
}
