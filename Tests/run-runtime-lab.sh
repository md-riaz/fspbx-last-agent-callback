#!/usr/bin/env bash
# Real PostgreSQL, simulated FreeSWITCH session. Never use an existing DB.
set -euo pipefail
repo=$(cd "$(dirname "$0")/.." && pwd)
stock=$(cd "${1:?Pass a stock FS PBX v2.4.0 checkout}" && pwd)
[[ -f "$stock/resources/freeswitch_scripts/app.lua" ]]
export PGBIN=${PGBIN:-$(pg_config --bindir)}
port=${PG_LAB_PORT:-15469}
lab=$(mktemp -d /tmp/fspbx-callback-runtime.XXXXXXXX)
as_owner=()
if [[ $(id -u) == 0 ]]; then
    chown postgres:postgres "$lab"
    as_owner=(runuser -u postgres --)
fi
cleanup() {
    if [[ -f "$lab/data/postmaster.pid" ]]; then
        "${as_owner[@]}" "$PGBIN/pg_ctl" -D "$lab/data" -m fast -w stop >/dev/null || true
    fi
    echo "Disposable runtime lab: $lab"
}
trap cleanup EXIT
"${as_owner[@]}" "$PGBIN/initdb" -D "$lab/data" -U postgres --no-locale --encoding=UTF8 --auth=trust >/dev/null
"${as_owner[@]}" "$PGBIN/pg_ctl" -D "$lab/data" -l "$lab/postgres.log" -o "-h 127.0.0.1 -k '' -p $port" -w start >/dev/null
export PGHOST=127.0.0.1 PGPORT="$port" PGUSER=postgres PGDATABASE=callback_runtime
unset PGSERVICE PGSERVICEFILE PGOPTIONS
"$PGBIN/createdb" "$PGDATABASE"
lua "$repo/Tests/Smoke/callback-runtime.lua" "$repo" "$stock"
