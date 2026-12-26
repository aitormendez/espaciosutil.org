<?php

declare(strict_types=1);

// Real dispatch, access checks, tree, resolver and presentation. No WordPress DB or HTTP.
use EspacioSutil\Mobile\API;

require_once __DIR__ . '/fixtures/wp-error.php';
require_once __DIR__ . '/fixtures/mobile-student.php';
const ARRAY_A = 'ARRAY_A';
function add_action(...$a) {}
function add_filter(...$a) {}
function register_rest_route($ns, $path, $args) { $GLOBALS['routes'][$path] = $args['callback']; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_json_encode($v) { return json_encode($v, JSON_THROW_ON_ERROR); }
function wp_generate_uuid4() { return 'example'; }
function is_ssl() { return true; }
function absint($value) { return abs((int)$value); }
function get_field(...$a) { return $GLOBALS['catalog']; }
function get_terms($args) { return $GLOBALS['terms']; }
function get_term($id, $tax) { return $GLOBALS['terms'][$id] ?? null; }
function get_term_meta($id, ...$args) { return $GLOBALS['meta'][$id] ?? []; }
function get_posts($args) { return $GLOBALS['posts']; }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_meta($id, $key, $single) { return $key === 'active_lesson' && $id !== 100 ? '1' : ($GLOBALS['posts'][$id]->$key ?? ''); }
function get_the_title($id) { return $GLOBALS['posts'][$id]->post_title ?? "Lección $id"; }
function wp_strip_all_tags($s) { return strip_tags($s); }
function get_post_ancestors($post) { return $post->post_parent ? [$post->post_parent] : []; }
function wp_get_object_terms($id, ...$args) {
    if (($args[0] ?? null) === 'etiqueta_cde') {
        $GLOBALS['tagReads'][] = [$id, $args[1]['fields']];
        return $GLOBALS['topics'];
    }
    return $GLOBALS['assign'][$id] ?? [];
}
function wp_get_post_terms($id, $tax) { return array_map(fn($n) => get_term($n, $tax), wp_get_object_terms($id)); }
function get_ancestors($id, $tax) { return $id === 11 ? [10] : []; }
function pmpro_hasMembershipLevel($levels, $user) { return $GLOBALS['member']; }
function pmpro_has_membership_access($id, $user) { return $id !== 999 && !($user === 2 && $id === 102); }
function get_post_type($id) { return 'attachment'; }
function get_post_mime_type($id) { return 'image/svg+xml'; }
function get_theme_file_path($path) { return __DIR__ . '/../web/app/themes/sage/' . $path; }
function wp_get_upload_dir() { return ['basedir' => dirname(__DIR__, 2) . '/docs/familias/iconos']; }
function get_attached_file($id, $raw) { return $GLOBALS['iconFile']; }
class WP_REST_Response {
    public array $headers = [];
    public function __construct(public $data, public $status) {}
    public function header($name, $value) { $this->headers[$name] = $value; }
}
class Request {
    public function __construct(private $id, private $include, private $session, private $tags) {}
    public function get_header($key) { return $this->session ? 'Bearer ' . str_repeat('x', 43) : ''; }
    public function get_param($key) { return $key === 'lessonId' ? $this->id : null; }
    public function get_json_params() { return []; }
    public function get_query_params() { return ['include' => $this->include, 'tags' => $this->tags]; }
}
class TestSchema {
    public static function ready() { return true; }
    public static function table($key) { return 'revisions'; }
}
class TestSessions {
    public static function user($token) { return 1; }
    public static function limit($key, $max) { return $GLOBALS['allowRead'] ?? true; }
}
class TestProgress {
    public static function completion($user, $id) { return ['viewed'=>false, 'revision'=>0, 'updated_at'=>null]; }
}
foreach (['Schema','Sessions','Progress'] as $name) {
    class_alias('Test' . $name, 'EspacioSutil\\Mobile\\' . $name);
}
$wpdb = new class {
    public $usermeta = 'usermeta', $last_error = '';
    public function prepare($sql, ...$args) { return $sql; }
    public function get_results($sql, $mode) {
        return str_contains($sql, 'FROM revisions') ?
            [['resource'=>'p:lesson:101', 'revision'=>1, 'updated_at'=>'2026-12-01 10:00:00']] : [];
    }
};
$mu = __DIR__ . '/../web/app/mu-plugins/';
require $mu . 'cde-families/families.php';
foreach (['access', 'media', 'families', 'api'] as $part) { require $mu . "cde-mobile/$part.php"; }
API::register();
function readMobile($id=0, $include='families', $session=true, $tags=null) {
    $callback = $GLOBALS['routes'][$id ? '/lessons/(?P<lessonId>\d+)' : '/course'];
    return $callback(new Request($id, $include, $session, $tags));
}
$count = 0;
function check($ok, $name) {
    if (!$ok) { throw new RuntimeException($name); }
    $GLOBALS['count']++;
}
$member = true;
$catalog = [
    ['codigo'=>'04','nombre'=>'Síntesis','color_fondo'=>'#ee2700','color_texto'=>'black','icono'=>97],
    ['codigo'=>'03','nombre'=>'Vacía'],
    ['codigo'=>'01','nombre'=>'Revelaciones'],
];
$meta = [10=>['04'], 20=>['01'], 30=>['04'], 50=>['03']];
foreach ([10,11,20,30,40,50] as $i) {
    $terms[$i] = (object)['term_id'=>$i,'parent'=>$i===11 ? 10 : 0,'name'=>"Serie $i",'slug'=>"serie-$i",'term_order'=>$i];
}
$assign = [100=>[11], 101=>[], 102=>[20], 103=>[30], 104=>[40], 999=>[50]];
foreach ($assign as $id=>$a) {
    $posts[$id] = (object)['ID'=>$id,'post_status'=>'publish','post_type'=>'cde','post_password'=>'',
        'post_parent'=>$id===101 ? 100 : 0,'menu_order'=>$id,'post_modified_gmt'=>'2026-11-17'];
}
$files = glob(wp_get_upload_dir()['basedir'] . '/*.svg');
check(count($files) === 11, 'Catálogo gráfico');
foreach ($files as $iconFile) {
    $icon = readMobile()->data['series_groups'][0]['icon'] ?? null;
    check($icon && !str_contains(json_encode($icon), '<') && count($icon['view_box']) === 4, basename($iconFile));
}
$plain = readMobile(0, null)->data;
$course = readMobile()->data;
$lesson = readMobile(101)->data;
$groups = $course['series_groups'];
check(readMobile(0, 'other')->data === $plain && !isset($plain['series_groups']), 'Opt-in');
check(!array_key_exists('family_context', readMobile(101, null)->data), 'Detalle anterior');
check($course['nodes'] === $plain['nodes'] && $course['continue_lesson_id'] === 101, 'Árbol y continuidad');
check(array_column($groups,'key') === ['04','01','unassigned'], 'Orden editorial y poda');
check($groups[0]['series_node_ids'] === ['term:10','term:30'], 'Orden interno');
check(!in_array('term:50', array_column($course['nodes'],'id'), true), 'Serie sin acceso');
check($groups[2]['code'] === null && $groups[2]['background_color'] === '#abc500', 'Otras series');
check($lesson['family_context'] === ['series_node_id'=>'term:10','group_key'=>'04']
    && $lesson['family_context'] === $course['continue_family'], 'Herencia por contenedor');
check(readMobile(104)->data['family_context'] === null, 'Guía');
check(readMobile(999)->status === 403 && readMobile(0, 'families', false)->status === 401, 'Acceso individual y sesión');
$member = false;
check(readMobile()->status === 403 && readMobile(101)->status === 403, 'Membresía');
$member = true;
// Las etiquetas del curso solo se consultan después de autenticar y podar el índice.
check(empty($tagReads) && !isset($course['topic_tags']), 'Compatibilidad sin etiquetas');
check(readMobile(0, 'families', false, '1')->status === 401, 'Etiquetas sin sesión');
$member = false;
check(readMobile(0, 'families', true, '1')->status === 403 && empty($tagReads), 'Etiquetas sin membresía');
$member = true;
$topic = fn($lesson, $id, $name) => (object)[
    'taxonomy'=>'etiqueta_cde', 'object_id'=>(string)$lesson, 'term_id'=>$id,
    'name'=>$name, 'description'=>'<p>Texto &amp; contexto.</p>',
];
$topics = [$topic(102, 41, 'Conciencia'), $topic(101, 41, 'Conciencia'), $topic(101, 41, 'Conciencia'),
    $topic(999, 43, 'Privada'), $topic(100, 44, 'Contenedor'), $topic(101, 42, 'Realidad'), $topic(104, 45, ' ')];
$result = readMobile(0, 'families', true, '1');
$tagged = $result->data;
check($result->headers['Cache-Control'] === 'private, no-store' && $result->headers['Vary'] === 'Authorization', 'Respuesta privada');
check($tagReads === [[[101,102,103,104], 'all_with_object_id']], 'Una consulta solo con lecciones autorizadas');
check($tagged['topic_tags'] === [
    ['id'=>41,'name'=>'Conciencia','description'=>'Texto & contexto.','lesson_ids'=>[101,102]],
    ['id'=>42,'name'=>'Realidad','description'=>'Texto & contexto.','lesson_ids'=>[101]],
], 'Asignaciones directas entre series, texto plano y sin duplicados');
$other = API::course(2, true, true);
check($other['topic_tags'][0]['lesson_ids'] === [101], 'El mismo tema respeta el acceso de otra cuenta');
check($tagged['series_groups'] === $groups && $tagged['nodes'] === $course['nodes'], 'Familias e índice intactos');
check(readMobile(0, null, true, '1')->data['topic_tags'] === $tagged['topic_tags'], 'Sin extensión de familias');
check(readMobile(0, 'families', true, ['1'])->data === $course, 'Parámetro inválido');
$topics[0]->description = 'Otro texto';
check(readMobile(0, 'families', true, '1')->data['revision'] !== $tagged['revision'], 'Cambio editorial');
$topics = [];
check(readMobile(0, 'families', true, '1')->data['topic_tags'] === [], 'Sin etiquetas');
$topics = new WP_Error('invalid_taxonomy', 'Sin taxonomía', []);
check(readMobile(0, 'families', true, '1')->data === $course, 'Fallo opcional sin perder familias');
$assign[101] = [30];
check(readMobile(101)->data['family_context'] === null && readMobile()->data['continue_family'] === null, 'Dos raíces de la misma familia');
$assign[101] = [];
$iconFile = __FILE__;
check(readMobile()->data['series_groups'][0]['icon'] === null, 'Fuera de Medios');
check(readMobile()->data['revision'] !== $course['revision'], 'Cambio de icono');
$iconFile = end($files);
$catalog[0]['nombre'] = 'Otro nombre';
check(readMobile()->data['revision'] !== $course['revision'] && readMobile(0, null)->data === $plain, 'Revisión editorial aislada');
$meta[10] = ['otras-principales'];
check(readMobile(101)->data['family_context']['group_key'] === 'otras-principales', 'Histórica');
foreach (['espirituales-esenciales','otras-principales','otras-espirituales','informacion-complementaria'] as $oldKey) {
    $meta[10] = [$oldKey];
    $historical = array_column(readMobile()->data['series_groups'], null, 'key')[$oldKey];
    check($historical['icon']['stroke_width'] === 0.0 && $historical['code'] === null, $oldKey);
}
$meta = [];
check(readMobile()->data['series_groups'][0]['background_color'] === null, 'Grupo único neutro');
echo isset($argv[1]) && $argv[1] === '--json'
    ? wp_json_encode(['Course'=>$course,'tagged'=>$tagged,'Lesson'=>$lesson,'plain'=>$plain])
    : "$count comprobaciones de familias y etiquetas móviles correctas.\n";
