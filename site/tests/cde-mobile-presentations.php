<?php

declare(strict_types=1);

// Sin base de datos. Recorrer rutas, permisos, composición y entrega con dos paquetes reales.
use EspacioSutil\Mobile\API;
use EspacioSutil\Presentations\Package;
use EspacioSutil\Presentations\Service;

require_once __DIR__ . '/fixtures/wp-error.php';
require_once __DIR__ . '/fixtures/mobile-student.php';
function add_action(...$args) {}
function add_filter($name, $fn, ...$args)
{
    $GLOBALS['filters'][$name][] = $fn;
}
function register_rest_route($namespace, $path, $args)
{
    $GLOBALS['routes'][$path] = $args['callback'];
}
function is_wp_error($v)
{
    return $v instanceof WP_Error;
}
function wp_generate_uuid4()
{
    return '00000000-0000-4000-8000-000000000001';
}
function is_ssl()
{
    return true;
}
function get_post($id)
{
    return (object) ['post_status' => 'publish','post_type' => 'cde','post_password' => ''];
}
function get_post_meta($id, $key, $single)
{
    return $GLOBALS['meta'][$id][$key] ?? '';
}
function metadata_exists($type, $id, $key)
{
    return isset($GLOBALS['meta'][$id][$key]);
}
function get_the_title($id)
{
    return "Lección $id";
}
function admin_url($path)
{
    return "https://example.test/$path";
}
function add_query_arg($args, $base)
{
    return $base . '?' . http_build_query($args);
}
function pmpro_hasMembershipLevel($levels, $user)
{
    return $GLOBALS['member'];
}
function pmpro_has_membership_access($id, $user)
{
    return $GLOBALS['granted'];
}
class WP_REST_Response
{
    public array $headers = [];
    public function __construct(public $data, public $status) {}
    public function header($key, $value)
    {
        $this->headers[$key] = $value;
    }
    public function get_status()
    {
        return $this->status;
    }
}
class WP_REST_Request
{
    public function __construct(private $params, private $method) {}
    public function get_header($key)
    {
        return $GLOBALS['session'] ? 'Bearer ' . str_repeat('x', 43) : '';
    }
    public function get_json_params()
    {
        return [];
    }
    public function get_url_params()
    {
        return $this->params;
    }
    public function get_method()
    {
        return $this->method;
    }
}
class TestSchema
{
    public static function ready()
    {
        return true;
    }
}
class TestSessions
{
    public static function user($token)
    {
        return 7;
    }
}
class_alias(TestSchema::class, 'EspacioSutil\Mobile\Schema');
class_alias(TestSessions::class, 'EspacioSutil\Mobile\Sessions');

const WP_CONTENT_DIR = __DIR__ . '/../web/app';
define('CDE_PRESENTATIONS_DIR', sys_get_temp_dir() . '/cde-slides-' . bin2hex(random_bytes(6)));
$member = $session = $granted = true;
$meta = [123 => ['active_lesson' => '1', 'clave_leccion' => 'cde:01:00:0.1']];
foreach (['cde-presentations/package','cde-presentations/service','cde-mobile/access','cde-mobile/presentations','cde-mobile/api'] as $module) {
    require WP_CONTENT_DIR . "/mu-plugins/$module.php";
}
API::register();
$count = 0;
function check($ok, $name)
{
    if (!$ok) {
        throw new RuntimeException($name);
    }
    $GLOBALS['count']++;
}
function requestSlide($path, $method = 'GET')
{
    foreach ($GLOBALS['routes'] as $route => $callback) {
        if (!preg_match("~^$route$~D", $path, $params)) {
            continue;
        }
        $request = new WP_REST_Request($params, $method);
        $result = $callback($request);
        check($result->headers['Cache-Control'] === 'private, no-store' && $result->headers['Vary'] === 'Authorization', 'Privacidad');
        ob_start();
        $served = false;
        foreach ($GLOBALS['filters']['rest_pre_serve_request'] ?? [] as $filter) {
            $served = $filter($served, $result, $request);
        }
        $bytes = ob_get_clean();
        check($served === (($result->headers['Content-Type'] ?? '') === 'image/webp'), 'Solo binario interceptado');
        return [$result, $bytes];
    }
    throw new RuntimeException('Ruta ausente');
}
function packageFor(int $color): array
{
    $img = imagecreatetruecolor(16, 9);
    imagefill($img, 0, 0, $color);
    ob_start();
    imagewebp($img);
    $bytes = ob_get_clean();
    $variant = ['width' => 16,'height' => 9,'bytes' => strlen($bytes),'mime_type' => 'image/webp',
        'sha256' => hash('sha256', $bytes),'path' => 'slides/0001-16.webp'];
    $package = ['schema_version' => 1,'clave_leccion' => 'cde:01:00:0.1','source_sha256' => $variant['sha256'],
        'renderer_version' => 'test','conversion_profile' => 'test','page_count' => 1,
        'slides' => [['page' => 1,'width' => 16,'height' => 9,'variants' => [$variant]]]];
    $rev = $package['revision'] = hash('sha256', Package::canonical($package));
    $dir = Service::directory(123, $rev);
    mkdir($dir . '/slides', 0700, true);
    file_put_contents($dir . '/manifest.json', json_encode($package));
    file_put_contents($dir . '/' . $variant['path'], $bytes);
    return [$rev,$bytes];
}

