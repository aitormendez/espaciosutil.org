<?php
// Run only with wp eval-file in an isolated CLI process. No store or mail transport.
use EspacioSutil\Mobile\Access;
use EspacioSutil\Mobile\Membership;
use EspacioSutil\Mobile\SharedTrial;
use EspacioSutil\Mobile\Schema;

if (!defined('WP_CLI') || !WP_CLI || WP_ENV !== 'staging' || parse_url(home_url(), PHP_URL_HOST) !== 'stage.espaciosutil.org'
    || Membership::environment() !== 'sandbox' || !Membership::ready() || !method_exists(Membership::class,'synchronizing')) {
    throw new RuntimeException('Solo en staging con la corrección activa.');
}
global $wpdb;
function checkSwitchCde($ok, $label) {
    if (!$ok) throw new RuntimeException('Fallo en ' . $label);
    echo "OK $label\n";
}
add_filter('pre_http_request', static fn()=>new WP_Error('disabled','Ensayo sin red'), PHP_INT_MAX);
add_filter('pre_wp_mail','__return_false',PHP_INT_MAX);
wp_suspend_cache_addition(true);
$table = Schema::table('subscriptions');
$orders = $wpdb->prefix.'pmpro_membership_orders';
$levels = $wpdb->prefix.'pmpro_memberships_users';
$contracts = $wpdb->prefix.'pmpro_subscriptions';
$user = random_int(87100000,87999999);
if ($wpdb->get_var($wpdb->prepare("SELECT ID FROM $wpdb->users WHERE ID=%d", $user)) || $wpdb->last_error) {
    throw new RuntimeException('Cuenta no aislada');
}
foreach ([$wpdb->users,$wpdb->usermeta,$table,$levels,$contracts,$orders] as $t) {
    $ddl = $wpdb->get_row("SHOW CREATE TABLE $t", ARRAY_N)[1] ?? '';
    if (!str_starts_with($ddl,'CREATE TABLE '.chr(96).$t.chr(96).' ')
        || $wpdb->query('CREATE TEMPORARY TABLE '.substr($ddl,strlen('CREATE TABLE ')))===false
        || $wpdb->get_var("SELECT COUNT(*) FROM $t")!=='0') throw new RuntimeException('Aislamiento');
}
$address='cde-'.bin2hex(random_bytes(6)).'@example.invalid';
checkSwitchCde($wpdb->insert($wpdb->users,['ID'=>$user,'user_login'=>'cde-test-'.$user,'user_email'=>$address,'user_registered'=>gmdate('Y-m-d H:i:s')])===1,'cuenta temporal');
update_user_meta($user,'cde_rehearsal_address',$address);
$token = Membership::accountToken($user);
update_user_meta($user,'espaciosutil_pmpro_trial_used',1);
$catalog = Membership::config()['google']['products'];
$old='synthetic-'.wp_generate_uuid4();
$new='synthetic-'.wp_generate_uuid4();
$base=['provider'=>'google','environment'=>'sandbox','account_token'=>$token,'product_id'=>'cde_semestral',
    'base_plan_id'=>$catalog['cde_semestral']['base_plan_id'],'offer_id'=>'','trial_used'=>false,
    'reference'=>$old,'status'=>'active','expires_at'=>time()+120,'auto_renew'=>true,'checked_at'=>time()];
$save=static function($data) use ($catalog,$user,$token){
    if (!Membership::validate($data,'google',$token,$catalog)) throw new RuntimeException('Datos de prueba incorrectos');
    return Membership::persist($user,$data);
};
$year=['product_id'=>'cde_anual','base_plan_id'=>$catalog['cde_anual']['base_plan_id'],'reference'=>$new,
    'linked_reference'=>$old,'expires_at'=>time()+1800]+$base;
checkSwitchCde(!is_wp_error($save($base)) && pmpro_hasMembershipLevel(12,$user),'semestral vigente');
$intent=SharedTrial::reserve($user,'google','cde_anual',$year['base_plan_id'],'',Membership::referenceHash('google',$old));
checkSwitchCde(is_array($intent),'cambio reservado');
$origin=['reference'=>$new,'linked_reference'=>$old,'auto_renew'=>false,'expires_at'=>time()+2]+$base;
checkSwitchCde(!is_wp_error($save($origin)) && !is_wp_error($save($origin)),'aviso inicial duplicado');
$first=Membership::read($user);
checkSwitchCde(!is_wp_error($first) && $first['access'] && $first['purchase_in_progress'] && !$first['purchase_available']
    && pmpro_hasMembershipLevel(12,$user) && !pmpro_hasMembershipLevel(13,$user),'solo semestre vigente antes del cambio');
checkSwitchCde($first['scheduled_change']===['subscription_id'=>$first['subscriptions'][0]['id'],'product_id'=>'cde_anual'],
    'destino anual vinculado al semestre vigente');
while(time()<$origin['expires_at'])usleep(50000);
$start=microtime(true);
$sent=false;
// Deliver a synthetic, already verified snapshot on the same connection as the
// temporary tables. The account lock must be free while the reader is waiting.
$deliver=function($sql)use(&$sent,$table,$start,$save,$year,$user,$wpdb) {
    if (!$sent && str_contains($sql,"SELECT * FROM $table WHERE user_id=") && microtime(true)-$start>=9) {
        $sent=true;
        checkSwitchCde((int)$wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)','cde-mobile-user-'.$user))===1,'aviso puede adquirir el bloqueo');
        checkSwitchCde(!is_wp_error($save($year)),'confirmación diferida');
    }
    return $sql;
};
add_filter('query',$deliver);
$after=Membership::read($user);
remove_filter('query',$deliver);
echo 'Tiempo de espera '.round(microtime(true)-$start,2)." s\n";
checkSwitchCde($sent && !is_wp_error($after) && $after['access'] && !$after['purchase_in_progress'] && !$after['review_required']
    && !$after['purchase_available'] && SharedTrial::reservation($user)===null,'acceso tras nueve segundos y reserva cerrada');
