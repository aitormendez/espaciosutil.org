<?php
// Ejecutar en un proceso WP-CLI exclusivo. Ninguna petición a Stripe o a las tiendas.
if (!defined('WP_CLI') || !WP_CLI || WP_ENV !== 'staging' || gethostname() !== 'espacio-sutil-staging'
    || wp_parse_url(home_url(), PHP_URL_HOST) !== 'stage.espaciosutil.org' || wp_using_ext_object_cache()
    || get_option('pmpro_gateway_environment') !== 'sandbox' || get_option('pmpro_gateway') !== 'stripe'
    || !has_action('wp_ajax_nopriv_stripe_webhook') || (defined('PMPRO_STRIPE_WEBHOOK_DEBUG') && PMPRO_STRIPE_WEBHOOK_DEBUG)) {
    throw new RuntimeException('Este ensayo solo admite el staging aislado del CDE.');
}
function checkCdeWebhook(bool $ok, string $step): void
{
    if (!$ok) {
        throw new RuntimeException('Aviso de Stripe: ' . $step);
    }
}
add_filter('pre_http_request', static fn() => new WP_Error('disabled', 'Ensayo sin red'), PHP_INT_MAX);
add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
foreach (['pmpro_stripe_secretkey','pmpro_sandbox_stripe_connect_secretkey','pmpro_live_stripe_connect_secretkey'] as $name) {
    add_filter('pre_option_' . $name, static fn() => 'sk_test_' . str_repeat('0', 24), PHP_INT_MAX);
}
add_filter('pre_update_option', static fn($new, $key, $old) => $old, PHP_INT_MAX, 3);

global $wpdb;
$subs = $wpdb->prefix . 'pmpro_subscriptions';
$levels = $wpdb->prefix . 'pmpro_memberships_users';
$orders = $wpdb->prefix . 'pmpro_membership_orders';
$queue = $wpdb->prefix . 'actionscheduler_actions';
$isolated = [$wpdb->users, $wpdb->usermeta, $subs, $levels, $orders, $queue];
foreach (['actionscheduler_groups', 'actionscheduler_claims', 'actionscheduler_logs', 'pmpro_subscriptionmeta',
          'pmpro_membership_ordermeta', 'cde_mobile_subscriptions'] as $suffix) {
    $isolated[] = $wpdb->prefix . $suffix;
}
foreach ($isolated as $table) {
    $ddl = $wpdb->get_row("SHOW CREATE TABLE $table", ARRAY_N)[1] ?? '';
    checkCdeWebhook(str_starts_with($ddl, 'CREATE TABLE ' . chr(96) . $table . chr(96) . ' '), 'esquema');
    checkCdeWebhook($wpdb->query('CREATE TEMPORARY TABLE ' . substr($ddl, strlen('CREATE TABLE '))) !== false
        && $wpdb->get_var("SELECT COUNT(*) FROM $table") === '0', 'aislamiento');
}
checkCdeWebhook($wpdb->query('START TRANSACTION') !== false, 'transacción');
register_shutdown_function(static function () use ($wpdb) { $wpdb->query('ROLLBACK'); });
new PMProGateway_stripe();
if (!class_exists('PMPro_Stripe_Webhook_Handler')) {
    require_once PMPRO_DIR . '/services/class-pmpro-stripe-webhook-handler.php';
}
$transport = new class implements \Stripe\HttpClient\ClientInterface {
    public array $event = [];
    public int $calls = 0;
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        checkCdeWebhook(isset($this->event['id']) && $method === 'get' && $absUrl === 'https://api.stripe.com/v1/events/' . $this->event['id'], 'consulta inesperada');
        if (++$this->calls === 1) {
            return [wp_json_encode(['error'=>['type'=>'invalid_request_error', 'code'=>'resource_missing', 'message'=>'Fixture']]), 404, []];
        }
        return [wp_json_encode($this->event), 200, []];
    }
};
\Stripe\ApiRequestor::setHttpClient($transport);
$ids = [];
foreach ([11, 12] as $level) {
    $user = 85000000 + $level;
    checkCdeWebhook($wpdb->insert($wpdb->users, ['ID'=>$user, 'user_login'=>'cde-test-' . $user,
        'user_email'=>'cde-test-' . $user . '@example.invalid', 'user_registered'=>gmdate('Y-m-d H:i:s')]) === 1, 'usuario');
    $ids[$level] = 'sub_' . bin2hex(random_bytes(12));
    // La fábrica de PMPro también sincroniza con la pasarela. El ensayo solo simula la lectura de eventos.
    checkCdeWebhook($wpdb->insert($subs, ['user_id'=>$user, 'membership_level_id'=>$level, 'gateway'=>'stripe',
        'gateway_environment'=>'sandbox', 'subscription_transaction_id'=>$ids[$level], 'status'=>'active',
        'billing_amount'=>$level === 11 ? 5 : 25, 'cycle_number'=>$level === 11 ? 1 : 6, 'cycle_period'=>'Month',
        'startdate'=>gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS), 'next_payment_date'=>gmdate('Y-m-d H:i:s', time() + 3600)]) === 1, 'contrato');
}
$transport->event = ['id'=>'evt_' . bin2hex(random_bytes(12)), 'object'=>'event', 'livemode'=>false, 'created'=>time(),
    'type'=>'customer.subscription.deleted', 'data'=>['object'=>['id'=>$ids[11], 'object'=>'subscription', 'status'=>'canceled']]];
