#!/usr/bin/env bash
# Ejecutar desde una copia privada del candidato en staging. No instala plugins.
set -euo pipefail
[[ $(hostname) == espacio-sutil-staging ]]
umask 077
source_root=$(cd "$(dirname "$0")/../.." && pwd -P)
cd /srv/www/espaciosutil.org/current
tmp=$(mktemp -d /tmp/cde-test.XXXXXXXX)
trap 'case "$tmp" in /tmp/cde-test.????????) python3 -c "import shutil,sys;shutil.rmtree(sys.argv[1])" "$tmp";; esac' EXIT
export CDE_MU_TEST="$tmp/modules" TMPDIR="$tmp"
b="$source_root/scripts/cde-billing"
d="$CDE_MU_TEST/cde-mobile"
root=$(realpath web/app/mu-plugins)
mkdir -p "$d"
cp "$source_root"/site/web/app/mu-plugins/cde-mobile/{membership,stripe-membership}.php "$d"
for f in "$root"/*; do
    case "$(basename "$f")" in cde-mobile|espaciosutil-cde-mobile.php) continue;; esac
    ln -s "$f" "$CDE_MU_TEST/"
done
cp "$root/espaciosutil-cde-mobile.php" "$CDE_MU_TEST/"
for f in "$root"/cde-mobile/*; do
    [[ -f "$d/$(basename "$f")" ]] || ln -s "$f" "$d/"
done
cat > "$CDE_MU_TEST/000-cde-staging-isolation.php" <<'PHP'
<?php
if (!defined('WP_CLI') || !WP_CLI || WP_ENV !== 'staging' || gethostname() !== 'espacio-sutil-staging') exit(10);
add_filter('pre_http_request', static fn()=>new WP_Error('disabled','Ensayo sin red'),-9999);
add_filter('pre_wp_mail','__return_true',-9999);
global $wpdb;
$t=$wpdb->prefix.'cde_mobile_subscriptions';
$ddl=$wpdb->get_row("SHOW CREATE TABLE $t", ARRAY_N)[1] ?? '';
if (!str_starts_with($ddl, "CREATE TABLE ".chr(96).$t.chr(96)." ")) throw new RuntimeException('Esquema desconocido');
if ($wpdb->query('CREATE TEMPORARY TABLE '.substr($ddl,strlen('CREATE TABLE ')))===false ||
    $wpdb->get_var("SELECT COUNT(*) FROM $t")!=='0') throw new RuntimeException('Sin aislamiento');
putenv('CDE_BILLING_PYTHON=/usr/bin/false');
putenv('CDE_BILLING_VERIFIER=/usr/bin/false');
PHP
function cdeTest { wp --exec='define("WPMU_PLUGIN_DIR",getenv("CDE_MU_TEST"));' "$@"; }
cdeTest eval 'global $wpdb; $f=(new ReflectionClass(EspacioSutil\Mobile\Membership::class))->getFileName();if(WP_ENV!=="staging"||!str_starts_with($f,getenv("CDE_MU_TEST")."/")||!class_exists("PMPro_Subscription"))throw new Exception("entorno"); echo "WP CLI aislado ".WP_ENV."\n";'
cdeTest eval-file "$b/stripe-staging-test.php" > "$tmp/stripe.json"
head -6 "$tmp/stripe.json"
cdeTest eval-file "$b/staging-race.php" "$b/staging-race.php"
cdeTest eval-file "$b/staging-test.php" > "$tmp/cycle.json"
head -6 "$tmp/cycle.json"
