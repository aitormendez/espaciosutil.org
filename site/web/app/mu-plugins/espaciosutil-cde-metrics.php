<?php
/**
 * Plugin Name: Espacio Sutil — Estadísticas de la app CDE
 * Description: Recuentos diarios separados de las sesiones opcionales de pruebas internas.
 */
declare(strict_types=1);

namespace EspacioSutil\Metrics;

const SCREENS = ['curso','indice','leccion','resumen','presentacion','cuestionario','cuenta','membresia'];
const CLICKS = ['indice_familia','leccion_audio','leccion_video'];
const EVENTS = [
    'navegacion/seleccionar_familia' => [],
    'estudio/abrir_leccion' => ['continuar','indice','profundizacion','otro'],
    'estudio/cambiar_vista' => ['vista','pendiente'],
    'medio/iniciar' => ['video','audio'],
    'medio/pausar' => ['video','audio'],
    'medio/reanudar' => ['video','audio'],
    'medio/alcanzar_50' => ['video','audio'],
    'medio/alcanzar_90' => ['video','audio'],
    'presentacion/avanzar' => [],
    'presentacion/llegar_al_final' => [],
    'cuestionario/iniciar' => ['nuevo','repeticion'],
    'cuestionario/reanudar' => [],
    'cuestionario/finalizar' => [],
    'membresia/mostrar_oferta' => [],
    'membresia/iniciar_compra' => [],
    'membresia/confirmar_compra' => [],
    'membresia/cancelar_compra' => [],
    'membresia/solicitar_restauracion' => [],
    'membresia/resolver_restauracion' => ['recuperada','sin_compras','pendiente'],
    'error/fallo' => ['curso','leccion','audio','video','presentacion','cuestionario','compra','restauracion'],
];
const PREFIX = 'cde_metrics_v3_';
const PREFIX_V4 = 'cde_metrics_v4_';
const CRON = 'cde_metrics_close_day';

function decode(string $body, bool $v4 = false): ?array
{
    if ($body === '' || strlen($body) > 512) {
        return null;
    }
    $values = [];
    foreach (explode('&', $body) as $pair) {
        $parts = explode('=', $pair, 2);
        if (count($parts) !== 2 || isset($values[$parts[0]])) {
            return null;
        }
        $values[$parts[0]] = rawurldecode($parts[1]);
    }
    if (isset($values['metric'])) {
        return count($values) === 1 && in_array($values['metric'], [...SCREENS, ...CLICKS], true) ? $values : null;
    }
    $origin = $v4 ? 'https://v4.app.espaciosutil.org/' : 'https://app.espaciosutil.org/';
    $fixed = ['notice'=>$v4 ? 'v4' : 'v3','idsite'=>$v4 ? '5' : '3','apiv'=>'1','rec'=>'1'];
    if (array_diff_assoc($fixed, $values)
        || !preg_match('/^[a-f0-9]{16}$/D', $values['_id'] ?? '')
        || !in_array($values['dimension1'] ?? '', ['android','ios'], true)
        || !preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/D', $values['dimension2'] ?? '')
        || ($values['new_visit'] ?? '1') !== '1') {
        return null;
    }
    $payload = array_diff_key($values, $fixed, array_flip(['_id','dimension1','dimension2','new_visit']));
    if (isset($payload['action_name'])) {
        if (count($payload) !== 2 || !in_array($payload['action_name'], SCREENS, true)
            || ($payload['url'] ?? '') !== $origin . $payload['action_name']) {
            return null;
        }
    } else {
        $category = $payload['e_c'] ?? '';
        $action = $payload['e_a'] ?? '';
        $names = EVENTS[$category . '/' . $action] ?? null;
        if ($names === null || str_contains($action, '/') || str_contains($category, '/')
            || ($names ? count($payload) !== 3 || !in_array($payload['e_n'] ?? '', $names, true) : count($payload) !== 2)) {
            return null;
        }
        $values['url'] = $origin . 'eventos/' . $category;
    }
    unset($values['notice']);
    $values['cid'] = $values['_id'];
    return $values;
}

function production(): bool
{
    return defined('WP_ENV') && WP_ENV === 'production' && untrailingslashit(home_url()) === 'https://espaciosutil.org';
}

function deliver(array $hit): bool
{
    if (!production()) {
        return defined('WP_ENV') && WP_ENV === 'staging'; // Ensayo sin salida a Matomo.
    }
    if (!function_exists('curl_init')) {
        return false;
    }
    // WordPress y Matomo comparten servidor. El tráfico entre procesos es local.
    // Mantener SNI y validación TLS del dominio público sin reenviar datos de la conexión móvil.
    $client = curl_init('https://matomo.espaciosutil.org/matomo.php');
    if ($client === false) {
        return false;
    }
    $options = localTransport($hit);
    if (!curl_setopt_array($client, $options)) {
        return false;
    }
    $result = curl_exec($client);
    return $result !== false && curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 204;
}

