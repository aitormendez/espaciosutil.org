<?php
use EspacioSutil\Mobile\GoogleNoticeTrace;
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(2);
require __DIR__.'/../../site/web/app/mu-plugins/cde-mobile/google-notice-trace.php';
$root=sys_get_temp_dir().'/cde-notice-'.bin2hex(random_bytes(8));
if (!mkdir($root,0700)) exit(2);
define('ABSPATH',$root.'/web/wp/');
$trace=$root.'/google-notices.jsonl';
$config=$root.'/config.json';
$id='sample-12345';
$message=['messageId'=>$id,'data'=>base64_encode('synthetic-transaction')];
$checks=0;
function verifyTrace($valid,$label) {
    global $checks;
    if (!$valid) throw new RuntimeException($label);
    ++$checks;
}
function recordSample(array $message) {
    GoogleNoticeTrace::record($message,'sandbox','persisted');
}
try {
    mkdir(ABSPATH,0700,true);
    touch($config);
    putenv('CDE_BILLING_CONFIG_FILE='.$config);
    putenv('CDE_GOOGLE_TRACE_START='.time());
    recordSample($message);
    verifyTrace(!file_exists($trace),'No crear destino');
    touch($trace);
    chmod($trace,0600);
    foreach (['','invalid',time()+120,time()-3601] as $start) {
        putenv('CDE_GOOGLE_TRACE_START='.$start);
        recordSample($message);
        verifyTrace(file_get_contents($trace)==='','Ventana inactiva');
    }
    putenv('CDE_GOOGLE_TRACE_START='.time());
    foreach ([['messageId'=>null],['messageId'=>[]],['message_id'=>'conflict'],['message_id'=>null],
        ['messageId'=>"bad\nline"],['data'=>''],['data'=>str_repeat('x',16001)]] as $bad) {
        recordSample($bad+$message);
        verifyTrace(file_get_contents($trace)==='','Aviso incompleto o contradictorio');
    }
    GoogleNoticeTrace::record($message,'sandbox','unexpected');
    GoogleNoticeTrace::record($message,'unknown','persisted');
    verifyTrace(file_get_contents($trace)==='','Campos limitados');
    $fp=fopen($trace,'r+');
    flock($fp,LOCK_EX);
    recordSample($message);
    fclose($fp);
    verifyTrace(file_get_contents($trace)==='','No esperar un fichero ocupado');
    recordSample($message);
    GoogleNoticeTrace::record(['message_id'=>$id,'data'=>$message['data']],'production','other_environment');
    recordSample(['messageId'=>'second']+$message);
    recordSample(['data'=>base64_encode('another')]+$message);
    $events=array_map(static fn($line)=>json_decode($line,true,8,JSON_THROW_ON_ERROR),file($trace));
    verifyTrace(count($events)===4 && $events[0]['fingerprint']===$events[1]['fingerprint']
        && count(array_unique(array_column($events,'fingerprint')))===3,'Misma entrega en dos destinos y mensajes distintos');
    foreach ($events as $entry) {
        verifyTrace(array_keys($entry)===['utc','environment','fingerprint','result']
            && is_int($entry['utc']) && preg_match('/^[0-9a-f]{64}$/D',$entry['fingerprint']),'Sin identificadores ni recibos');
    }
    $fp=fopen($trace,'r+');
    ftruncate($fp,1024*1024);
    fclose($fp);
    recordSample($message);
    clearstatcache();
    verifyTrace(filesize($trace)===1024*1024,'Tamaño máximo');
    unlink($trace);
    chmod($config,0600);
    symlink($config,$trace);
    recordSample($message);
    verifyTrace(file_get_contents($config)==='','No seguir enlace');
    unlink($trace);
    link($config,$trace);
    recordSample($message);
    verifyTrace(file_get_contents($config)==='','No aceptar enlace físico');
    touch($root.'/web/config.json');
    touch($root.'/web/google-notices.jsonl');
    chmod($root.'/web/google-notices.jsonl',0600);
    putenv('CDE_BILLING_CONFIG_FILE='.$root.'/web/config.json');
    recordSample($message);
    verifyTrace(file_get_contents($root.'/web/google-notices.jsonl')==='','No escribir dentro de la web');
    echo "Google notice trace: $checks checks passed (synthetic)\n";
} finally {
    foreach ([$trace,$config,$root.'/web/config.json',$root.'/web/google-notices.jsonl'] as $file) {
        if (is_link($file) || is_file($file)) unlink($file);
    }
    rmdir(ABSPATH);
    rmdir($root.'/web');
    rmdir($root);
}
