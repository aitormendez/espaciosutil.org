<?php

declare(strict_types=1);

ob_start();
require __DIR__ . '/cde-mobile-search.php';
ob_end_clean();
$count = 0;
if (class_exists(\EspacioSutil\Mobile\StoreReview::class)) {
    check(!array_intersect(['publicCourse','publicLesson','publicSearch'], \EspacioSutil\Mobile\StoreReview::ACTIONS), 'el catálogo no se registra en la API de revisión');
}
function wp_parse_url($url) { return parse_url($url); }
function home_url($path) { return "https://example.invalid" . $path; }
function strip_shortcodes($s) { return preg_replace('/\[[^\]]+\]/', '', $s); }
class PublicRequest extends Request
{
    public function __construct(private int $lesson, bool $session, private array $body = []) {
        parent::__construct(999, 'families', $session, '1');
    }
    public function get_url_params() { return ['lessonId'=>$this->lesson]; }
    public function get_json_params() { return $this->body; }
}
$public = static function (string $path, int $lesson=101, bool $session=false, array $body=[]) use ($routes) {
    return $routes['/public/'.$path](new PublicRequest($lesson, $session, $body));
};
$search = static fn($term) => $public('lessons/search', 0, false, ['query'=>$term,'page'=>1])->data;
$detail = 'lessons/(?P<lessonId>[1-9]\d*)';
$posts = array_intersect_key($posts, array_flip([100,101,102,103,104,999]));
$posts[100]->post_title = 'Bloque';
$posts[100]->active_lesson = '0';
$posts[999]->post_password = 'protected';
$posts[103]->post_status = 'draft';
$posts[104]->post_type = 'page';
$posts[101]->rich_excerpt = '<p>La <strong>creación</strong> <a href="https://example.invalid/privado">humana</a></p><img src="privado"><script>privado</script>';
$posts[101]->lesson_subindex_items = '2';
$posts[101]->lesson_subindex_items_0_level = 'Nivel 1';
$posts[101]->lesson_subindex_items_0_title = 'Contexto';
$posts[101]->lesson_subindex_items_1_level = '2';
$posts[101]->lesson_subindex_items_1_title = 'Tradición';
$posts[101]->lesson_subindex_items_1_timecode = '12:34';
$posts[101]->lesson_subindex_items_1_description = 'privado';
$posts[102]->rich_excerpt = '';
$meta = [10=>['04'],20=>['01']];
$topics = [$topic(101,41,'Prueba'),$topic(999,42,'Oculta')];
$member = false;
$course = $public('course')->data;
$lesson = $public($detail)->data;
check(array_column($course['series_groups'],'key') === ['04','01'], 'dos familias en orden');
check(array_column($course['topic_tags'],'id') === [41], 'etiqueta sin una lección pública excluida');
check($lesson['id'] === 101 && array_column($lesson['subindex'],'level') === [1,2], 'ID de ruta y niveles');
check($lesson['introduction'][0]['content'][1]['bold'], 'formato');
check($public($detail,102)->data['introduction'] === [] && $public($detail,102)->data['subindex'] === [],'campos ausentes');
check($course === $public('course',101,true)->data && $lesson === $public($detail,101,true)->data, 'independiente de sesión');
check(array_values(array_filter(array_column($course['nodes'],'lesson_id'))) === [101,102], 'solo lecciones públicas');
check(!preg_match('/privado|study_state|continue_|completion|12:34|timecode|answers|progress|hls_url|post_content|quiz|image/',wp_json_encode([$course,$lesson])), 'salida pública');
foreach ([100,103,104,999,99999] as $id) {
    check($public($detail,$id)->status === 404, 'no abrible');
}
$before = $search('tradicion');
check($before['total'] === 1 && str_contains($before['items'][0]['snippet'],'Tradición'), 'apartado sin tilde');
check($search('creacion humana')['total'] === 1, 'introducción pública');
$posts[101]->post_content = $posts[101]->post_excerpt = 'privado';
$posts[101]->quiz = ['answers'=>'privado'];
check($search('privado')['total'] === 0 && $search('tradicion') === $before, 'ni coincidencia, ni fragmento, ni total');
check($public('course')->data === $course && $public($detail)->data === $lesson, 'revisión solo pública');
foreach ([false=>401,true=>403] as $session=>$status) {
    $write = ['operation_id'=>'cc5e9d76-2819-4234-91b1-25190fa39314','expected_revision'=>0];
    foreach ([
        '/progress/(?P<lessonId>\d+)'=>['media_id'=>'x','media_version'=>'v1','position_seconds'=>1],
        '/lessons/(?P<lessonId>\d+)/completion'=>['viewed'=>true],
        '/lessons/(?P<lessonId>\d+)/quiz/attempt'=>['quiz_version'=>str_repeat('a',64),'action'=>'start','attempt_id'=>null,'question_id'=>null,'selected'=>[]],
    ] as $path=>$payload) {
        check($routes[$path](new PublicRequest(101,(bool) $session,$write + $payload))->status === $status, 'escritura '.$path);
    }
    foreach (['/course','/progress','/lessons/(?P<lessonId>\d+)','/lessons/(?P<lessonId>\d+)/media',
        '/lessons/(?P<lessonId>\d+)/study','/lessons/(?P<lessonId>\d+)/quiz','/lessons/(?P<lessonId>[1-9]\d*)/presentation',
        '/lessons/(?P<lessonId>[1-9]\d*)/presentation/(?P<revision>[a-f0-9]{64})/(?P<page>[1-9]\d{0,2})/(?P<width>[1-9]\d{0,3})'] as $path) {
        check($routes[$path](new Request(101,null,(bool)$session,null))->status === $status, 'privada '.$path);
    }
}
$member = true;
check(searchMobile('privado')->data['total'] === 1, 'el buscador privado conserva el resumen');
check($public('course',101,true)->data === $course, 'mismo catálogo con membresía');
$allowRead = false;
check($public($detail)->status === 429 && $public('course')->headers['Retry-After'] === '900', 'límite');
echo "$count comprobaciones públicas correctas.\n";