function localTransport(array $hit): array
{
    return [
        CURLOPT_RESOLVE => ['matomo.espaciosutil.org:443:127.0.0.1'],
        CURLOPT_PROXY => '',
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'CDE Mobile Metrics/3.0',
        CURLOPT_TIMEOUT_MS => 2400,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => http_build_query($hit + ['rec'=>'1', 'apiv'=>'1', 'send_image'=>'0', 'cookie'=>'0']),
    ];
}

function increment(string $metric, bool $v4): bool
{
    global $wpdb;
    $name = ($v4 ? PREFIX_V4 : PREFIX) . (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Madrid')))->format('Ymd') . '_' . $metric;
    // Una fila por día y métrica. No se guarda ningún registro por petición.
    return $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,'1','no')
         ON DUPLICATE KEY UPDATE option_value=CAST(option_value AS UNSIGNED)+1",
        $name
    )) !== false;
}

function countRequest(\WP_REST_Request $request): \WP_REST_Response
{
    $type = strtolower(trim(explode(';', (string)$request->get_header('content-type'))[0]));
    $route = strtolower($request->get_route());
    if (!in_array($route, ['/cde-metrics/v1/count','/cde-metrics/v2/count'], true)) {
        return new \WP_REST_Response(null, 400);
    }
    $v4 = $route === '/cde-metrics/v2/count';
    $hit = decode($request->get_body(), $v4);
    if (!$hit || $type !== 'application/x-www-form-urlencoded' || $request->get_query_params()
        || $request->get_header('authorization') || $request->get_header('cookie')) {
        return new \WP_REST_Response(null, 400);
    }
    $mode = get_option('cde_metrics_mode', 'off');
    $ok = false;
    if (isset($hit['metric']) && in_array($mode, ['basic','both'], true)) {
        $ok = increment($hit['metric'], $v4);
    } elseif (!isset($hit['metric']) && $mode === 'both') {
        $ok = deliver($hit);
    }
    return new \WP_REST_Response(null, $ok ? 204 : 503, ['Cache-Control'=>'no-store']);
}

function summary(string $metric, string $day, int $total, bool $v4 = false): array
{
    $screen = explode('_', $metric)[0];
    $visit = bin2hex(random_bytes(8)); // Identifica el informe, nunca un dispositivo.
    return [
        'idsite'=>$v4 ? '4' : '2','cid'=>$visit,'new_visit'=>'1',
        'url'=>($v4 ? 'https://totales.v4.app.espaciosutil.org/' : 'https://totales.app.espaciosutil.org/') . $screen,
        'e_c'=>'totales_diarios','e_a'=>$metric,'e_n'=>$day,'e_v'=>$total,
    ];
}

function closeDay(): void
{
    closeCounters(PREFIX, false);
    closeCounters(PREFIX_V4, true);
}

function closeCounters(string $prefix, bool $v4): void
{
    global $wpdb;
    $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Madrid'));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like($prefix) . '%'
    ));
    foreach ($rows as $row) {
        $key = $row->option_name;
        $parts = explode('_', substr($key, strlen($prefix)), 2);
        if (count($parts) !== 2 || !preg_match('/^\d{8}$/D', $parts[0])
            || !in_array($parts[1], [...SCREENS, ...CLICKS], true)) {
            continue;
        }
        [$day, $metric] = $parts;
        if ($day >= $today->format('Ymd')) {
            continue;
        }
        $total = (int)$row->option_value;
        // Reclamar el día cerrado una sola vez. No duplicar ante respuestas inciertas.
        if ($wpdb->delete($wpdb->options, ['option_name'=>$key, 'option_value'=>$row->option_value]) !== 1) {
            continue;
        }
        if ($day >= $today->modify('-7 days')->format('Ymd') && $total > 0
            && in_array(get_option('cde_metrics_mode'), ['basic','both'], true)
            && !deliver(summary($metric, $day, $total, $v4))) {
            error_log('CDE: fallo de entrega del total diario ' . $key);
        }
    }
}

add_action('rest_api_init', static function (): void {
    foreach (['cde-metrics/v1', 'cde-metrics/v2'] as $namespace) {
        register_rest_route($namespace, '/count', [
            'methods'=>'POST', 'permission_callback'=>'__return_true',
            'callback'=>__NAMESPACE__ . '\\countRequest',
        ]);
    }
});
add_action(CRON, __NAMESPACE__ . '\\closeDay');
add_action('update_option_cde_metrics_mode', __NAMESPACE__ . '\\schedule');
add_action('add_option_cde_metrics_mode', __NAMESPACE__ . '\\schedule');
function schedule(): void
{
    if (!wp_next_scheduled(CRON)) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', CRON);
    }
}