checkSwitchCde(!empty($after['change_subscription_id']),'se puede gestionar de nuevo el plan activo');
checkSwitchCde(array_key_exists('scheduled_change',$after) && $after['scheduled_change']===null,'previsión retirada al activar el anual');
checkSwitchCde(!is_wp_error($save($year)) && is_wp_error($save($origin)),'duplicado anual y aviso semestral tardío');
checkSwitchCde(pmpro_hasMembershipLevel(13,$user) && !pmpro_hasMembershipLevel([11,12],$user) && Access::member($user)===true
    && count(array_filter(Membership::rows($user),static fn($r)=>Membership::grants($r,time())))===1,'solo nivel anual');
checkSwitchCde(SharedTrial::used($user) && $wpdb->get_var("SELECT COUNT(*) FROM $orders")==='0'
    && $wpdb->get_var("SELECT COUNT(*) FROM $levels")==='0' && $wpdb->get_var("SELECT COUNT(*) FROM $contracts")==='0','sin segunda prueba ni altas web');
$lesson=$wpdb->get_var("SELECT p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id=p.ID WHERE p.post_type='cde' AND p.post_status='publish' AND p.post_password='' AND m.meta_key='active_lesson' AND m.meta_value='1' ORDER BY p.ID LIMIT 1");
checkSwitchCde($lesson && Access::lesson((int)$lesson,$user)===true,'acceso a lección protegida');
$wpdb->query("DELETE FROM $table WHERE user_id=$user");
checkSwitchCde(!is_wp_error($save($base)),'segundo ensayo');
SharedTrial::reserve($user,'google','cde_anual',$year['base_plan_id'],'',Membership::referenceHash('google',$old));
$origin['expires_at']=time()+60;
checkSwitchCde(!is_wp_error($save($origin)),'sustitución verificada');
$wpdb->update($table,['expires_at'=>time()-13],['reference_hash'=>Membership::referenceHash('google',$new)]);
$pending=Membership::read($user);
checkSwitchCde(is_wp_error($pending) && $pending->get_error_code()==='plan_change_sync' && $pending->get_error_data()['status']===503
    && !pmpro_hasMembershipLevel([11,12,13],$user),'sin aviso no concede acceso y se puede reintentar');
$blocked=Access::lesson((int)$lesson,$user);
checkSwitchCde(is_wp_error($blocked) && $blocked->get_error_code()==='plan_change_sync','lección bloqueada hasta verificar el destino');
checkSwitchCde(!is_wp_error($save($year)) && Access::member($user)===true && !SharedTrial::reservation($user),'recuperación tras retraso');
// Simulate the original residual reservation on a verified, already active year.
update_user_meta($user,'cde_purchase_intent',$intent);
checkSwitchCde(!is_wp_error($save(['linked_reference'=>null]+$year)) && SharedTrial::reservation($user)===$intent,
    'el plan por sí solo no borra una reserva anterior');
checkSwitchCde(!is_wp_error($save($year)) && SharedTrial::reservation($user)===null,
    'reconciliación de la reserva anterior con origen confirmado');
$monthlyRef='synthetic-'.wp_generate_uuid4();
$monthly=['product_id'=>'cde_mensual','base_plan_id'=>$catalog['cde_mensual']['base_plan_id'],
    'reference'=>$monthlyRef,'linked_reference'=>$new,'expires_at'=>time()+2100]+$base;
SharedTrial::reserve($user,'google','cde_mensual',$monthly['base_plan_id'],'',Membership::referenceHash('google',$new));
$requested=Membership::read($user);
checkSwitchCde($requested['purchase_in_progress'] && $requested['scheduled_change']===null,'una reserva sola no anuncia el mensual');
$remaining=['reference'=>$monthlyRef,'linked_reference'=>$new,'auto_renew'=>false]+$year;
checkSwitchCde(!is_wp_error($save($remaining)),'anual sin renovación vinculado al mensual');
$scheduled=Membership::read($user);
checkSwitchCde($scheduled['scheduled_change']===['subscription_id'=>$scheduled['subscriptions'][0]['id'],'product_id'=>'cde_mensual']
    && $scheduled['access'] && $scheduled['subscriptions'][0]['product_id']==='cde_anual'
    && !pmpro_hasMembershipLevel(11,$user) && pmpro_hasMembershipLevel(13,$user),'el destino mensual todavía no concede acceso');
checkSwitchCde(!is_wp_error($save($monthly)),'confirmación del mensual');
$final=Membership::read($user);
checkSwitchCde($final['scheduled_change']===null && !$final['purchase_in_progress'] && $final['access']
    && !pmpro_hasMembershipLevel(13,$user) && pmpro_hasMembershipLevel(11,$user) && SharedTrial::used($user),
    'solo mensual activo y sin otra prueba');
clean_user_cache($user);
foreach ([$wpdb->users,$wpdb->usermeta,$table,$levels,$contracts,$orders] as $t) {
    if ($wpdb->query("DROP TEMPORARY TABLE $t")===false) throw new RuntimeException('Retirada temporal');
}
checkSwitchCde($wpdb->get_var("SELECT COUNT(*) FROM $wpdb->users WHERE ID=$user")==='0' && $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE user_id=$user")==='0','sin cuentas ni suscripciones residuales');
