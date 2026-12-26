<?php
/** From site/, via wp --skip-themes --skip-plugins eval 'require "/path/to/this/file";'. */
declare(strict_types=1);

use EspacioSutil\Mobile\API;
use EspacioSutil\Mobile\PublicLessons;
use EspacioSutil\Mobile\Schema;

if (!defined('WP_CLI') || !WP_CLI || !defined('WP_ENV') || WP_ENV !== 'development' || DB_HOST !== '127.0.0.1') {
    throw new RuntimeException('Solo desarrollo local.');
}
global $wpdb;
$base = dirname(__DIR__) . '/web/app/mu-plugins/cde-mobile/';
foreach (['access', 'storage', 'study', 'families', 'search', 'api'] as $name) {
    $class = ['storage'=>'Schema', 'families'=>'MobileFamilies', 'search'=>'LessonSearch'][$name] ?? ucfirst($name);
    if (!class_exists('EspacioSutil\\Mobile\\' . $class)) {
        require_once $base . $name . '.php';
    }
}
if (realpath((new ReflectionClass(API::class))->getFileName()) !== realpath($base . 'api.php')) {
    throw new RuntimeException('Otra versión de la API está cargada.');
}
register_post_type('cde', ['public'=>true, 'hierarchical'=>true]);
register_taxonomy('serie_cde', 'cde', ['hierarchical'=>true]);
register_taxonomy('etiqueta_cde', 'cde');
$_SERVER['HTTPS'] = 'on';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
add_filter('pre_option_cde_mobile_schema', static fn() => '1');
add_filter('pre_http_request', static fn() => new WP_Error('blocked'), PHP_INT_MAX);
// Cargar solo el lector de campos de familias tras bloquear peticiones externas.
if (!function_exists('get_field') && is_file(WP_PLUGIN_DIR . '/advanced-custom-fields-pro/acf.php')) {
    require_once WP_PLUGIN_DIR . '/advanced-custom-fields-pro/acf.php';
    acf_init();
}
$limits = Schema::table('limits');
Schema::query("CREATE TEMPORARY TABLE $limits (bucket char(64) PRIMARY KEY,hits int,expires bigint)");
$checks = 0;
$check = static function (bool $ok, string $test) use (&$checks) {
    ++$checks;
    if (!$ok) {
        throw new RuntimeException($test);
    }
};
$read = static function (string $path, int $status = 200, ?array $body = null, bool $bearer = false) use ($check) {
    $request = new WP_REST_Request($body === null ? 'GET' : 'POST', '/cde-mobile/v1' . $path);
    if ($body !== null) {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($body));
    }
    if ($bearer) {
        $request->set_header('Authorization', 'Bearer ignored');
    }
    $r = rest_do_request($request);
    $check($status === $r->get_status(), $path . ' HTTP ' . $r->get_status());
    $check(($r->get_headers()['Cache-Control'] ?? '') === 'private, no-store', 'caché');
    $data = $r->get_data();
    $check(!preg_match('/"(study_state|continue_lesson_id|completion|post_content|quiz|media|hls_url|timecode|anchor|progress|presentation)"\s*:/', wp_json_encode($data)), 'campo privado');
    return $data;
};
$expected = $wpdb->get_col("SELECT p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON p.ID=m.post_id WHERE p.post_type='cde' AND p.post_status='publish' AND p.post_password='' AND m.meta_key='active_lesson' AND m.meta_value='1' ORDER BY p.ID");
$course = $read('/public/course');
$check($course === $read('/public/course', 200, null, true), 'identidad');
$ids = array_values(array_filter(array_column($course['nodes'], 'lesson_id')));
sort($ids);
$check(count($ids) > 0 && $ids === array_map('intval', $expected), 'inventario');
$details = [];
foreach ($ids as $id) {
    $detail = $read('/public/lessons/' . $id);
    $check($detail['id'] === $id && $detail['title'] !== '', 'ficha');
    $check(count($detail['subindex']) === (int) get_post_meta($id, 'lesson_subindex_items', true), 'apartados ' . $id);
    $details[$id] = $detail;
}
$read('/public/lessons/999999999', 404);
foreach ($course['nodes'] as $node) {
    if ($node['kind'] === 'container') {
        $read('/public/lessons/' . substr($node['id'], 7), 404);
        break;
    }
}
$id = $ids[0];
foreach (['/course', '/progress', "/lessons/$id", "/lessons/$id/study", "/lessons/$id/media", "/lessons/$id/quiz", "/lessons/$id/presentation", "/lessons/$id/presentation/" . str_repeat('a',64) . '/1/480'] as $path) {
    $read($path, 401);
}
$search = ['query'=>'Urantia','page'=>1];
$read('/lessons/search',401,$search);
$read('/public/lessons/search',422,['query'=>'de','page'=>1]);
$read('/public/lessons/search',422,$search+['user_id'=>1]);
$start = microtime(true);
$page = $read('/public/lessons/search',200,$search);
$ms = round((microtime(true)-$start)*1000);
$check($page['total'] > 0 && count($page['items']) <= 10, 'búsqueda');
$check($page === $read('/public/lessons/search',200,$search,true), 'página');
$check($read('/public/lessons/search',200,['query'=>'Urantia','page'=>999])['items'] === [],'fuera de rango');
$check(!PublicLessons::active((object)['post_type'=>'cde','post_status'=>'draft']), 'borrador');
$check(!PublicLessons::active((object)['post_type'=>'cde','post_status'=>'publish','post_password'=>'example']), 'contraseña');
$check(!PublicLessons::active((object)['post_type'=>'page']), 'otro tipo');
$output = getenv('CDE_PUBLIC_FIXTURE_DIR');
if ($output && realpath($output) && str_starts_with(realpath($output), '/private/tmp/cde-publico-local.')) {
    file_put_contents($output.'/public.json',wp_json_encode(['course'=>$course,'lessons'=>$details,'search'=>$page],JSON_UNESCAPED_UNICODE));
}
Schema::query("UPDATE $limits SET hits=500");
$read('/public/course',429);
$read('/public/lessons/search',429,$search);
echo wp_json_encode(['checks'=>$checks,'lessons'=>count($ids),'families'=>count($course['series_groups']??[]),'tags'=>count($course['topic_tags']??[]),'results'=>$page['total'],'search_ms'=>$ms]) . PHP_EOL;
