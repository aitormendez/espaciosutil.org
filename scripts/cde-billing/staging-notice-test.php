<?php
// Included only inside the isolated WP-CLI matrix and its temporary tables.
if (!defined('WP_CLI') || !WP_CLI || WP_ENV!=='staging' || gethostname()!=='espacio-sutil-staging'
    || !defined('CDE_ISOLATED_NOTICE_TEST') || CDE_ISOLATED_NOTICE_TEST!==true
    || getenv('CDE_BILLING_PYTHON')!=='/usr/bin/false' || getenv('CDE_BILLING_VERIFIER')!=='/usr/bin/false'
    || dirname($cfg)!==getenv('TMPDIR') || !str_starts_with($cfg,'/tmp/cde-matrix.')) {
    throw new RuntimeException('Este ensayo exige la matriz privada de staging.');
}
use EspacioSutil\Mobile\Membership;

$stub=dirname($cfg).'/synthetic-verifier.php';
$trace=dirname($cfg).'/google-notices.jsonl';
$previous=getenv('CDE_GOOGLE_TRACE_START');
$identity='synthetic-'.wp_generate_uuid4();
$receiver=matrixUser();
$row=matrixRow($receiver,'google','cde_mensual',true);
$payload=['message'=>['messageId'=>$identity,'data'=>base64_encode('synthetic-data')]];
$credential='synthetic-authorization';
$original=file_get_contents($cfg);
$simulate=$config;
$simulate['google']['notifications_enabled']=true;
$simulate['google']['notification_audience']='fixture';
$simulate['google']['notification_service_account']='fixture';
$simulate['fixture']=$row;
// This local verifier never loads OAuth credentials, contacts an endpoint or calls the real verifier.
$source=<<<'STUB'
<?php
if (PHP_SAPI!=='cli' || dirname($argv[1])!==__DIR__ || !str_starts_with(__DIR__,'/tmp/cde-matrix.')) exit(2);
$cfg=json_decode(file_get_contents($argv[1]),true);
$request=json_decode(stream_get_contents(STDIN),true);
$row=$cfg['fixture'];
if ($request['provider']!=='google' || $request['environment']!=='sandbox') exit(3);
if ($request['action']==='notification') {
    if ($request['authorization']!=='synthetic-authorization') exit(4);
    echo json_encode(['reference'=>empty($cfg['empty'])?$row['reference']:'']);
    exit;
}
if ($request['reference']!==$row['reference']) exit(5);
if ($request['action']==='notification_lookup' && !empty($cfg['other'])) {
    echo '{"other_environment":true}';
    exit;
}
if ($request['action']!=='notification_lookup' && (!$cfg['google']['enabled']
    || !in_array($request['action'],['verify','acknowledge'],true))) exit(6);
echo json_encode($row);
STUB;
$write=static function(array $data) use ($cfg) {
    requireMatrix(file_put_contents($cfg,wp_json_encode($data))!==false,'Configuración sintética B02b');
};
$lines=static fn()=>file($trace,FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
try {
    requireMatrix(file_put_contents($stub,$source)!==false && touch($trace) && chmod($trace,0600),'Preparación B02b');
    putenv('CDE_BILLING_PYTHON='.PHP_BINARY);
    putenv('CDE_BILLING_VERIFIER='.$stub);
    putenv('CDE_GOOGLE_TRACE_START='.time());
    $simulate['google']['enabled']=false;
    $write($simulate);
    $retry=Membership::notification('google',$payload,$credential);
    expectMatrix(is_wp_error($retry) && $retry->get_error_code()==='store_unavailable' && !$lines(),
        'B02b aviso propio con tienda cerrada requiere reintento');
    $write(['other'=>true]+$simulate);
    $invalid=Membership::notification('google',$payload,'invalid');
    expectMatrix(is_wp_error($invalid) && !$lines(),'B02b sin evidencia si falla la autenticación');
    $ignored=Membership::notification('google',$payload,$credential);
    expectMatrix($ignored===['status'=>'received'] && !Membership::rows($receiver),'B02b descarte sin alta');
    matrixAccess($receiver,0,'B02b descarte sin derechos');
    $simulate['google']['enabled']=true;
    $write(['other'=>true]+$simulate);
    $foreign=Membership::notification('google',$payload,$credential);
    expectMatrix($foreign===$ignored && !Membership::rows($receiver),'B02b descarte con verificación habilitada');
    $write(['empty'=>true]+$simulate);
    $empty=Membership::notification('google',$payload,$credential);
    expectMatrix($empty===['status'=>'received'] && !Membership::rows($receiver),'B02b aviso de prueba sin transacción');
    $write($simulate);
    $applied=Membership::notification('google',$payload,$credential);
    requireMatrix(!is_wp_error($applied) && !empty($applied['verified']),'B02b alta verificada');
    $duplicate=Membership::notification('google',['message'=>['message_id'=>$identity,'data'=>$payload['message']['data']]],$credential);
    expectMatrix($duplicate===['status'=>'received'] && count(Membership::rows($receiver))===1,'B02b repetición sin duplicar');
    matrixAccess($receiver,11,'B02b un único nivel tras la repetición');
    $events=array_map(static fn($line)=>json_decode($line,true),$lines());
    expectMatrix(array_column($events,'result')===['other_environment','other_environment','persisted','persisted']
        && count(array_unique(array_column($events,'fingerprint')))===1,'B02b misma huella y dos resultados');
    foreach ($events as $entry) {
        expectMatrix(array_keys($entry)===['utc','environment','fingerprint','result']
            && $entry['environment']==='sandbox' && preg_match('/^[a-f0-9]{64}$/D',$entry['fingerprint'])
            && abs(time()-$entry['utc'])<60,'B02b solo evidencia mínima');
    }
    $before=$lines();
    putenv('CDE_GOOGLE_TRACE_START');
    $off=Membership::notification('google',$payload,$credential);
    putenv('CDE_GOOGLE_TRACE_START='.(time()-3601));
    $old=Membership::notification('google',$payload,$credential);
    putenv('CDE_GOOGLE_TRACE_START='.time());
    chmod($trace,0644);
    $private=Membership::notification('google',$payload,$credential);
    expectMatrix($off===$duplicate && $old===$duplicate && $private===$duplicate && $before===$lines(),
        'B02b desactivado, caducado o sin archivo privado no altera la respuesta');
    chmod($trace,0600);
    $missing=Membership::notification('google',['message'=>['data'=>$payload['message']['data']]],$credential);
    expectMatrix($missing===$duplicate && $before===$lines(),'B02b sin identificador sigue verificando sin inventar evidencia');
    matrixAccess($receiver,11,'B02b acceso independiente del diagnóstico');
} finally {
    putenv('CDE_BILLING_PYTHON=/usr/bin/false');
    putenv('CDE_BILLING_VERIFIER=/usr/bin/false');
    putenv($previous===false?'CDE_GOOGLE_TRACE_START':'CDE_GOOGLE_TRACE_START='.$previous);
    requireMatrix(file_put_contents($cfg,$original)!==false,'Restaurar configuración sintética B02b');
}
