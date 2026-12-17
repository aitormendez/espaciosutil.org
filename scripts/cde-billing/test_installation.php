<?php
require __DIR__ . '/../../site/web/app/mu-plugins/cde-mobile/installation.php';
use EspacioSutil\Mobile\Installation;
$valid = [true, 'production', 'ubuntu-s-1vcpu-1gb-lon1-01', 'production:espaciosutil.org', 'https://espaciosutil.org/'];
Installation::validate(...$valid);
Installation::validate(true, 'staging', 'espacio-sutil-staging', '', 'https://stage.espaciosutil.org/');
$count = 2;
foreach ([[0,false],[1,'staging'],[1,'development'],[2,'other-host'],[3,''],[3,'production'],[4,'https://other.example/'],[4,'http://espaciosutil.org/']] as [$index,$value]) {
    $input = $valid;
    $input[$index] = $value;
    try {
        Installation::validate(...$input);
    } catch (RuntimeException $e) {
        $count++;
        continue;
    }
    throw new RuntimeException('Aceptó destino incorrecto: ' . $index);
}
echo "$count comprobaciones de destino correctas\n";
$directory = sys_get_temp_dir() . '/cde-backup-test-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
mkdir($directory . '/web', 0700);
$backup = $directory . '/backup.sql';
file_put_contents($backup, str_repeat('synthetic-data', 100));
chmod($backup, 0600);
$digest = hash_file('sha256', $backup);
try {
    Installation::validateBackup($backup, $digest, $directory . '/web');
    $cases = [
        [$backup, str_repeat('0',64), $directory . '/web'],
        [$directory . '/missing', $digest, $directory . '/web'],
        [$backup, $digest, $directory],
        [$backup, $digest, $directory . '/missing-web'],
        [$directory, $digest, $directory . '/web'],
    ];
    foreach ($cases as $case) {
        try { Installation::validateBackup(...$case); }
        catch (RuntimeException $e) { continue; }
        throw new RuntimeException('Respaldo incorrecto aceptado');
    }
    chmod($backup, 0644);
    clearstatcache();
    try { Installation::validateBackup($backup, $digest, $directory . '/web'); throw new LogicException('Permisos públicos aceptados'); }
    catch (RuntimeException $e) {}
    echo "7 comprobaciones de respaldo correctas\n";
} finally {
    unlink($backup);
    rmdir($directory . '/web');
    rmdir($directory);
}