mkdir(CDE_PRESENTATIONS_DIR, 0700);
try {
    [$a,$first] = packageFor(0x770000);
    [$b,$second] = packageFor(0xffec99);
    $path = '/lessons/123/presentation';
    $lesson = &$meta[123];
    $lesson[Service::META] = $a;
    check(requestSlide($path)[0]->data['available'] === false, 'Desactivada');
    $lesson['lesson_presentation_enabled'] = '1';
    $old = requestSlide($path)[0]->data['presentation'];
    check($old['page_count'] === 1 && $old['revision'] === $a, 'Paquete importado');
    $lesson['lesson_presentation_slides'] = 2;
    $lesson['lesson_presentation_slides_0_image'] = "$b:1";
    $lesson['lesson_presentation_slides_1_image'] = "$a:1";
    $model = requestSlide($path)[0]->data;
    $slides = $model['presentation']['slides'];
    $url = $slides[0]['sources'][0]['url'];
    check($model['available'] && $model['lesson_id'] === 123 && $model['presentation']['page_count'] === 2, 'Manifiesto');
    check(!str_contains(json_encode($model), $a) && !str_contains(json_encode($model), $b), 'No se exponen paquetes');
    check(str_contains(Service::model(123, Service::presentation(123), false)['presentation']['slides'][0]['sources'][0]['url'], 'admin-post.php'), 'URL web conservada');
    check(requestSlide($old['slides'][0]['sources'][0]['url'])[0]->status === 409, 'Composición anterior');
    [$response,$body] = requestSlide($url);
    check($response->status === 200 && $response->data === null && $body === $second && (int) $response->headers['Content-Length'] === strlen($body), 'WebP exacto');
    check(requestSlide($url, 'HEAD')[1] === '', 'HEAD sin cuerpo');
    check(requestSlide($slides[1]['sources'][0]['url'])[1] === $first, 'Orden editorial');
    check(requestSlide(dirname($url) . '/32')[0]->status === 404, 'Variante ausente');
    foreach ([$url,$path] as $route) {
        $session = false;
        check(requestSlide($route)[0]->status === 401, 'Sesión obligatoria');
        $session = true;
        $member = false;
        check(requestSlide($route)[0]->status === 403, 'Membresía obligatoria');
        $member = true;
        $granted = false;
        check(requestSlide($route)[0]->status === 403, 'Acceso individual');
        $granted = true;
        $lesson['active_lesson'] = '0';
        check(requestSlide($route)[0]->status === 404, 'Lección retirada');
        $lesson['active_lesson'] = '1';
    }
    $lesson['lesson_presentation_slides'] = 0;
    check(requestSlide($path)[0]->data['presentation'] === null && requestSlide($url)[0]->status === 404, 'Vaciada sin recuperar el paquete');
    $lesson['lesson_presentation_slides'] = 2;
    file_put_contents(Service::directory(123, $b) . '/slides/0001-16.webp', 'invalid');
    check(requestSlide($url)[0]->status === 503, 'Variante dañada');
    $lesson['lesson_presentation_slides_0_image'] = 'rota';
    check(requestSlide($path)[0]->status === 503, 'Referencia rota');
    echo "$count comprobaciones de presentaciones móviles correctas.\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(CDE_PRESENTATIONS_DIR, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir(CDE_PRESENTATIONS_DIR);
}
