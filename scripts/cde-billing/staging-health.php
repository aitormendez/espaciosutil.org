<?php
// Read-only staging signal. No receipt lookups, user identifiers, mail or scheduled jobs.
use EspacioSutil\Mobile\{Membership,Schema};
if (!defined('WP_CLI') || !WP_CLI || WP_ENV !== 'staging' || gethostname() !== 'espacio-sutil-staging'
    || parse_url(home_url(), PHP_URL_HOST) !== 'stage.espaciosutil.org' || Membership::environment() !== 'sandbox') {
    throw new RuntimeException('Solo staging CLI');
}
global $wpdb;
$table=Schema::table('subscriptions');
$now=time();
$nextRun=wp_next_scheduled('cde_mobile_reconcile_memberships');
$health=['scheduler_late'=>!$nextRun || $nextRun<$now-300,'outdated'=>0,'overlap'=>0,'past_end'=>0,
    'review'=>0,'pending'=>0,'wrong_environment'=>0];
$rows=$wpdb->get_results("SELECT user_id,state,expires_at,checked_at,environment FROM $table WHERE user_id>0",ARRAY_A);
if ($wpdb->last_error || !is_array($rows)) throw new RuntimeException('Consulta de suscripciones fallida');
$count=[];
foreach ($rows as $item) {
    if ($item['environment']!=='sandbox') {
        $health['wrong_environment']++;
        continue;
    }
    if (in_array($item['state'],['replaced','revoked','expired'],true)) continue;
    $end=(int)$item['expires_at'];
    if ($item['state']==='cancelled' && $end<=$now) continue;
    if ((int)$item['checked_at']<$now-900) $health['outdated']++;
    if ($item['state']==='pending') $health['pending']++;
    if (in_array($item['state'],['active','grace'],true) && $end<=$now-300) $health['past_end']++;
    if (Membership::grants($item,$now)) {
        $key=$item['user_id'];
        $count[$key]=($count[$key]??0)+1;
    }
}
$health['overlap']=count(array_filter($count,static fn($n)=>$n>1));
$reviews=$wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM $wpdb->usermeta WHERE meta_key='cde_billing_review' AND meta_value NOT IN ('','a:0:{}')");
if ($wpdb->last_error || !is_numeric($reviews)) throw new RuntimeException('Consulta de incidencias fallida');
$health['review']=(int)$reviews;
$alert=(bool)array_filter(array_diff_key($health,['pending'=>true]));
$report=['utc'=>gmdate('c',$now),'alert'=>$alert]+$health;
if (defined('CDE_MATRIX_HEALTH') && CDE_MATRIX_HEALTH) return $report;
echo wp_json_encode($report)."\n";
if ($alert) exit(2);
