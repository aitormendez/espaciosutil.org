<?php
declare(strict_types=1);

function add_action(...$ignored): void {}
require $argv[1] ?? __DIR__.'/../web/app/mu-plugins/espaciosutil-cde-metrics.php';

use function EspacioSutil\Metrics\decode;
use function EspacioSutil\Metrics\summary;
use const EspacioSutil\Metrics\EVENTS;
use const EspacioSutil\Metrics\SCREENS;
use const EspacioSutil\Metrics\CLICKS;

function check(bool $ok): void {
    if (!$ok) throw new RuntimeException('Fallo de contrato');
}

foreach ([...SCREENS,...CLICKS] as $metric) {
    check(decode("metric=$metric") === ['metric'=>$metric]);
    check(decode("metric=$metric&_id=aaaaaaaaaaaaaaaa") === null);
    check(decode("metric=$metric&metric=$metric") === null);
    $hit = summary($metric, '20261223', 27);
    check($hit['idsite'] === '2' && $hit['e_v'] === 27 && $hit['e_n'] === '20261223');
}
foreach (['metric=compra','metric=leccion_123','metric=alumno','metric=curso&uid=1','metric=curso&','metric=curso%0A'] as $bad) {
    check(decode($bad) === null);
}
$base = ['idsite'=>'3','apiv'=>'1','rec'=>'1','notice'=>'v3','_id'=>'aaaaaaaaaaaaaaaa','dimension1'=>'ios','dimension2'=>'1.0.0'];
foreach (SCREENS as $screen) {
    $hit = $base + ['action_name'=>$screen,'url'=>'https://app.espaciosutil.org/'.$screen];
    check(decode(http_build_query($hit))['cid'] === $base['_id']);
    foreach (['idsite'=>'1','url'=>'https://otro.test','uid'=>'1','notice'=>'v2','_id'=>'123','dimension1'=>'otro','dimension2'=>'email','token_auth'=>'abc','e_n'=>'otro'] as $key=>$value) {
        check(decode(http_build_query([$key=>$value]+$hit)) === null);
    }
}
foreach (EVENTS as $event=>$names) {
    [$category,$action] = explode('/', $event);
    $hit = $base + ['e_c'=>$category,'e_a'=>$action];
    foreach ($names ?: [null] as $name) {
        $p = decode(http_build_query($hit + ['e_n'=>$name]));
        check($p['idsite'] === '3' && $p['e_a'] === $action && !isset($p['notice']));
    }
    check(decode(http_build_query($hit + ['e_n'=>'respuesta privada'])) === null);
}
echo "Contrato correcto\n";

$options = \EspacioSutil\Metrics\localTransport(summary('indice', '20261223', 3));
check($options[CURLOPT_RESOLVE] === ['matomo.espaciosutil.org:443:127.0.0.1']);
check($options[CURLOPT_SSL_VERIFYHOST] === 2 && $options[CURLOPT_SSL_VERIFYPEER] === true);
check($options[CURLOPT_FOLLOWLOCATION] === false);
parse_str($options[CURLOPT_POSTFIELDS], $sent);
check($sent['idsite'] === '2' && $sent['e_v'] === '3' && $sent['send_image'] === '0');
check(!isset($sent['cip']) && !isset($sent['ua']) && !isset($sent['uid']));
echo "Transporte local correcto\n";

foreach (SCREENS as $screen) {
    $old = $base + ['action_name'=>$screen,'url'=>'https://app.espaciosutil.org/'.$screen];
    $new = ['notice'=>'v4','idsite'=>'5','url'=>'https://v4.app.espaciosutil.org/'.$screen] + $old;
    check(decode(http_build_query($new), true)['idsite'] === '5');
    check(decode(http_build_query($new)) === null);
    check(decode(http_build_query($old), true) === null);
    foreach (['notice','idsite','url'] as $field) {
        check(decode(http_build_query([$field=>$old[$field]] + $new), true) === null);
    }
    $total = summary($screen, '20261223', 1, true);
    check($total['idsite'] === '4' && $total['url'] === 'https://totales.v4.app.espaciosutil.org/'.$screen);
}
echo "Rutas y avisos separados\n";
