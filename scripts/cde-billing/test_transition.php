<?php
// Local, deterministic exercise of the access filter. No network or WordPress writes.
namespace {
    define('WP_ENV','staging');
    define('ARRAY_A','ARRAY_A');
    class WP_Error {
        function __construct(public $code,public $message,public $data) {}
        function get_error_code(){return $this->code;}
        function get_error_data(){return $this->data;}
    }
    function is_wp_error($v){return $v instanceof WP_Error;}
    function add_filter(...$args){} function add_action(...$args){} function wp_cache_delete(...$args){}
    function get_option($key){return '1';}
    function get_user_meta($user,$key,$single){return $key==='cde_purchase_intent' ? ($GLOBALS['reservation']??'') : '';}
    function pmpro_getLevel($id){return (object)['id'=>$id];}
    function pmpro_has_membership_access(){}
    function pmpro_hasMembershipLevel($ids,$user){
        return (bool)array_intersect($ids,array_column(\EspacioSutil\Mobile\Membership::levels([], $user),'id'));
    }
    $wpdb=new class {
        public $last_error='';
        public $locked=0;
        function prepare($sql,...$params){return $sql;}
        function get_var($sql){
            if(str_contains($sql,'GET_LOCK'))$this->locked++;
            if(str_contains($sql,'RELEASE_LOCK'))$this->locked--;
            return 1;
        }
        function get_results($sql,$format){return [$GLOBALS['row']];}
    };
}
namespace EspacioSutil\Mobile {
    class Schema {static function table($name){return $name;}}
    function time(){return (int)$GLOBALS['clock'];}
    function microtime($asFloat){return $GLOBALS['clock'];}
    function usleep($duration){
        global $wpdb,$clock,$arrival,$row,$reservation;
        if($wpdb->locked) throw new \RuntimeException('Notification blocked');
        $clock+=$duration/1000000;
        if($clock >= $arrival){
            $row=array_replace($row,['level_id'=>13,'product_id'=>'year','expires_at'=>5000,'auto_renew'=>1]);
            $reservation=null;
        }
    }
    require __DIR__.'/../../site/web/app/mu-plugins/cde-mobile/membership.php';
    require __DIR__.'/../../site/web/app/mu-plugins/cde-mobile/access.php';
    function check($ok,$label){if(!$ok)throw new \RuntimeException($label);}
    $base=['provider'=>'google','reference_hash'=>'next','product_id'=>'semester','level_id'=>12,
        'auto_renew'=>0,'checked_at'=>980,'expires_at'=>1000,'state'=>'active'];
    $binding=['provider'=>'google','product_id'=>'year','previous_hash'=>'old','pending_hash'=>'next','expires'=>4000];
    $clock=999;$arrival=1009;$row=$base;$reservation=$binding;
    check(pmpro_hasMembershipLevel([12],7)&&$clock===999,'before expiry');
    $clock=1000;
    check(Access::member(7)===true && $clock===1009.0 && pmpro_hasMembershipLevel([13],7)
        && !pmpro_hasMembershipLevel([12],7),'delayed notice');
    $clock=1000;$row=$base;$reservation=$binding;$arrival=INF;
    $error=Membership::locked('user:7',fn()=>Access::member(7));
    check($error->get_error_code()==='plan_change_sync'&&$clock===1000,'no sleep while locked');
    $error=Access::member(7);
    check($error->get_error_data()['status']===503&&$clock===1012.0,'bounded retry without access');
    $clock=1300;
    check(Access::member(7)->get_error_data()['status']===403,'no unverified extension');
    foreach([['provider'=>'apple'],['state'=>'expired'],['state'=>'revoked'],['state'=>'hold'],
        ['reference_hash'=>'other'],['product_id'=>'year']] as $override){
        $clock=1000;$row=$override+$base;
        check(Access::member(7)->get_error_data()['status']===403&&$clock===1000,'no unrelated wait');
    }
    $row=$base;unset($reservation['pending_hash']);
    check(Access::member(7)->get_error_data()['status']===403&&$clock===1000,'reservation alone');
    $reservation=null;
    foreach(['google','apple'] as $provider){
        $renewal=['provider'=>$provider,'auto_renew'=>'1']+$base;
        $row=$renewal;
        foreach([1000,1029,1299] as $at){
            $clock=$at;
            $error=Access::member(7);
            check(is_wp_error($error) && $error->get_error_code()==='renewal_sync'
                && $error->get_error_data()['status']===503 && $clock===$at,'renewal still processing');
            check(!Membership::grants($row,$clock) && Membership::blocksPurchase($row),'neither access nor duplicate');
        }
        $clock=1300;
        check(Access::member(7)->get_error_data()['status']===403,'bounded renewal wait');
        $clock=1029;
        foreach(['expired','revoked','cancelled','hold','grace','paused','pending','replaced'] as $state){
            $row=['state'=>$state]+$renewal;
            check(Access::member(7)->get_error_data()['status']===403,$state.' does not start a wait');
        }
        $row=['expires_at'=>1500]+$renewal;
        check(Access::member(7)===true && !Membership::synchronizing(7),'renewal verified');
    }
    echo "transition: synthetic checks passed\n";
}
