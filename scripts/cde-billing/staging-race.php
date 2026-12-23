<?php
/** Run with wp eval-file in staging. Launch three independent WP-CLI processes on one temporary account. */
use EspacioSutil\Mobile\Membership;
use EspacioSutil\Mobile\SharedTrial;

if (WP_ENV !== 'staging' || gethostname() !== 'espacio-sutil-staging' || !defined('WP_CLI') || !WP_CLI) {
    throw new RuntimeException('Solo staging CLI');
}
add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
add_filter('pre_http_request', static fn() => new WP_Error('disabled', 'Sin conexiones externas'), PHP_INT_MAX);
$worker = getenv('CDE_TEST_WORKER');
if ($worker !== false) {
    $dir = getenv('CDE_TEST_RACE');
    $user = (int) file_get_contents($dir . '/account');
    if ($user < 1 || get_userdata($user)->user_login !== basename($dir)) {
        throw new RuntimeException('Cuenta no sintética');
    }
    putenv('CDE_BILLING_CONFIG_FILE=' . $dir . '/config');
    putenv('CDE_BILLING_PYTHON=/usr/bin/false');
    putenv('CDE_BILLING_VERIFIER=' . $dir . '/config');
    wp_set_current_user($user);
    touch($dir . '/ready-' . $worker);
    $deadline = time() + 15;
    while (!file_exists($dir . '/start') && time() < $deadline) {
        usleep(10000);
    }
    if (!file_exists($dir . '/start')) {
        throw new RuntimeException('Tiempo agotado');
    }
    if ($worker === 'web') {
        $ok = SharedTrial::webCheck(true, pmpro_getLevel(11), true);
    } else {
        $intent = Membership::intent($user, ['provider'=>'google','protocol'=>2,'product_id'=>'synthetic.month',
            'base_plan_id'=>'month','offer_id'=>'prueba-7-dias']);
        $ok = !is_wp_error($intent);
        if (!$ok && $intent->get_error_code() !== 'purchase_in_progress') {
            throw new RuntimeException('Fallo al comprobar la reserva');
        }
    }
    file_put_contents($dir . '/result-' . $worker, $ok ? '1' : '0');
    return;
}
$dir = sys_get_temp_dir() . '/cde_race_' . strtolower(wp_generate_password(14, false));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Directorio temporal');
}
$user = null;
$children = [];
try {
    $user = wp_insert_user(['user_login'=>basename($dir),'user_email'=>basename($dir).'@example.invalid',
        'role'=>'subscriber','user_pass'=>wp_generate_password(32, false)]);
    if (!is_int($user) || $user <= 0) {
        throw new RuntimeException('Cuenta temporal');
    }
    file_put_contents($dir . '/account', (string) $user);
    file_put_contents($dir . '/config', json_encode(['google'=>['enabled'=>true,'sales_enabled'=>true,
        'environment'=>'sandbox','package_id'=>'org.example.synthetic','service_account_file'=>$dir.'/config',
        'products'=>['synthetic.month'=>['level_id'=>11,'base_plan_id'=>'month','billing_period'=>'P1M','trial_offer_id'=>'prueba-7-dias']]]]));
    $script = realpath($args[0] ?? '');
    if (!$script || basename($script) !== 'staging-race.php') {
        throw new RuntimeException('Indica la ruta de staging-race.php también como argumento');
    }
    putenv('CDE_TEST_RACE=' . $dir);
    foreach (['web','app1','app2'] as $name) {
        putenv('CDE_TEST_WORKER=' . $name);
        $command = ['/usr/bin/wp','--exec=define("WPMU_PLUGIN_DIR",getenv("CDE_MU_TEST"));','eval-file',$script];
        $children[$name] = proc_open($command, [0=>['file','/dev/null','r'],1=>['file',$dir.'/log-'.$name,'a'],2=>['redirect',1]], $pipes);
    }
    $deadline = time() + 15;
    while (count(glob($dir . '/ready-*')) < 3 && time() < $deadline) {
        usleep(10000);
    }
    if (count(glob($dir . '/ready-*')) !== 3) {
        throw new RuntimeException('No arrancaron los tres procesos');
    }
    touch($dir . '/start');
    $granted = 0;
    foreach ($children as $name => $process) {
        if (proc_close($process) !== 0 || !file_exists($dir . '/result-' . $name)) {
            throw new RuntimeException('Proceso fallido ' . $name);
        }
        $granted += (int) file_get_contents($dir . '/result-' . $name);
    }
    if ($granted !== 1 || !SharedTrial::reservation($user) || SharedTrial::used($user)) {
        throw new RuntimeException('Reserva o prueba incorrecta');
    }
    echo wp_json_encode(['clients'=>3,'authorized'=>$granted,'trial_used'=>false,'store_calls'=>0]) . "\n";
} finally {
    foreach ($children as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    if (is_int($user) && $user > 0) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($user);
    }
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
