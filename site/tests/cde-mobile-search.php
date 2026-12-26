<?php

declare(strict_types=1);

// Reutilizar la sesión simulada, el catálogo y los permisos del test del curso.
ob_start();
require __DIR__ . '/cde-mobile-families.php';
ob_end_clean();
require $mu . 'cde-mobile/study.php';
require $mu . 'cde-mobile/search.php';
$count = 0;

class SearchRequest extends Request
{
    public function __construct(private array $body, bool $session)
    {
        parent::__construct(0, null, $session, null);
    }
    public function get_json_params() { return $this->body; }
}

function rest_validate_value_from_schema($body, $schema, $key)
{
    if (isset($schema['properties']['operation_id'])) {
        return !array_diff($schema['required'], array_keys($body)) ? true : new WP_Error('invalid');
    }
    check($schema['required'] === ['query', 'page'], 'Esquema de búsqueda');
    return isset($body['query'], $body['page']) && is_string($body['query'])
        && mb_strlen($body['query']) >= $schema['properties']['query']['minLength']
        && mb_strlen($body['query']) <= $schema['properties']['query']['maxLength']
        && is_int($body['page']) && $body['page'] >= $schema['properties']['page']['minimum']
        ? true : new WP_Error('invalid');
}

function searchMobile($query, $page = 1, $session = true)
{
    return $GLOBALS['routes']['/lessons/search'](new SearchRequest(compact('query', 'page'), $session));
}

foreach ($posts as $id => $post) {
    $post->post_content = in_array($id, [999, 100]) ? 'Oculto' : '';
    $post->post_excerpt = '';
}
$posts[101]->post_title = 'Planteamiento general · Qué es la realidad';
$posts[101]->post_content = '<p>La conciencia creadora y el <strong>camuflaje</strong> perceptivo explican la creación de la realidad.</p>';
$posts[102]->post_title = 'El corazón, lugar de nacimiento de lo nuevo';
$posts[102]->rich_excerpt = '<p>La creación de la realidad se explora desde la unión de la mente y el corazón.</p>';
$posts[103]->post_title = 'Creación y realidad';
$posts[104]->post_title = 'Creación de la realidad';
$posts[104]->post_excerpt = '<p>Las enseñanzas de Seth.</p>';
$posts[104]->post_content = '<!-- oculto --><script>oculto</script><iframe>oculto</iframe><ul><li>Práctica</li></ul>';
foreach (['post_password'=>'clave', 'post_status'=>'draft', 'post_type'=>'post'] as $field=>$value) {
    $id = 200 + count($posts);
    $posts[$id] = clone $posts[999];
    $posts[$id]->ID = $id;
    $posts[$id]->$field = $value;
}
check(searchMobile('Seth', 1, false)->status === 401, 'Sesión obligatoria');
$member = false;
check(searchMobile('Seth')->status === 403, 'Membresía obligatoria');
$member = true;
foreach (['a', '  ', 'de la', str_repeat('á', 121), ['texto']] as $invalid) {
    check(searchMobile($invalid)->status === 422, 'Texto inválido');
}
check(searchMobile('Seth', 0)->status === 422, 'Página inválida');
check(searchMobile('oculto')->data === ['total'=>0, 'page'=>1, 'items'=>[]], 'Sin fugas de datos ni de recuentos');
$response = searchMobile('CREACIÓN de la realidad');
check($response->status === 200 && $response->headers['Cache-Control'] === 'private, no-store'
    && $response->headers['Vary'] === 'Authorization', 'Privacidad');
check($response->data === searchMobile(' creacion    de la REALIDAD ')->data, 'Acentos y espacios');
check(array_column($response->data['items'], 'lesson_id') === [104,103,101,102], 'Relevancia, orden y deduplicación');
check($response->data['items'][0]['snippet'] === null && str_contains($response->data['items'][3]['snippet'], 'unión'), 'Título e introducción');
check(searchMobile('Seth')->data['total'] === 1, 'Extracto');
check(searchMobile('practica')->data['total'] === 1, 'Listas');
check(searchMobile('ensenanzas')->data['total'] === 0, 'Distinguir la eñe');
check(searchMobile('general camuflaje')->data['total'] === 1, 'Términos repartidos entre título y resumen');
$fragment = searchMobile('camuflaje perceptivo')->data;
check($fragment['total'] === 1 && $fragment['items'][0]['lesson_id'] === 101
    && str_contains($fragment['items'][0]['snippet'], 'camuflaje perceptivo'), 'Lección de profundización y texto plano');
$examples = [];
foreach (['creación de la realidad','camuflaje perceptivo','seth','arrecife','ra'] as $query) {
    $examples[$query] = searchMobile($query)->data;
}
for ($i=300; $i<313; ++$i) {
    $posts[$i] = clone $posts[101];
    $posts[$i]->ID = $i;
    $posts[$i]->post_content = str_repeat('para áé ', 99) . 'Ra, luz interior. ' . str_repeat('ö ', 100);
}
$one = searchMobile('luz')->data;
$two = searchMobile('luz', 2)->data;
check($one['total'] === 13 && count($one['items']) === 10 && count($two['items']) === 3, 'Páginas de diez');
check(array_column(array_merge($one['items'], $two['items']), 'lesson_id') === range(300,312), 'Orden estable sin duplicados');
check(searchMobile('luz', 3)->data['items'] === [], 'Fin de lista');
check(mb_strlen($one['items'][0]['snippet']) <= 200 && str_contains($one['items'][0]['snippet'], 'luz'), 'Fragmento largo');
$short = searchMobile('Ra')->data;
check($short['total'] === 13 && str_contains($short['items'][0]['snippet'], 'Ra,'), 'Ra como palabra y fragmento lejos de para');
check(searchMobile('rá luz')->data['total'] === 13, 'Término corto combinado');
$posts[102]->post_title = 'Para explorar la obra de «Ra»';
check(searchMobile('ra')->data['items'][0] === ['lesson_id'=>102,'snippet'=>null], 'Ra entre comillas en el título');
check(searchMobile('creaci')->data['total'] === 4, 'Mantener búsqueda parcial de términos largos');
echo ($argv[1] ?? '') === '--json' ? wp_json_encode($examples) : "$count comprobaciones de búsqueda correctas.\n";
