<?php
// The command loads the candidate in a private CLI process. No real credentials or receipts.
use EspacioSutil\Mobile\{Access,Membership,SharedTrial,StripeMembership,Schema};
if (!defined('WP_CLI') || !WP_CLI || WP_ENV !== 'staging' || gethostname() !== 'espacio-sutil-staging'
    || parse_url(home_url(), PHP_URL_HOST) !== 'stage.espaciosutil.org' || Membership::environment() !== 'sandbox'
    || getenv('CDE_BILLING_PYTHON') !== '/usr/bin/false' || getenv('CDE_BILLING_VERIFIER') !== '/usr/bin/false'
    || !getenv('CDE_MU_TEST') || !str_starts_with((new ReflectionClass(Membership::class))->getFileName(),getenv('CDE_MU_TEST').'/')) {
    throw new RuntimeException('Este ensayo solo admite la copia privada de staging.');
}
global $wpdb,$checks,$failures,$next,$config,$levels,$lesson;
$checks=0;
$failures=[];
function expectMatrix(bool $ok,string $label): void {
    global $checks,$failures;
    $checks++;
    if (!$ok) {
        $failures[]=$label;
        echo "FAIL $label\n";
    }
}
function requireMatrix(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
add_filter('pre_http_request',static fn()=>new WP_Error('disabled','Ensayo sin red'),PHP_INT_MAX);
add_filter('pre_wp_mail','__return_false',PHP_INT_MAX);
wp_suspend_cache_addition(true);
$table=Schema::table('subscriptions');
$levels=$wpdb->prefix.'pmpro_memberships_users';
$orders=$wpdb->prefix.'pmpro_membership_orders';
$subs=$wpdb->prefix.'pmpro_subscriptions';
$sessions=Schema::table('sessions');
$tables=[$wpdb->users,$wpdb->usermeta,$table,$levels,$orders,$subs,Schema::table('limits'),$sessions];
$start=random_int(87100000,87999000);
requireMatrix($wpdb->get_var("SELECT COUNT(*) FROM $wpdb->users WHERE ID BETWEEN $start AND ($start+500)")==='0','Rango de ensayo ocupado');
foreach ($tables as $t) {
    $ddl=$wpdb->get_row("SHOW CREATE TABLE $t",ARRAY_N)[1]??'';
    requireMatrix(str_starts_with($ddl,'CREATE TABLE '.chr(96).$t.chr(96).' ')
        && $wpdb->query('CREATE TEMPORARY TABLE '.substr($ddl,strlen('CREATE TABLE ')))!==false
        && $wpdb->get_var("SELECT COUNT(*) FROM $t")==='0','No se pudo aislar el ensayo');
}
$cfg=getenv('CDE_BILLING_CONFIG_FILE');
requireMatrix(dirname($cfg)===getenv('TMPDIR') && !file_exists($cfg),'Configuración fuera del ensayo');
$plans=['cde_mensual'=>11,'cde_semestral'=>12,'cde_anual'=>13];
$stores=['google','apple'];
$common=['enabled'=>true,'environment'=>'sandbox','rehearsal_enabled'=>true];
$fixture=getenv('TMPDIR').'/fixture';
requireMatrix(file_put_contents($fixture,'sk_test_'.bin2hex(random_bytes(16)))!==false,'No se pudo preparar la simulación');
$config=['rehearsal_registration'=>true,'stripe'=>['enabled'=>true,'environment'=>'sandbox','secret_key_file'=>$fixture],
    'google'=>$common+['package_id'=>'org.example.synthetic','service_account_file'=>$cfg],
    'apple'=>$common+['bundle_id'=>'org.example.synthetic','issuer_id'=>'fixture','key_id'=>'fixture',
        'subscription_group_id'=>'fixture','private_key_file'=>$cfg,'root_certificates'=>[$cfg]]];
foreach ($stores as $p) foreach ($plans as $product=>$level) {
    $config[$p]['products'][$product]=['level_id'=>$level,'base_plan_id'=>$p==='google'?substr($product,4):'',
        'billing_period'=>[11=>'P1M',12=>'P6M',13=>'P1Y'][$level],'trial_offer_id'=>'prueba-7-dias'];
}
requireMatrix(file_put_contents($cfg,wp_json_encode($config))!==false,'No se pudo configurar la simulación');
$lesson=(int)$wpdb->get_var("SELECT p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id=p.ID WHERE p.post_type='cde' AND p.post_status='publish' AND p.post_password='' AND m.meta_key='active_lesson' AND m.meta_value='1' ORDER BY p.ID LIMIT 1");
requireMatrix($lesson>0,'Falta lección activa');
$next=$start;
function matrixUser(): int {
    global $next,$wpdb;
    $id=++$next;
    $address='cde-'.bin2hex(random_bytes(6)).'@example.invalid';
    requireMatrix($wpdb->insert($wpdb->users,['ID'=>$id,'user_login'=>'cde-test-'.$id,'user_email'=>$address,
        'user_registered'=>gmdate('Y-m-d H:i:s')])===1,'No se pudo crear cuenta temporal');
    update_user_meta($id,'cde_rehearsal_address',$address);
    Membership::accountToken($id);
    requireMatrix(Membership::salesOpen('google',$id)&&Membership::salesOpen('apple',$id),'Catálogo sintético no disponible');
    return $id;
}
function matrixRow(int $id,string $store,string $plan='cde_mensual',bool $trial=false): array {
    global $config;
    return ['provider'=>$store,'environment'=>'sandbox','account_token'=>Membership::accountToken($id),
        'product_id'=>$plan,'base_plan_id'=>$config[$store]['products'][$plan]['base_plan_id'],
        'offer_id'=>$trial?'prueba-7-dias':'','trial_used'=>$trial,'status'=>'active','expires_at'=>time()+1800,
        'auto_renew'=>true,'reference'=>'synthetic-'.wp_generate_uuid4(),'checked_at'=>time()];
}
function matrixPersist(int $user,array $row) {
    global $config;
    requireMatrix(Membership::validate($row,$row['provider'],Membership::accountToken($user),
        $config[$row['provider']]['products']),'Estado sintético inválido');
    return Membership::persist($user,$row);
}
function matrixAccess(int $id,int $expected,string $label): array {
    global $lesson,$start,$next;
    $state=Membership::read($id);
    requireMatrix(!is_wp_error($state),'No se pudo leer '.$label);
    $active=array_values(array_filter([11,12,13],static fn($level)=>pmpro_hasMembershipLevel($level,$id)));
    expectMatrix($active===($expected?[$expected]:[]) && $state['access']===($expected>0)
        && (Access::lesson($lesson,$id)===true)===($expected>0),$label.' nivel, API y lección');
    if (getenv('CDE_MATRIX_CONTRACT')==='1') {
        requireMatrix($id>$start && $id<=$next,'Solo respuestas de cuentas sintéticas');
        $sample=$state;
        $sample['account_token']='22222222-2222-4222-8222-222222222222';
        echo 'CDE_MATRIX_STATE '.wp_json_encode($sample)."\n";
    }
    return $state;
}
function matrixIntent(string $p,string $product): array {
    global $config;
    return ['protocol'=>2,'provider'=>$p,'product_id'=>$product,
        'base_plan_id'=>$config[$p]['products'][$product]['base_plan_id'],'offer_id'=>'','app_transaction_id'=>'fixture'];
}
function matrixWeb(int $id,bool $on): void {
    global $wpdb,$levels;
    if ($on) requireMatrix($wpdb->insert($levels,['user_id'=>$id,'membership_id'=>11,'status'=>'active',
        'startdate'=>gmdate('Y-m-d H:i:s',time()-60),'enddate'=>gmdate('Y-m-d H:i:s',time()+1800)])===1,'Alta web');
    else requireMatrix($wpdb->update($levels,['status'=>'expired'],['user_id'=>$id])===1,'Baja web');
    wp_cache_delete('user_'.$id.'_levels_active','pmpro');
    wp_cache_delete('user_'.$id.'_levels_all','pmpro');
}
$directions=0;
foreach ($stores as $p) foreach ([false,true] as $trial) foreach ($plans as $from=>$level) foreach ($plans as $to=>$endLevel) {
    if ($from===$to) continue;
    $case="$p $from -> $to ".($trial?'trial':'paid');
    $id=matrixUser();
    $first=matrixRow($id,$p,$from,$trial);
    requireMatrix(!is_wp_error(matrixPersist($id,$first)),'Alta '.$case);
    $before=matrixAccess($id,$level,$case.' origen');
    $target=matrixRow($id,$p,$to,$trial && $p==='apple');
    if ($p==='google') {
        $auth=Membership::intent($id,matrixIntent($p,$to)+['subscription_id'=>$before['change_subscription_id'],'previous_reference'=>$first['reference']]);
        requireMatrix(!is_wp_error($auth) && $auth['trial_days']===0,'Permiso '.$case);
        $bridge=['reference'=>$target['reference'],'linked_reference'=>$first['reference'],'auto_renew'=>false]+$first;
        $target['linked_reference']=$first['reference'];
        if (is_wp_error(matrixPersist($id,$bridge))) {
            expectMatrix(false,$case.' continuidad del periodo anterior');
            continue;
        }
        $waiting=matrixAccess($id,$level,$case.' espera');
        expectMatrix($waiting['purchase_in_progress']&&!$waiting['purchase_available'],$case.' bloqueo');
        expectMatrix($waiting['scheduled_change']===['subscription_id'=>$waiting['subscriptions'][0]['id'],
            'product_id'=>$to],$case.' destino previsto durante la espera');
        expectMatrix(!is_wp_error(matrixPersist($id,$bridge)) && is_wp_error(matrixPersist($id,$first)),
            $case.' repetición del puente y origen sustituido');
    } else {
        $target['reference']=$first['reference'];
    }
    requireMatrix(!is_wp_error(matrixPersist($id,$target)) && !is_wp_error(matrixPersist($id,$target)),'Destino '.$case);
    $state=matrixAccess($id,$endLevel,$case.' destino');
    expectMatrix(array_key_exists('scheduled_change',$state) && $state['scheduled_change']===null,$case.' sin previsión tras el cambio');
    expectMatrix(!$state['review_required']&&!$state['purchase_in_progress']&&!$state['purchase_available']
        && SharedTrial::used($id)===$trial && count(array_filter(Membership::rows($id),fn($r)=>Membership::grants($r,time())))===1,$case.' sin duplicar');
    $directions++;
}
echo "Cambios finalizados $directions/24\n";
foreach (['rechazo','aplazado'] as $outcome) {
    $id=matrixUser();
    $first=matrixRow($id,'google','cde_mensual',true);
    matrixPersist($id,$first);
    $before=matrixAccess($id,11,'Origen de cambio pendiente');
    $auth=Membership::intent($id,matrixIntent('google','cde_anual')+['subscription_id'=>$before['change_subscription_id'],
        'previous_reference'=>$first['reference']]);
    requireMatrix(!is_wp_error($auth),'Autorización de cambio pendiente');
    $target=matrixRow($id,'google','cde_anual');
    $pending=['status'=>'pending','expires_at'=>0,'auto_renew'=>false]+$target;
    requireMatrix(!is_wp_error(matrixPersist($id,$pending)),'Pendiente sin referencia de origen');
    $state=matrixAccess($id,11,'Conserva plan mientras espera');
    expectMatrix(!empty(SharedTrial::reservation($id)['pending_hash']) && $state['purchase_in_progress'],'Cambio pendiente ligado '.$outcome);
    if ($outcome==='rechazo') {
        matrixPersist($id,['status'=>'expired']+$pending);
        $state=matrixAccess($id,11,'Conserva el plan tras rechazo');
        expectMatrix(!$state['purchase_in_progress'] && !empty($state['change_subscription_id']),'Rechazo libera el cambio sin retirar el origen');
    } else {
        $bridge=['reference'=>$target['reference'],'linked_reference'=>$first['reference'],'auto_renew'=>false]+$first;
        requireMatrix(!is_wp_error(matrixPersist($id,$bridge)),'Puente tras pendiente');
        matrixAccess($id,11,'Conserva acceso tras pendiente');
        matrixPersist($id,$target);
        $state=matrixAccess($id,13,'Anual tras pendiente');
        expectMatrix(!$state['purchase_in_progress']&&!$state['review_required'],'Cierra el cambio tras pago pendiente');
    }
}
// A2: the old annual receipt is restored after requesting a monthly replacement,
// but no new receipt or cancellation has arrived. Never infer a purchase from the intent.
foreach (['renovado','caducado'] as $outcome) {
    $id=matrixUser();
    espaciosutil_pmpro_mark_trial_used($id);
    $annual=matrixRow($id,'google','cde_anual');
    requireMatrix(!is_wp_error(matrixPersist($id,$annual)),'Anual original '.$outcome);
    $before=matrixAccess($id,13,'Anual antes de A2 '.$outcome);
    $request=matrixIntent('google','cde_mensual')+['subscription_id'=>$before['change_subscription_id'],
        'previous_reference'=>$annual['reference']];
    $auth=Membership::intent($id,$request);
    requireMatrix(!is_wp_error($auth) && $auth['trial_days']===0,'Solicitud sin segunda prueba');
    $intent=SharedTrial::reservation($id);
    requireMatrix($intent && !isset($intent['pending_hash']),'Sin recibo del cambio');
    requireMatrix(!is_wp_error(matrixPersist($id,$annual)),'Restauración del anual');
    $state=matrixAccess($id,13,'Restauración en espera '.$outcome);
    $again=Membership::intent($id,$request);
    expectMatrix($state['purchase_in_progress'] && !$state['purchase_available'] && !$state['change_subscription_id']
        && is_wp_error($again) && $again->get_error_code()==='purchase_in_progress'
        && SharedTrial::reservation($id)===$intent,'Restaurar el origen no da por hecho el cambio ni permite duplicarlo');
    $renew=$outcome==='renovado';
    $snapshot=['expires_at'=>$renew ? $annual['expires_at']+1800 : time()-1,
        'status'=>$renew ? 'active' : 'expired','auto_renew'=>$renew]+$annual;
    requireMatrix(!is_wp_error(matrixPersist($id,$snapshot)),'Fin de periodo '.$outcome);
    $state=matrixAccess($id,$renew?13:0,'Resultado anual '.$outcome);
    expectMatrix($state['purchase_in_progress'] && !$state['purchase_available'] && !$state['change_subscription_id']
        && SharedTrial::reservation($id)===$intent && count($state['subscriptions'])===1
        && $state['subscriptions'][0]['product_id']==='cde_anual','Sin alta mensual inferida '.$outcome);
    // Simulate the deadline only on the synthetic user in the temporary usermeta table.
    $intent['expires']=time()-1;
    requireMatrix((bool)update_user_meta($id,'cde_purchase_intent',$intent),'Fin simulado de la reserva');
    $state=matrixAccess($id,$renew?13:0,'Tras el plazo de reserva '.$outcome);
    expectMatrix(!$state['purchase_in_progress'] && $state['purchase_available']===!$renew
        && (bool)$state['change_subscription_id']===$renew && SharedTrial::used($id)
        && !array_filter($state['products'],fn($c)=>($c['trial']['eligible']??true)!==false),
        'El fin de la reserva no concede acceso ni una segunda prueba '.$outcome);
}
foreach (['extension','otro producto','sin reserva','renovable','otro origen'] as $variant) {
    $id=matrixUser();
    $base=matrixRow($id,'google','cde_mensual',true);
    requireMatrix(!is_wp_error(matrixPersist($id,$base)),'Origen '.$variant);
    $owner=get_user_meta($id,'cde_trial_reference',true);
    if ($variant!=='sin reserva') {
        SharedTrial::reserve($id,'google','cde_anual','anual','',$variant==='otro origen'?'unrelated':$owner);
    }
    $bridge=['reference'=>'synthetic-'.wp_generate_uuid4(),'linked_reference'=>$base['reference'],
        'auto_renew'=>$variant==='renovable','expires_at'=>$base['expires_at']+($variant==='extension'?1:0)]+$base;
    if ($variant==='otro producto') {
        $bridge['product_id']='cde_anual';
        $bridge['base_plan_id']='anual';
    }
    $bad=matrixPersist($id,$bridge);
    $state=matrixAccess($id,11,'Google '.$variant);
    expectMatrix(is_wp_error($bad) && $bad->get_error_code()==='trial_already_used'
        && get_user_meta($id,'cde_trial_reference',true)===$owner && count(Membership::rows($id))===1
        && $state['review_required'],'Google sin transferir prueba por '.$variant);
}
$channels=['web','apple','google'];
foreach ($channels as $from) foreach ($channels as $to) {
    if ($from===$to) continue;
    $case="$from -> $to";
    $id=matrixUser();
    if ($from==='web') {
        matrixWeb($id,true);
        espaciosutil_pmpro_mark_trial_used($id);
    } else {
        $base=matrixRow($id,$from,'cde_mensual',true);
        requireMatrix(!is_wp_error(matrixPersist($id,$base)),'Alta '.$case);
    }
    $state=matrixAccess($id,11,$case);
    expectMatrix(!$state['purchase_available'],$case.' alta bloqueada');
    if ($to==='web') {
        wp_set_current_user($id);
        expectMatrix(!SharedTrial::webCheck(true,pmpro_getLevel(12),true),$case.' checkout bloqueado');
    } else {
        $result=Membership::intent($id,matrixIntent($to,'cde_semestral'));
        expectMatrix(is_wp_error($result)&&$result->get_error_code()==='already_subscribed',$case.' intento bloqueado');
    }
    if ($from==='web') matrixWeb($id,false);
    else requireMatrix(!is_wp_error(matrixPersist($id,['status'=>'expired','expires_at'=>time()-1,'auto_renew'=>false]+$base)),'Fin '.$case);
    $ended=matrixAccess($id,0,$case.' caducada');
    $noTrial=array_filter($ended['products'],fn($c)=>($c['trial']['eligible']??true)===false);
    expectMatrix(count($noTrial)===6 && $ended['purchase_available'] && !espaciosutil_pmpro_user_is_eligible_for_trial($id,12),$case.' prueba única');
    if ($to==='web') {
        expectMatrix(SharedTrial::webCheck(true,pmpro_getLevel(12),true),$case.' se puede reservar sin prueba');
        wp_set_current_user(0);
    } else {
        $foreign=matrixRow($id,$to,'cde_semestral',true);
        $bad=matrixPersist($id,$foreign);
        expectMatrix(is_wp_error($bad)&&$bad->get_error_code()==='trial_already_used'&&SharedTrial::needsReview($id)
            && Access::member($id)!==true,$case.' segunda prueba denegada');
    }
}
// A4. New monthly checkout after a cancelled annual has expired. Use synthetic accounts only.
$cancelSchema=json_decode(file_get_contents(getenv('CDE_MU_TEST').'/cde-mobile/contract.json'),true)['MembershipIntentCancel'];
foreach (['not_started','user_cancelled','payment_declined','billing_unavailable','unknown','pending','confirmed'] as $outcome) {
    $account=matrixUser();
    $label='A4 alta mensual tras anual '.$outcome;
    espaciosutil_pmpro_mark_trial_used($account);
    $annual=['status'=>'cancelled','auto_renew'=>false]+matrixRow($account,'google','cde_anual');
    requireMatrix(!is_wp_error(matrixPersist($account,$annual)),$label.' anual cancelado');
    $current=matrixAccess($account,13,$label.' anual vigente');
    $request=matrixIntent('google','cde_mensual');
    $blocked=Membership::intent($account,$request);
    expectMatrix(!$current['purchase_available'] && !$current['change_subscription_id'] && is_wp_error($blocked)
        && !SharedTrial::reservation($account),$label.' sin alta antes del vencimiento');
    $expired=['status'=>'expired','expires_at'=>time()-1]+$annual;
    requireMatrix(!is_wp_error(matrixPersist($account,$expired)),$label.' caducidad');
    $ended=matrixAccess($account,0,$label.' anual vencido');
    $auth=Membership::intent($account,$request);
    requireMatrix($ended['purchase_available'] && !is_wp_error($auth) && $auth['trial_days']===0
        && $auth['offer_id']==='',$label.' nueva alta sin oferta');
    $intent=SharedTrial::reservation($account);
    $cancel=['intent_id'=>$auth['intent_id']];
    expectMatrix(rest_validate_value_from_schema($cancel+['reason'=>'payment_declined'],$cancelSchema,'body')===true
        && rest_validate_value_from_schema($cancel+['reason'=>'billing_unavailable'],$cancelSchema,'body')===true
        && is_wp_error(rest_validate_value_from_schema($cancel+['reason'=>'unknown'],$cancelSchema,'body')),
        $label.' contrato de rechazo');
    requireMatrix(!is_wp_error(matrixPersist($account,$expired)),$label.' recibo del anual repetido');
    $unknown=SharedTrial::cancel($account,$cancel+['reason'=>'unknown']);
    $again=Membership::intent($account,$request);
    expectMatrix(is_wp_error($unknown) && is_wp_error($again) && $again->get_error_code()==='purchase_in_progress'
        && SharedTrial::reservation($account)===$intent,$label.' error genérico y recibo antiguo no liberan');
    $waiting=matrixAccess($account,0,$label.' alta sin confirmar');
    expectMatrix(!$waiting['purchase_available'] && $waiting['purchase_in_progress']
        && count($waiting['subscriptions'])===1 && !$waiting['review_required'],$label.' sin acceso anticipado');
    if ($outcome==='unknown') {
        $intent['expires']=time()-1;
        requireMatrix((bool)update_user_meta($account,'cde_purchase_intent',$intent),$label.' plazo simulado');
    } elseif ($outcome==='pending' || $outcome==='confirmed') {
        $receipt=matrixRow($account,'google','cde_mensual');
        $pending=['status'=>'pending','expires_at'=>0,'auto_renew'=>false]+$receipt;
        requireMatrix(!is_wp_error(matrixPersist($account,$pending)),$label.' pendiente');
        foreach (['not_started','user_cancelled','payment_declined','billing_unavailable'] as $reason) {
            $late=SharedTrial::cancel($account,$cancel+['reason'=>$reason]);
            expectMatrix(is_wp_error($late) && !empty(SharedTrial::reservation($account)['pending_hash']),
                $label.' cancelación tardía ignorada '.$reason);
        }
        $final=$outcome==='confirmed'?$receipt:['status'=>'expired']+$pending;
        requireMatrix(!is_wp_error(matrixPersist($account,$final)),$label.' resolución');
    } else {
        $release=SharedTrial::cancel($account,$cancel+['reason'=>$outcome]);
        expectMatrix(!is_wp_error($release) && $release['released'],$label.' cierre explícito');
    }
    $paid=$outcome==='confirmed';
    $end=matrixAccess($account,$paid?11:0,$label.' acceso final');
    expectMatrix(!$end['purchase_in_progress'] && $end['purchase_available']===!$paid && !$end['review_required']
        && SharedTrial::used($account) && !SharedTrial::reservation($account)
        && !array_filter($end['products'],fn($c)=>($c['trial']['eligible']??true)!==false),
        $label.' sin reserva ni nueva prueba');
    if (!$paid) {
        $second=Membership::intent($account,$request);
        requireMatrix(!is_wp_error($second) && $second['intent_id']!==$auth['intent_id'],$label.' nuevo intento');
        $failedSignup=in_array($outcome,['payment_declined','billing_unavailable'],true);
        $late=SharedTrial::cancel($account,$cancel+['reason'=>$failedSignup?$outcome:'user_cancelled']);
        expectMatrix(is_wp_error($late) && SharedTrial::reservation($account)['intent_id']===$second['intent_id'],
            $label.' aviso tardío no cancela la nueva reserva');
        if ($failedSignup) {
            $parallel=Membership::intent($account,$request);
            expectMatrix(is_wp_error($parallel) && $parallel->get_error_code()==='purchase_in_progress'
                && $second['trial_days']===0 && $second['offer_id']==='',$label.' solo un reintento sin prueba');
            $paidRetry=matrixRow($account,'google','cde_mensual');
            requireMatrix(!is_wp_error(matrixPersist($account,$paidRetry)),$label.' reintento aprobado');
            $after=matrixAccess($account,11,$label.' acceso tras reintento');
            expectMatrix(!$after['purchase_in_progress'] && !$after['purchase_available'] && count($after['subscriptions'])===2
                && !SharedTrial::reservation($account) && SharedTrial::used($account),$label.' solo un mensual y el anual vencido');
        }
    }
}
// A4. A delayed initial payment must not grant access or consume a trial before approval.
foreach ([true,false] as $eligible) foreach (['active','expired'] as $outcome) {
    $account=matrixUser();
    if (!$eligible) espaciosutil_pmpro_mark_trial_used($account);
    $label='A4 Google '.($eligible?'prueba':'sin prueba').' '.$outcome;
    $receipt=matrixRow($account,'google','cde_mensual',$eligible);
    $request=['offer_id'=>$receipt['offer_id']]+matrixIntent('google','cde_mensual');
    $auth=Membership::intent($account,$request);
    requireMatrix(!is_wp_error($auth) && $auth['trial_days']===($eligible?7:0),$label.' oferta');
    $pending=['status'=>'pending','trial_used'=>false,'auto_renew'=>false,'expires_at'=>0]+$receipt;
    foreach ([1,2] as $attempt) {
        $result=matrixPersist($account,$pending);
        $state=matrixAccess($account,0,$label.' pendiente '.$attempt);
        expectMatrix(!is_wp_error($result) && $result['verified'] && !$result['finishable']
            && count($state['subscriptions'])===1 && $state['subscriptions'][0]['status']==='pending'
            && !empty(SharedTrial::reservation($account)['pending_hash']) && $state['purchase_in_progress']
            && !$state['purchase_available'] && SharedTrial::used($account)===!$eligible,$label.' espera '.$attempt);
    }
    $approved=$outcome==='active';
    $final=$approved?$receipt:['status'=>'expired']+$pending;
    requireMatrix(!is_wp_error(matrixPersist($account,$final)) && !is_wp_error(matrixPersist($account,$final)),
        $label.' repetición del resultado');
    $end=matrixAccess($account,$approved?11:0,$label.' resultado');
    $canTry=$eligible && !$approved;
    expectMatrix(!$end['purchase_in_progress'] && !$end['review_required'] && $end['purchase_available']===!$approved
        && count($end['subscriptions'])===1 && $end['subscriptions'][0]['status']===$outcome
        && $end['subscriptions'][0]['id']===$state['subscriptions'][0]['id']
        && !SharedTrial::reservation($account) && SharedTrial::used($account)===!$canTry
        && espaciosutil_pmpro_user_is_eligible_for_trial($account,12)===$canTry
        && count($end['products'])===6 && !array_filter($end['products'],fn($c)=>($c['trial']['eligible']??null)!==$canTry),
        $label.' sin duplicar ni perder la prueba');
}
// A5. The app closes after confirmation, before or after WordPress saves the receipt.
foreach ($stores as $provider) foreach ($plans as $product=>$level) {
    $account=matrixUser();
    $label="A5 $provider $product";
    $receipt=matrixRow($account,$provider,$product,true);
    $request=['offer_id'=>$receipt['offer_id']]+matrixIntent($provider,$product);
    $auth=Membership::intent($account,$request);
    requireMatrix(!is_wp_error($auth) && $auth['trial_days']===7,$label.' oferta inicial');
    $waiting=matrixAccess($account,0,$label.' pendiente de recibo');
    $again=Membership::intent($account,$request);
    expectMatrix($waiting['purchase_in_progress'] && !$waiting['purchase_available'] && !SharedTrial::used($account)
        && is_wp_error($again) && $again->get_error_code()==='purchase_in_progress',$label.' sin segunda alta');
    $saved=matrixPersist($account,$receipt);
    requireMatrix(!is_wp_error($saved) && $saved['verified'] && $saved['finishable'],$label.' verificación inicial');
    $original=matrixAccess($account,$level,$label.' primera confirmación');
    // Read from storage as a new session would, without the original intent.
    wp_cache_delete($account,'user_meta');
    $duplicate=matrixPersist($account,$receipt);
    $restored=matrixAccess($account,$level,$label.' repetición tras volver a entrar');
    expectMatrix(!is_wp_error($duplicate) && $duplicate['verified'] && $duplicate['finishable']
        && count($restored['subscriptions'])===1 && $restored['subscriptions']===$original['subscriptions']
        && !$restored['purchase_available'] && !$restored['purchase_in_progress'] && !$restored['review_required']
        && SharedTrial::used($account) && !espaciosutil_pmpro_user_is_eligible_for_trial($account,$level)
        && !array_filter($restored['products'],fn($c)=>($c['trial']['eligible']??true)!==false),
        $label.' mismo plan, vigencia y prueba consumida');
    $other=matrixUser();
    $token=Membership::accountToken($other);
    expectMatrix(!Membership::validate($receipt,$provider,$token,$config[$provider]['products']),$label.' titular distinto');
    $rejected=matrixPersist($other,['account_token'=>$token]+$receipt);
    $otherState=matrixAccess($other,0,$label.' cuenta ajena sin acceso');
    expectMatrix(is_wp_error($rejected) && $rejected->get_error_code()==='purchase_owned'
        && !$otherState['subscriptions'] && !SharedTrial::used($other),$label.' no transferible');
    matrixAccess($account,$level,$label.' conserva el acceso del titular');
}
// A4. A recoverable failure must keep the original contract and block competing sales.
foreach ($stores as $provider) {
    $account=matrixUser();
    espaciosutil_pmpro_mark_trial_used($account);
    $annual=matrixRow($account,$provider,'cde_anual');
    requireMatrix(!is_wp_error(matrixPersist($account,$annual)),'Anual A4 '.$provider);
    $before=matrixAccess($account,13,'Anual antes del impago '.$provider);
    $original=$before['subscriptions'][0]['id'];
    foreach (['grace','hold'] as $problem) {
        $label="A4 $provider $problem";
        $snapshot=['status'=>$problem,'expires_at'=>$problem==='grace'?time()+300:time()-1,
            'auto_renew'=>$problem==='grace']+$annual;
        $result=matrixPersist($account,$snapshot);
        requireMatrix(!is_wp_error($result) && !is_wp_error(matrixPersist($account,$snapshot)),$label.' duplicado');
        expectMatrix($result['verified'] && $result['finishable']===($problem==='grace'),$label.' finalización');
        $state=matrixAccess($account,$problem==='grace'?13:0,$label);
        expectMatrix(count($state['subscriptions'])===1 && $state['subscriptions'][0]['id']===$original
            && $state['subscriptions'][0]['status']===$problem && !$state['purchase_available']
            && !$state['change_subscription_id'] && !$state['purchase_in_progress'] && !$state['review_required'],
            $label.' un solo contrato sin nueva compra');
        foreach ($stores as $otherStore) {
            $dup=Membership::intent($account,matrixIntent($otherStore,'cde_mensual'));
            expectMatrix(is_wp_error($dup) && $dup->get_error_code()==='already_subscribed',$label.' bloqueo '.$otherStore);
        }
        wp_set_current_user($account);
        expectMatrix(!SharedTrial::webCheck(true,pmpro_getLevel(12),true) && !SharedTrial::reservation($account),
            $label.' bloqueo web sin reservar');
        wp_set_current_user(0);
    }
    matrixWeb($account,true);
    matrixAccess($account,11,'A4 suspensión con acceso web independiente '.$provider);
    matrixWeb($account,false);
    matrixAccess($account,0,'A4 finalizado solo el permiso web '.$provider);
    $recovery=['expires_at'=>time()+3600]+$annual;
    requireMatrix(!is_wp_error(matrixPersist($account,$recovery)) && !is_wp_error(matrixPersist($account,$recovery)),
        'A4 confirmación duplicada de recuperación '.$provider);
    $after=matrixAccess($account,13,'A4 recuperación '.$provider);
    expectMatrix(count($after['subscriptions'])===1 && $after['subscriptions'][0]['id']===$original
        && $after['subscriptions'][0]['status']==='active' && $after['subscriptions'][0]['auto_renew']
        && strtotime($after['subscriptions'][0]['expires_at'])>$annual['expires_at']
        && !$after['purchase_available'] && !$after['purchase_in_progress'] && SharedTrial::used($account)
        && !array_filter($after['products'],fn($c)=>($c['trial']['eligible']??true)!==false),
        'A4 recuperación sin duplicar la suscripción ni repetir la prueba '.$provider);
}
foreach ($stores as $p) {
    $id=matrixUser();
    $base=matrixRow($id,$p);
    SharedTrial::reserve($id,$p,$base['product_id'],$base['base_plan_id'],'');
    foreach ([
        ['pending',false,0,0],['active',true,1800,11],['active',false,1800,11],['active',true,1800,11],
        ['active',true,3600,11],['grace',true,3800,11],['hold',false,0,0],['active',true,5400,11],
        ['cancelled',false,5400,11],['expired',false,-1,0],['active',true,7200,11],['revoked',false,7200,0],
    ] as $n=>[$status,$renew,$delta,$level]) {
        $snapshot=['status'=>$status,'auto_renew'=>$renew,'expires_at'=>time()+$delta]+$base;
        $saved=matrixPersist($id,$snapshot);
        requireMatrix(!is_wp_error($saved),"$p $n guardar $status");
        $state=matrixAccess($id,$level,"$p $n $status");
        expectMatrix($state['purchase_available']===in_array($status,['expired','revoked'],true)
            && $state['subscriptions'][0]['auto_renew']===$renew && count($state['subscriptions'])===1,
            "$p $n $status alta y renovación");
    }
    $other=matrixUser();
    $foreign=['account_token'=>Membership::accountToken($other)]+$base;
    expectMatrix(is_wp_error(matrixPersist($other,$foreign)) && Membership::rows($other)===[],"$p recibo ajeno");
    matrixWeb($id,true);
    matrixAccess($id,11,"$p revocación con acceso web independiente");
    $failed=matrixUser();
    $startRow=matrixRow($failed,$p);
    $pending=['status'=>'pending','expires_at'=>0,'auto_renew'=>false]+$startRow;
    SharedTrial::reserve($failed,$p,$startRow['product_id'],$startRow['base_plan_id'],'');
    matrixPersist($failed,$pending);
    matrixPersist($failed,['status'=>'expired']+$pending);
    $declined=matrixAccess($failed,0,"$p rechazo tras pago pendiente");
    expectMatrix($declined['purchase_available']&&!$declined['purchase_in_progress']&&!SharedTrial::used($failed),"$p rechazo libera reserva");
}
$id=matrixUser();
$prior=matrixRow($id,'apple','cde_mensual',true);
matrixPersist($id,$prior);
matrixPersist($id,['status'=>'expired','expires_at'=>time()-1]+$prior);
SharedTrial::reserve($id,'apple','cde_mensual','','');
matrixPersist($id,['status'=>'expired','expires_at'=>time()-1]+$prior);
expectMatrix(SharedTrial::reservation($id)!==null,'Apple una restauración caducada no libera otra operación');
matrixPersist($id,['expires_at'=>time()+3600,'offer_id'=>'','trial_used'=>false]+$prior);
expectMatrix(SharedTrial::reservation($id)===null,'Apple reingreso con referencia original cierra la reserva');
matrixAccess($id,11,'Apple reingreso de pago');
expectMatrix(SharedTrial::used($id),'Apple conserva el consumo tras el reingreso');
SharedTrial::reserve($id,'apple','cde_mensual','','');
matrixPersist($id,['expires_at'=>time()+3600,'offer_id'=>'','trial_used'=>false]+$prior);
expectMatrix(SharedTrial::reservation($id)!==null,'Apple repetición de una compra vigente no libera otra operación');

// Apple keeps the original offer on file when the current paid period has no offer.
$id=matrixUser();
$original=matrixRow($id,'apple','cde_mensual',true);
matrixPersist($id,$original);
matrixPersist($id,['product_id'=>'cde_anual','status'=>'expired','expires_at'=>time()-1]+$original);
SharedTrial::reserve($id,'apple','cde_mensual','','');
$paid=['current_offer_id'=>'','expires_at'=>time()+180]+$original;
requireMatrix(!is_wp_error(matrixPersist($id,$paid)),'Apple reingreso sin oferta tras prueba inicial');
$state=matrixAccess($id,11,'Apple mensual de pago con oferta histórica');
expectMatrix(!$state['purchase_in_progress'] && !SharedTrial::reservation($id) && SharedTrial::used($id),'Apple libera la reserva y conserva la prueba consumida');
matrixPersist($id,['status'=>'hold','expires_at'=>time()-1]+$paid);
matrixAccess($id,0,'Apple suspensión tras reingreso');
matrixPersist($id,['expires_at'=>time()+360]+$paid);
$recovered=matrixAccess($id,11,'Apple recuperación durante el reintento');
expectMatrix(!$recovered['purchase_in_progress'] && count($recovered['subscriptions'])===1,'Apple recupera el mensual sin duplicarlo');
matrixPersist($id,['status'=>'expired','expires_at'=>time()-1]+$paid);
$state=matrixAccess($id,0,'Apple vencimiento tras reingreso');
expectMatrix($state['purchase_available'] && !$state['purchase_in_progress'] && SharedTrial::used($id),'Apple vuelve a ofrecer planes sin repetir prueba');
expectMatrix(count($state['products'])===6 && !array_filter($state['products'],fn($c)=>($c['trial']['eligible']??true)!==false),'Apple ningún plan ofrece otra prueba');

// Local transport. Even a mismatched request must never reach an external provider.
$id=matrixUser();
$password=wp_generate_password(24);
requireMatrix($wpdb->update($wpdb->users,['user_pass'=>wp_hash_password($password)],['ID'=>$id])===1,'Clave ficticia');
clean_user_cache($id);
$sub='sub_'.bin2hex(random_bytes(12));
$stripe=['id'=>$sub,'status'=>'active','cancel_at_period_end'=>false,'current_period_end'=>time()+3600,'livemode'=>false];
$posts=0;
$confirm=true;
$transport=static function($pre,$args,$url) use (&$stripe,&$posts,&$confirm,$sub) {
    if ($url!=='https://api.stripe.com/v1/subscriptions/'.$sub) return new WP_Error('disabled','Ensayo sin red');
    if ($args['method']==='POST') {
        $posts++;
        if ($confirm) $stripe['cancel_at_period_end']=$args['body']['cancel_at_period_end']==='true';
    }
    return ['response'=>['code'=>200],'body'=>wp_json_encode($stripe),'headers'=>[],'cookies'=>[]];
};
add_filter('pre_http_request',$transport,PHP_INT_MAX,3);
requireMatrix($wpdb->insert($subs,['user_id'=>$id,'membership_level_id'=>11,'gateway'=>'stripe',
    'gateway_environment'=>'sandbox','subscription_transaction_id'=>$sub,'status'=>'active',
    'startdate'=>gmdate('Y-m-d H:i:s')])===1,'Contrato web sintético');
$action=['id'=>'web:'.$wpdb->insert_id,'current_password'=>$password];
foreach (['trialing','past_due','incomplete','unpaid','paused','active'] as $status) {
    $stripe['status']=$status;
    $state=matrixAccess($id,0,'Stripe '.$status);
    expectMatrix(!$state['purchase_available'] && !$state['change_subscription_id']
        && ($state['subscriptions'][0]['status']??'')===$status,'Stripe reflejo de '.$status);
    foreach ($stores as $p) {
        $blocked=Membership::intent($id,matrixIntent($p,'cde_anual'));
        expectMatrix(is_wp_error($blocked) && $blocked->get_error_code()==='already_subscribed','Stripe '.$status.' bloquea '.$p);
    }
}
matrixWeb($id,true);
foreach ([['cancel_renewal',false,1],['cancel_renewal',false,1],['resume_renewal',true,2]] as [$operation,$renew,$writes]) {
    $answer=StripeMembership::manage($id,['action'=>$operation]+$action);
    requireMatrix(!is_wp_error($answer),'Gestión web '.$operation.(is_wp_error($answer)?' '.$answer->get_error_code():''));
    $state=matrixAccess($id,11,'Stripe '.$operation);
    expectMatrix($posts===$writes && $answer['auto_renew']===$renew && $state['subscriptions'][0]['auto_renew']===$renew,
        'Stripe cambio confirmado sin duplicar '.$operation);
}
$confirm=false;
$answer=StripeMembership::manage($id,['action'=>'cancel_renewal']+$action);
expectMatrix(is_wp_error($answer)&&$answer->get_error_code()==='stripe_unconfirmed','Stripe cambio no confirmado');
unset($stripe['cancel_at_period_end']);
$state=matrixAccess($id,11,'Stripe respuesta incompleta');
expectMatrix(!$state['purchase_available'] && $state['subscriptions'][0]['manage']==='support','Stripe ante duda conserva acceso y bloquea otra alta');
expectMatrix($wpdb->get_var("SELECT COUNT(*) FROM $orders")==='0','sin pedidos web');

// Two independent database connections compete for one synthetic user's checkout.
$id=matrixUser();
$otherConnection=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
$lock='cde-mobile-user-'.$id;
requireMatrix((int)$otherConnection->get_var($otherConnection->prepare('SELECT GET_LOCK(%s,0)',$lock))===1,'Bloqueo de ensayo');
try {
    $intent=['offer_id'=>'prueba-7-dias']+matrixIntent('google','cde_mensual');
    $busy=Membership::intent($id,$intent);
    expectMatrix(is_wp_error($busy) && $busy->get_error_code()==='storage_busy'
        && !SharedTrial::reservation($id),'Segunda conexión sin acceso a la reserva');
} finally {
    $otherConnection->get_var($otherConnection->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    $otherConnection->close();
}
requireMatrix(!is_wp_error(Membership::intent($id,$intent)),'Reserva tras liberar el bloqueo');
wp_set_current_user($id);
expectMatrix(!SharedTrial::webCheck(true,pmpro_getLevel(12),true),'Sin alta web durante reserva de Google');
wp_set_current_user(0);
$overlap=Membership::intent($id,matrixIntent('apple','cde_semestral'));
expectMatrix(is_wp_error($overlap)&&$overlap->get_error_code()==='purchase_in_progress','Sin alta de Apple durante reserva de Google');

foreach ($stores as $p) {
    $id=matrixUser();
    $base=matrixRow($id,$p);
    $catalog=$config[$p]['products'];
    foreach ([['environment'=>'production'],['account_token'=>wp_generate_uuid4()],['checked_at'=>time()-130]] as $invalid) {
        expectMatrix(!Membership::validate($invalid+$base,$p,Membership::accountToken($id),$catalog),$p.' rechaza '.key($invalid));
    }
    delete_user_meta($id,'cde_rehearsal_address');
    $forbidden=Membership::intent($id,matrixIntent($p,'cde_semestral'));
    expectMatrix(is_wp_error($forbidden)&&$forbidden->get_error_code()==='store_unavailable'
        && !Membership::salesOpen($p) && !SharedTrial::reservation($id),$p.' sin permiso de ensayo');
    // Simulate the financial row retained after account deletion, without invoking deletion hooks.
    requireMatrix(!is_wp_error(matrixPersist($id,$base)),'Registro histórico '.$p);
    requireMatrix($wpdb->update($table,['user_id'=>0],['user_id'=>$id])===1,'Desvinculación sintética');
    $nextUser=matrixUser();
    $orphan=matrixPersist($nextUser,['account_token'=>Membership::accountToken($nextUser)]+$base);
    expectMatrix(is_wp_error($orphan)&&$orphan->get_error_code()==='purchase_owned'
        && !Membership::rows($nextUser),$p.' recibo desvinculado no transferible');
    matrixAccess($nextUser,0,$p.' cuenta nueva');
}
// P19. Use the actual REST routes with a session confined to temporary tables.
(static function () use ($wpdb,$sessions,$stores,$lesson) {
    $_SERVER['HTTPS']='on';
    // The CLI matrix skips the theme, which normally registers the course taxonomy.
    if (!taxonomy_exists('serie_cde')) {
        register_taxonomy('serie_cde','cde',['hierarchical'=>true,'rewrite'=>false]);
    }
    foreach ($stores as $store) {
        $id=matrixUser();
        $token=\EspacioSutil\Mobile\Sessions::token();
        requireMatrix($wpdb->insert($sessions,['user_id'=>$id,'access_hash'=>hash('sha256',$token),
            'refresh_hash'=>hash('sha256',random_bytes(32)),'consumed'=>'[]',
            'password_hash'=>hash('sha256',get_userdata($id)->user_pass),
            'access_expires'=>time()+900,'expires'=>time()+900,'device_label'=>'synthetic'])===1,'Sesión temporal');
        $get=static function(string $path) use ($token) {
            $request=new WP_REST_Request('GET','/cde-mobile/v1/'.$path);
            $request->set_header('Authorization','Bearer '.$token);
            return rest_do_request($request);
        };
        $row=matrixRow($id,$store);
        requireMatrix(!is_wp_error(matrixPersist($id,$row)),'Periodo inicial');
        expectMatrix(($get('me')->get_data()['access']['granted']??false)===true,$store.' acceso inicial');
        $late=['expires_at'=>time()-29]+$row;
        requireMatrix(!is_wp_error(matrixPersist($id,$late)),'Periodo en espera');
        foreach (['me','membership','lessons/'.$lesson,'lessons/'.$lesson.'/study','progress'] as $path) {
            $result=$get($path);
            $data=$result->get_data();
            expectMatrix($result->get_status()===503 && ($data['code']??'')==='renewal_sync'
                && ($data['retryable']??false) && !isset($data['access']) && !isset($data['subscriptions']),
                $store.' renovación pendiente '.explode('/',$path)[0].' HTTP '.$result->get_status());
        }
        $blocked=Membership::intent($id,matrixIntent($store,'cde_semestral'));
        expectMatrix(is_wp_error($blocked) && !SharedTrial::reservation($id) && !pmpro_hasMembershipLevel(11,$id),
            $store.' sin reserva ni permiso inventado');
        matrixWeb($id,true);
        expectMatrix(($get('me')->get_data()['access']['granted']??false) && Access::lesson($lesson,$id)===true,
            $store.' no interrumpe el acceso web independiente');
        matrixWeb($id,false);
        requireMatrix(!is_wp_error(matrixPersist($id,$row)),'Renovación confirmada');
        $state=matrixAccess($id,11,$store.' recuperado tras demora');
        expectMatrix(($get('me')->get_data()['access']['granted']??false) && count($state['subscriptions'])===1
            && !$state['purchase_available'],$store.' recuperación sin segunda alta');
        expectMatrix($get('lessons/'.$lesson.'/study')->get_status()===200,$store.' lectura protegida recuperada');
        $detail=$get('lessons/'.$lesson);
        expectMatrix($detail->get_status()===200 && ($detail->get_data()['id']??0)===$lesson,
            $store.' detalle recuperado HTTP '.$detail->get_status());
        expectMatrix(($get('membership')->get_data()['access']??false)===true,
            $store.' membresía vigente tras renovar');
        foreach (['hold','revoked','expired'] as $end) {
            $lost=matrixUser();
            $current=matrixRow($lost,$store);
            requireMatrix(!is_wp_error(matrixPersist($lost,['expires_at'=>time()-29]+$current)),'Fin de periodo');
            $sync=Access::member($lost);
            expectMatrix(is_wp_error($sync) && $sync->get_error_code()==='renewal_sync',$store.' espera previa a '.$end);
            requireMatrix(!is_wp_error(matrixPersist($lost,['status'=>$end,'auto_renew'=>false,'expires_at'=>time()-5]+$current)),'Fin confirmado');
            $closed=matrixAccess($lost,0,$store.' fin confirmado '.$end);
            expectMatrix($closed['purchase_available']===($end!=='hold'),$store.' bloqueo correcto tras '.$end);
        }
    }
})();
define('CDE_ISOLATED_NOTICE_TEST',true);
(static function () use ($cfg,$config) {
    require getenv('CDE_MATRIX_SOURCE').'/staging-notice-test.php';
})();
// Verify detection, without revealing account details in the report.
$id=matrixUser();
foreach ($stores as $p) requireMatrix(!is_wp_error(matrixPersist($id,matrixRow($id,$p))),'Solapamiento sintético');
$state=Membership::read($id);
expectMatrix(!is_wp_error($state) && $state['review_required'] && !$state['purchase_available']
    && !$state['change_subscription_id'],'El solapamiento impide otra contratación');
requireMatrix($wpdb->update($table,['checked_at'=>time()-1800],['user_id'=>$id])===2,'Retraso sintético');
define('CDE_MATRIX_HEALTH',true);
$signal=(static function () { return require getenv('CDE_MATRIX_SOURCE').'/staging-health.php'; })();
expectMatrix($signal['alert'] && $signal['overlap']===1 && $signal['outdated']===2
    && $signal['review']>0 && $signal['wrong_environment']===0,'Detección de anomalías');
expectMatrix(!str_contains(wp_json_encode($signal),(string)$id),'Sin identidad en la señal');
for ($i=$start+1;$i<=$next;$i++) clean_user_cache($i);
foreach ($tables as $t) requireMatrix($wpdb->query("DROP TEMPORARY TABLE $t")!==false,'Retirada temporal');
foreach ([$wpdb->users=>'ID',$wpdb->usermeta=>'user_id',$table=>'user_id',$levels=>'user_id',$orders=>'user_id',$subs=>'user_id',$sessions=>'user_id'] as $t=>$key) {
    requireMatrix($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE $key BETWEEN %d AND %d",$start+1,$next))==='0','Comprobación de aislamiento');
}
echo 'Cuentas temporales '.($next-$start).", sin residuos. Comprobaciones $checks. Fallos ".count($failures)."\n";
if ($failures) exit(3);
