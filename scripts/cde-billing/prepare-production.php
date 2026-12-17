<?php
/** wp eval-file scripts/cde-billing/prepare-production.php [apply] */
if (!defined('WP_CLI') || !WP_CLI || !defined('WP_ENV') || WP_ENV !== 'production') {
    throw new RuntimeException('Sólo WP-CLI de producción.');
}
$mode = $args[0] ?? 'check';
if (!in_array($mode, ['check', 'apply'], true)) {
    throw new RuntimeException('Modo desconocido. Usa check o apply.');
}
$base = __DIR__ . '/../../site/web/app/mu-plugins/cde-mobile/';
// Bedrock despliega site/ como raíz; resolver también desde scripts/ en esa raíz.
if (!is_dir($base)) {
    $base = ABSPATH . '../app/mu-plugins/cde-mobile/';
}
require_once $base . 'installation.php';
\EspacioSutil\Mobile\Installation::validate(true, WP_ENV, gethostname(), 'production:espaciosutil.org', home_url('/'));
global $wpdb;
$report = [
    'environment' => WP_ENV,
    'host' => gethostname(),
    'api_disabled' => getenv('CDE_MOBILE_ENABLED') !== '1' && !is_file(getenv('CDE_MOBILE_ACTIVATION_FILE') ?: ''),
    'usermeta_innodb' => $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $wpdb->usermeta)) === 'InnoDB',
    'sodium' => extension_loaded('sodium'),
    'proc_open' => function_exists('proc_open'),
    'tables' => $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'cde_mobile_') . '%')),
    'mobile_schema' => get_option('cde_mobile_schema'),
    'billing_schema' => get_option('cde_mobile_billing_schema'),
];
$configFile = getenv('CDE_BILLING_CONFIG_FILE');
$config = [];
if ($configFile) {
    if (!is_readable($configFile)) throw new RuntimeException('Configuración privada ilegible.');
    $config = json_decode(file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($config)) throw new RuntimeException('Configuración privada inválida.');
}
$report['providers_disabled'] = true;
foreach (['google','apple','stripe'] as $provider) {
    if (!empty($config[$provider]['enabled']) || !empty($config[$provider]['notifications_enabled'])) $report['providers_disabled'] = false;
}
foreach (['api_disabled','usermeta_innodb','sodium','proc_open','providers_disabled'] as $check) {
    if (!$report[$check]) throw new RuntimeException('Precondición incumplida: ' . $check);
}
if ($mode === 'apply') {
    \EspacioSutil\Mobile\Installation::assertAllowed();
    // La huella acredita integridad, no sustituye una prueba previa de restauración.
    require_once $base . 'storage.php';
    require_once $base . 'membership.php';
    \EspacioSutil\Mobile\Schema::install();
    \EspacioSutil\Mobile\Membership::install();
    $report['installed'] = \EspacioSutil\Mobile\Schema::ready() && \EspacioSutil\Mobile\Membership::ready();
    $report['reconcile_scheduled'] = (bool) wp_next_scheduled('cde_mobile_reconcile_memberships');
    if (!$report['installed'] || !$report['reconcile_scheduled']) throw new RuntimeException('Instalación incompleta.');
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