$verify = static function ($status) use ($wpdb, $subs, $ids) {
    $rows = $wpdb->get_results("SELECT subscription_transaction_id,status FROM $subs", ARRAY_A);
    $states = array_column($rows, 'status', 'subscription_transaction_id');
    checkCdeWebhook(count($rows) === 2 && $states[$ids[11]] === $status && $states[$ids[12]] === 'active', 'estado y titularidad');
    checkCdeWebhook($wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmpro_membership_orders") === '0', 'pedidos');
};
$verify('active');
foreach (['active','cancelled','cancelled'] as $index => $expected) {
    PMPro_Stripe_Webhook_Handler::run(['event_id'=>$transport->event['id'], 'livemode'=>false,
        'post_event'=>json_decode(wp_json_encode($transport->event)), 'scheduled_request'=>true, 'echo_output'=>false]);
    checkCdeWebhook($transport->calls === $index + 1, 'lectura del evento');
    $verify($expected);
    if ($index === 2) {
        checkCdeWebhook(str_contains($GLOBALS['logstr'], 'already processed'), 'detección de duplicado');
    }
}
echo "PMPro, transporte simulado. Aviso sin verificar rechazado, baja verificada, duplicado reconocido, contrato de control activo y cero pedidos.\n";

// Dos alumnos aislados. El mensual ha cancelado y el semestral continúa suscrito.
$now = time();
$lesson = (int) $wpdb->get_var("SELECT p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON p.ID=m.post_id
    WHERE p.post_type='cde' AND p.post_status='publish' AND p.post_password='' AND m.meta_key='active_lesson' AND m.meta_value='1' LIMIT 1");
$access = static function (int $user) use ($lesson) {
    pmpro_clear_level_cache_for_user($user);
    return \EspacioSutil\Mobile\Access::lesson($lesson, $user);
};
$expired = 85000011;
$payer = 85000012;
foreach ([$expired=>11, $payer=>12] as $user => $level) {
    checkCdeWebhook($wpdb->insert($levels, ['user_id'=>$user, 'membership_id'=>$level, 'status'=>'active',
        'startdate'=>gmdate('Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS),
        'enddate'=>$user === $expired ? gmdate('Y-m-d H:i:s', $now + 3600) : null]) === 1, 'nivel');
    update_user_meta($user, 'espaciosutil_pmpro_trial_used', 1);
    checkCdeWebhook($access($user) === true, 'acceso inicial');
}
checkCdeWebhook(has_action('cde_mobile_reconcile_memberships', [\EspacioSutil\Staging\TestMemberships::class, 'expire']) === 20, 'registro del ciclo');
$cycle = static function () {
    // Solo el complemento de vencimiento, nunca la verificación externa de las tiendas.
    \EspacioSutil\Staging\TestMemberships::expire();
};
$cycle();
checkCdeWebhook($access($expired) === true, 'sin vencimiento anticipado');
foreach ([21=>'other@example.org', 22=>'live@example.invalid', 23=>'overlap@example.invalid'] as $key=>$email) {
    $uid = 85000000 + $key;
    checkCdeWebhook($wpdb->insert($wpdb->users, ['ID'=>$uid, 'user_login'=>'cde-test-'.$uid,
        'user_email'=>$email, 'user_registered'=>gmdate('Y-m-d H:i:s')]) === 1, 'control');
    checkCdeWebhook($wpdb->insert($levels, ['user_id'=>$uid, 'membership_id'=>13, 'status'=>'active',
        'startdate'=>gmdate('Y-m-d H:i:s', $now - DAY_IN_SECONDS), 'enddate'=>gmdate('Y-m-d H:i:s', $now - 60)]) === 1, 'control activo');
}
checkCdeWebhook($wpdb->insert($subs, ['user_id'=>85000022,'membership_level_id'=>13,'gateway'=>'stripe',
    'gateway_environment'=>'live','subscription_transaction_id'=>'sub_local_guard','status'=>'cancelled',
    'startdate'=>gmdate('Y-m-d H:i:s')]) === 1, 'registro sintético de otro entorno');
checkCdeWebhook($wpdb->insert($levels, ['user_id'=>85000023,'membership_id'=>13,'status'=>'active','startdate'=>gmdate('Y-m-d H:i:s')]) === 1, 'solape');
checkCdeWebhook($wpdb->update($levels, ['enddate'=>gmdate('Y-m-d H:i:s', $now - 120)], ['membership_id'=>11]) === 1, 'fecha pasada');
checkCdeWebhook($wpdb->update($levels, ['enddate'=>gmdate('Y-m-d H:i:s', $now - 120)], ['membership_id'=>12]) === 1, 'contrato activo');
$before = $access($expired);
$cycle();
$cycle();
checkCdeWebhook($wpdb->get_var("SELECT COUNT(*) FROM $levels WHERE status='expired'") === '1'
    && $wpdb->get_var("SELECT COUNT(*) FROM $levels WHERE status='active'") === '5', 'aislamiento');
checkCdeWebhook($wpdb->update($levels, ['enddate'=>null], ['membership_id'=>12]) === 1, 'restaurar control');

$denied = $access($expired);
checkCdeWebhook(is_wp_error($denied) && $denied->get_error_code() === 'membership_required'
    && $denied->get_error_data()['status'] === 403 && !pmpro_hasMembershipLevel(11, $expired)
    && $wpdb->get_var("SELECT status FROM $levels WHERE user_id=$expired") === 'expired', 'retirada de acceso');
checkCdeWebhook(\EspacioSutil\Mobile\SharedTrial::used($expired) && $access($payer) === true, 'prueba consumida y cuenta de control');
echo 'Vencimiento. Acceso justo antes de procesar la tarea: ' . ($before === true ? 'sí' : 'no') . ". Después: 403, nivel caducado, prueba consumida y control activo.\n";

// El receptor consulta al proveedor. Todas las respuestas de este bloque se construyen en memoria.
$payments = new class implements \Stripe\HttpClient\ClientInterface {
    public array $responses = [];
    public int $unexpected = 0;
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $path = explode('?', $absUrl)[0];
        $prefix = 'https://api.stripe.com/v1/';
        $key = substr($path, strlen($prefix));
        if ($method !== 'get' || !str_starts_with($path, $prefix) || !isset($this->responses[$key])) {
            $this->unexpected++;
            throw new RuntimeException('Consulta no prevista en el ensayo.');
        }
        return [wp_json_encode($this->responses[$key]), 200, []];
    }
};
\Stripe\ApiRequestor::setHttpClient($payments);
$customer = 'cus_' . bin2hex(random_bytes(10));
update_user_meta($payer, 'pmpro_stripe_customerid', $customer);
$payments->responses['customers/'.$customer] = ['id'=>$customer, 'object'=>'customer', 'livemode'=>false, 'address'=>null];
$contract = $ids[12];
$payments->responses['subscriptions/'.$contract] = [
    'id'=>$contract, 'object'=>'subscription', 'livemode'=>false, 'customer'=>$customer, 'created'=>$now - 180 * DAY_IN_SECONDS,
    'status'=>'active', 'items'=>['data'=>[['current_period_end'=>strtotime('+6 months', $now),
        'price'=>['unit_amount'=>2500, 'recurring'=>['interval'=>'month', 'interval_count'=>6]]]]],
];
$bill = static fn() => ['id'=>'in_' . bin2hex(random_bytes(10)), 'object'=>'invoice', 'created'=>$now, 'livemode'=>false,
    'amount_due'=>2500, 'total'=>2500, 'subtotal'=>2500, 'total_excluding_tax'=>2500, 'currency'=>'eur', 'customer'=>$customer,
    'status'=>'paid', 'amount_paid'=>2500, 'amount_remaining'=>0, 'payments'=>['data'=>[]], 'parent'=>['subscription_details'=>['subscription'=>$contract]]];
// Recorrer la acción AJAX sin emitir solicitudes de red ni terminar el proceso de pruebas.
class CdeWebhookAcknowledged extends RuntimeException {}
remove_action('wp_ajax_nopriv_stripe_webhook', 'pmpro_wp_ajax_stripe_webhook');
add_filter('wp_die_ajax_handler', static fn() => static function ($msg, $title, $args) {
    if ($msg === '' && ($args['response'] ?? 0) === 200) {
        throw new CdeWebhookAcknowledged();
    }
    throw new RuntimeException('Respuesta inesperada');
}, PHP_INT_MAX);
add_action('wp_ajax_nopriv_stripe_webhook', static function ($id) {
    PMPro_Stripe_Webhook_Handler::run(['event_id'=>$id, 'livemode'=>false, 'scheduled_request'=>false, 'echo_output'=>false]);
});
$ignored = 0;
$deliver = static function (string $type, array $object) use ($payments, &$ignored) {
    $id = 'evt_' . substr(hash('sha256', $type . $object['id']), 0, 24);
    $payments->responses['events/'.$id] = ['id'=>$id, 'object'=>'event', 'livemode'=>false,
        'created'=>time(), 'type'=>$type, 'data'=>['object'=>$object]];
    add_filter('wp_doing_ajax', '__return_true');
    try {
        do_action('wp_ajax_nopriv_stripe_webhook', $id);
    } catch (CdeWebhookAcknowledged $ack) {
        $ignored++;
    } finally {
        remove_filter('wp_doing_ajax', '__return_true');
    }
    checkCdeWebhook(!$payments->unexpected && !str_contains($GLOBALS['logstr'], 'ERROR:'), 'procesamiento de ' . $type);
};
$verifyBill = static function ($invoice, $status, $total) use ($wpdb, $orders, $subs, $payer, $access, $contract) {
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $orders WHERE payment_transaction_id=%s", $invoice['id']));
    checkCdeWebhook(count($rows) === 1 && $rows[0]->status === $status && (float)$rows[0]->total === 25.0
        && $rows[0]->subscription_transaction_id === $contract && (int)$rows[0]->user_id === $payer
        && (int)$wpdb->get_var("SELECT COUNT(*) FROM $orders") === $total, 'pedido único ' . $status);
    checkCdeWebhook($access($payer) === true && $wpdb->get_var("SELECT status FROM $subs WHERE user_id=$payer") === 'active', 'acceso del suscriptor');
    checkCdeWebhook($wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmpro_subscriptionmeta WHERE meta_key='sync_error'") === '0', 'sin error de sincronización');
    return $rows[0]->id;
};
$renewal = $bill();
$payments->responses['invoices/'.$renewal['id']] = $renewal;
$success = 'invoice.payment_succeeded';
$deliver($success, $renewal);
$first = $verifyBill($renewal, 'success', 1);
$next = $wpdb->get_var("SELECT next_payment_date FROM $subs WHERE user_id=$payer");
checkCdeWebhook($next === gmdate('Y-m-d H:i:s', strtotime('+6 months', $now)), 'siguiente periodo');
$deliver($success, $renewal);
checkCdeWebhook($first === $verifyBill($renewal, 'success', 1), 'renovación repetida');
echo "Renovación semestral. Un pedido, fecha actualizada y duplicado reconocido.\n";

$paid = $bill();
$retry = array_replace($paid, ['status'=>'open', 'amount_paid'=>0, 'amount_remaining'=>2500]);
$charge = ['object'=>'charge', 'id'=>'ch_' . bin2hex(random_bytes(10)), 'livemode'=>false, 'customer'=>$customer,
    'payment_intent'=>'pi_' . bin2hex(random_bytes(10)), 'payment_method'=>null];
$payments->responses['charges/'.$charge['id']] = $charge;
$payments->responses['invoice_payments'] = ['object'=>'list', 'data'=>[['object'=>'invoice_payment', 'invoice'=>$retry]], 'has_more'=>false];
$payments->responses['subscriptions/'.$contract]['status'] = 'past_due';
$deliver('charge.failed', $charge);
$pending = $verifyBill($retry, 'pending', 2);
$deliver('charge.failed', $charge);
checkCdeWebhook($pending === $verifyBill($retry, 'pending', 2), 'fallo repetido');
echo "Impago. Un único pedido pendiente, sin perder el acceso durante el reintento.\n";
$payments->responses['invoices/'.$retry['id']] = $paid;
$payments->responses['subscriptions/'.$contract]['status'] = 'active';
$payments->responses['subscriptions/'.$contract]['items']['data'][0]['current_period_end'] = strtotime('+12 months', $now);
$deliver($success, $paid);
checkCdeWebhook($pending === $verifyBill($retry, 'success', 2), 'recuperación del mismo pedido');
$deliver($success, $paid);
checkCdeWebhook($pending === $verifyBill($retry, 'success', 2)
    && $wpdb->get_var("SELECT next_payment_date FROM $subs WHERE user_id=$payer") === gmdate('Y-m-d H:i:s', strtotime('+12 months', $now))
    && $wpdb->get_var("SELECT COUNT(*) FROM $orders WHERE status='pending'") === '0', 'pago recuperado y nueva fecha');
echo "Recuperación. Mismo pedido pagado, siguiente fecha actualizada, cero pendientes.\n";

// Diagnóstico independiente. El fallo antiguo puede llegar después del cobro de la misma factura.
$payments->responses['invoice_payments']['data'][0]['invoice'] = $paid;
$probe = static fn($obj, $live = false) => (object)['type'=>'charge.failed', 'livemode'=>$live, 'data'=>(object)['object'=>(object)$obj]];
checkCdeWebhook(!\EspacioSutil\Staging\TestMemberships::paidFailure($probe($charge, true)), 'no intervenir en vivo');
checkCdeWebhook(!\EspacioSutil\Staging\TestMemberships::paidFailure($probe(['customer'=>'cus_other'] + $charge)), 'otro cliente');
checkCdeWebhook(!\EspacioSutil\Staging\TestMemberships::paidFailure($probe(['invoice'=>'in_other'] + $charge)), 'otra factura');
$deliver('charge.failed', $charge);
$counts = $wpdb->get_results($wpdb->prepare(
    "SELECT status, COUNT(*) AS n FROM $orders WHERE payment_transaction_id=%s AND subscription_transaction_id=%s GROUP BY status",
    $retry['id'], $contract
), OBJECT_K);
checkCdeWebhook(($counts['success']->n ?? '') === '1' && $access($payer) === true, 'pago conservado');
echo wp_json_encode(['late_failure'=>true, 'success'=>(int)$counts['success']->n, 'pending'=>(int)($counts['pending']->n ?? 0),
    'blocks_checkout'=>\EspacioSutil\Mobile\SharedTrial::pendingWebOrder($payer)]) . "\n";
checkCdeWebhook($ignored === 1, 'solo se descarta el fallo tardío');
checkCdeWebhook(!isset($counts['pending']) && !\EspacioSutil\Mobile\SharedTrial::pendingWebOrder($payer), 'aviso tardío de factura pagada');
