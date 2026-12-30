#!/usr/bin/env bash
# Disposable stock FS PBX compatibility lab. No calls or live PBX.
set -euo pipefail
source_repo=$(cd "$(dirname "$0")/.." && pwd)
stock=$(cd "${1:?Pass an existing disposable stock FS PBX v2.4.0 checkout with composer dependencies}" && pwd)
expected=1d2afe1759ceda4ff0426311235bc2c200bb9ed3
[[ $(git -C "$stock" rev-parse HEAD) == "$expected" ]] || { echo "Expected stock FS PBX v2.4.0 ($expected)" >&2; exit 1; }
[[ -z $(git -C "$stock" status --porcelain) ]] || { echo "Use a clean disposable stock checkout" >&2; exit 1; }
[[ -f "$stock/vendor/autoload.php" ]] || { echo "Install stock composer dependencies first" >&2; exit 1; }
[[ ! -e "$stock/Modules/LastAgentCallback" && ! -e "$stock/modules_statuses.json" && ! -e "$stock/.env" ]] || { echo "Use a fresh disposable checkout without existing module settings or .env" >&2; exit 1; }
[[ ! -e "$stock/tests/Feature/LastAgentCallback" && ! -e "$stock/tests/Unit/LastAgentCallback" ]] || { echo "Existing callback tests; use a fresh stock checkout" >&2; exit 1; }
lab=$(mktemp -d /tmp/fspbx-callback.XXXXXXXX)
pgbin=${PGBIN:-$(pg_config --bindir)}
port=${PG_LAB_PORT:-15468}
as_owner=()
if [[ $(id -u) == 0 ]]; then
    chown postgres:postgres "$lab"
    as_owner=(runuser -u postgres --)
fi
cleanup() {
    if [[ -f "$lab/data/postmaster.pid" ]]; then
        "${as_owner[@]}" "$pgbin/pg_ctl" -D "$lab/data" -m fast -w stop >/dev/null || true
    fi
    echo "Disposable lab logs: $lab (remove after inspection)"
}
trap cleanup EXIT
"${as_owner[@]}" "$pgbin/initdb" -D "$lab/data" -U postgres --no-locale --encoding=UTF8 --auth=trust >/dev/null
"${as_owner[@]}" "$pgbin/pg_ctl" -D "$lab/data" -l "$lab/postgres.log" -o "-h 127.0.0.1 -k '' -p $port -c wal_level=logical" -w start >/dev/null
"$pgbin/psql" -X -h 127.0.0.1 -p "$port" -U postgres -d template1 -v ON_ERROR_STOP=1 -c 'CREATE EXTENSION "uuid-ossp"' >/dev/null
"$pgbin/createdb" -h 127.0.0.1 -p "$port" -U postgres dialplan_test
cd "$stock"
mkdir -p Modules tests/Feature tests/Unit
cp -a "$source_repo/LastAgentCallback" Modules/
cp -a "$source_repo/Tests/Feature/LastAgentCallback" tests/Feature/
cp -a "$source_repo/Tests/Unit/LastAgentCallback" tests/Unit/
export FSPBX_INSTALL_LAB="$lab" APP_ENV=testing APP_CONFIG_CACHE="$lab/config.php" APP_ROUTES_CACHE="$lab/routes.php"
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
unset DB_URL DATABASE_URL
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$port" DB_DATABASE=dialplan_test DB_USERNAME=postgres DB_PASSWORD=''
export CACHE_STORE=array LOG_CHANNEL=stderr MAIL_MAILER=array QUEUE_CONNECTION=sync SESSION_DRIVER=array
php artisan package:discover --ansi
php artisan module:enable LastAgentCallback --no-interaction
php artisan list --raw | grep -E 'module:(install|update|uninstall)-LastAgentCallback'
php vendor/bin/phpunit --do-not-cache-result --fail-on-skipped tests/Feature/LastAgentCallback/LastAgentCallbackDialplanTest.php tests/Unit/LastAgentCallback
git diff --exit-code
git diff --cached --exit-code
