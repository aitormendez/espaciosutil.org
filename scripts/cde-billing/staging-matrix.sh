#!/usr/bin/env bash
# Copy the candidate into an isolated WP-CLI process on staging, never into current.
set -euo pipefail
[[ $(hostname) == espacio-sutil-staging ]]
umask 077
src=$(cd "$(dirname "$0")/../.." && pwd -P)
cd /srv/www/espaciosutil.org/current
tmp=$(mktemp -d /tmp/cde-matrix.XXXXXXXX)
trap 'python3 -c "import shutil,sys;shutil.rmtree(sys.argv[1])" "$tmp"' EXIT
export CDE_MU_TEST="$tmp/modules" TMPDIR="$tmp"
export CDE_MATRIX_SOURCE="$src/scripts/cde-billing"
export CDE_BILLING_PYTHON=/usr/bin/false CDE_BILLING_VERIFIER=/usr/bin/false CDE_BILLING_CONFIG_FILE="$tmp/config.json"
root=$(realpath web/app/mu-plugins)
mkdir -p "$CDE_MU_TEST/cde-mobile"
for file in "$root"/*; do
    case "$(basename "$file")" in cde-mobile|espaciosutil-cde-mobile.php) continue;; esac
    ln -s "$file" "$CDE_MU_TEST/"
done
cp "$root/espaciosutil-cde-mobile.php" "$CDE_MU_TEST/"
cp "$src"/site/web/app/mu-plugins/cde-mobile/*.php "$CDE_MU_TEST/cde-mobile/"
cp "$src"/site/web/app/mu-plugins/cde-mobile/contract.json "$CDE_MU_TEST/cde-mobile/"
for f in "$root"/cde-mobile/*; do
    [[ -f "$CDE_MU_TEST/cde-mobile/$(basename "$f")" ]] || ln -s "$f" "$CDE_MU_TEST/cde-mobile/"
done
wp --exec='define("WPMU_PLUGIN_DIR",getenv("CDE_MU_TEST"));' eval-file "$src/scripts/cde-billing/staging-matrix.php" --skip-themes --quiet
