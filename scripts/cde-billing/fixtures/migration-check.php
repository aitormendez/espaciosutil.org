<?php
// Sólo base sintética del ensayo Docker; nunca ejecutar sobre alumnos.
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'cde_synthetic' || DB_HOST !== 'cde-migration-db-20261006') {
    throw new RuntimeException('Sólo fixture Docker aislada.');
}
require_once '/source/site/web/app/mu-plugins/cde-mobile/storage.php';
require_once '/source/site/web/app/mu-plugins/cde-mobile/membership.php';
use EspacioSutil\Mobile\Schema;
use EspacioSutil\Mobile\Membership;
global $wpdb;
$wpdb->query("INSERT INTO {$wpdb->prefix}cde_mobile_revisions (user_id,resource,revision,updated_at) VALUES (1,'synthetic-check',7,'2026-10-06T00:00:00Z') ON DUPLICATE KEY UPDATE revision=7");
$before = [];
foreach (['sessions','limits','revisions','receipts','subscriptions'] as $name) {
    $table=Schema::table($name);
    $before[$table]=$wpdb->get_row("SHOW CREATE TABLE $table", ARRAY_N)[1];
    if (!str_contains($before[$table], 'ENGINE=InnoDB')) throw new RuntimeException('Motor incorrecto');
}
Schema::install();
Membership::install();
foreach ($before as $table=>$ddl) {
    if ($wpdb->get_row("SHOW CREATE TABLE $table", ARRAY_N)[1] !== $ddl) throw new RuntimeException('Cambió el esquema al repetir');
}
if ($wpdb->get_var("SELECT revision FROM {$wpdb->prefix}cde_mobile_revisions WHERE resource='synthetic-check'") !== '7') throw new RuntimeException('Dato alterado');
$indices=$wpdb->get_col('SHOW INDEX FROM ' . Schema::table('sessions'), 2);
foreach (['PRIMARY','access_hash','refresh_hash'] as $index) {
    if (!in_array($index,$indices,true)) throw new RuntimeException('Falta índice');
}
$events=0;
foreach (_get_cron_array() as $hooks) $events+=count($hooks['cde_mobile_reconcile_memberships'] ?? []);
if ($events !== 1) throw new RuntimeException('Cron duplicado');
echo json_encode(['tables'=>count($before),'engine'=>'InnoDB','schema_unchanged'=>true,'fixture_preserved'=>true,'session_indices'=>array_values(array_unique($indices)),'reconcile_events'=>$events],JSON_PRETTY_PRINT).PHP_EOL;
