# Last-Agent Callback Routing

This module records an eligible answered outbound call from a Contact Center agent and routes a later inbound customer callback to that agent while the mapping is valid.

The feature is module-owned. Core dialplan templates and core FreeSWITCH scripts must not be edited for this feature.

## Release and activation state

Version 0.1.0 is a pre-release for stock FS PBX v2.4.0. The dialplan template is disabled by default:

- template: `045_last_agent_callback.xml`
- order: `45`
- `continue="true"`
- `enabled="false"`
- application UUID: `c1e8a2d9-6b3f-4a71-9d24-5f8c0b7e2a11`

Install and validate in staging before enabling a tenant route. Live SIP and carrier-specific number formatting have not been qualified.

## Data and lifecycle

Callback identity is tenant- and route-scoped:

```text
(domain_uuid, route_uuid, normalized customer_number)
```

Numbers are stored as normalized `+<digits>` strings (7 to 15 digits), not necessarily E.164. Separators and leading `00` are removed; the module does not infer country codes.

A row moves through:

```text
active -> claimed -> consumed
```

An unanswered bridge releases the matching claim and resumes the ordinary native dialplan. The agent answer is recorded independently of database access; after the bridge, the same claim is consumed if the answer hook could not write it. If the database remains unavailable, the claim stays unavailable rather than being reused. Expired rows are ignored. Consumed rows remain as history. A repeated answered outbound call replaces the active mapping (or an expired claim), never an unexpired claim.

### Native outbound-to-inbound identity

The stock v2.4.0 directory provides authenticated agent/extension and account variables. At order 45 the module only registers a hangup hook if the authenticated agent owns the channel and no other hook would be displaced. The hook waits for native outbound routing to finish and then reads the dialed customer from `callee_id_number`, the PBX-presented business DID from `effective_caller_id_number`, and the answer/bridge timestamps. No mapping is written for an unanswered call.

On a return call, the native Phone Number dialplan exports `original_did`. The module resolves the enabled native Phone Number route via its exact `original_did` detail in the same account on both paths. It does not trust an outbound route UUID as an inbound route identity. Missing, disabled or ambiguous DIDs and unavailable/DND agents leave ordinary routing unchanged. The extension UUID is used for database identity; the SIP bridge uses the current extension number and tenant domain.

The current Lua runtime requires consistent customer digit formats between outbound and inbound legs; it removes formatting/leading 00 but does not guess a country code for a national-format number. Use a trunk/route that presents the same customer digit sequence. Gateway caller-ID rewriting, national/international differences, pre-existing hangup hooks, and actual SIP response/bridge behavior must be qualified in staging. The separate PHP event adapter is not subscribed by this module and is not proof of inbound queue-call capture. The verified scope is outbound agent call followed by a customer-initiated return call.

## Runtime layout

Module sources are under:

```text
Modules/LastAgentCallback/Resources/freeswitch_scripts/
```

The normal FreeSWITCH runtime root is:

```text
/usr/share/freeswitch/scripts
```

Runtime deployment must link or copy only the module-owned Lua paths. Never replace an unmanaged file. Verify every deployed path against the module source before reloading XML.

The module currently contains these Lua entry points:

```text
app/last_agent_callback/index.lua
app/last_agent_callback/lib.lua
app/last_agent_callback_hangup/index.lua
app/last_agent_callback_consume/index.lua
```

## Prerequisites

Before installation:

1. Confirm the application checkout and release commit.
2. Confirm PHP 8.4 and the required application extensions.
3. Confirm PostgreSQL is healthy and a fresh database backup exists.
4. Confirm FreeSWITCH is healthy and ESL access works.
5. Confirm the module files are present and owned by the release deployment user.
6. Confirm no tenant or DID is being activated as part of the installation.

## Staged installation

Download the module ZIP from [GitHub Releases](https://github.com/md-riaz/fspbx-last-agent-callback/releases), extract the contained `LastAgentCallback/` directory into the host application's `Modules/` directory, and verify `Modules/LastAgentCallback/module.json` exists. Do not extract the ZIP directly into the application root.

Run from the application root:

```bash
php artisan module:enable LastAgentCallback --no-interaction
php artisan modules:configure LastAgentCallback --no-interaction
```

The configuration command runs the module migration. Check the command exit status and inspect the migration output before continuing.

Verify the table and indexes in PostgreSQL:

```sql
\d last_agent_callbacks
\di last_agent_callbacks*
```

The configuration command runs the install and update hooks. The module registers a custom row in the stock database dialplan catalog and narrowly backfills its single disabled route for existing domains; normal stock provisioning handles new domains. It does not bootstrap unrelated routes. The catalog inclusion flag and the route XML enabled flag are different: an included template with disabled XML creates a dormant route. A disabled catalog row produces no new route. Stock v2.4.0 exposes its enabled toggle only for default catalog rows; a migrated disabled custom row intentionally stays disabled during updates until an explicit reviewed re-inclusion procedure is chosen. A full uninstall intentionally removes the module-owned catalog configuration; reinstall starts with the bundled inclusion default and only creates disabled routes. A disabled catalog preference does not survive an explicit uninstall. Existing route fields, details and enabled state are not rewritten.

### Upgrading an installation with a patched core

1. Back up the database and identify the exact installed FS PBX version and local core patch. Use a maintenance window; pause tenant creation, template edits and any other cluster provisioning workers.
2. Replace the module files **first**, eliminating the boot-time call to the nonexistent `registerDirectory()`. Do not restore the core file while the old provider is enabled.
3. Restore only the identified patched catalog file to the matching upstream version, preserving unrelated changes. Run the configuration command again against stock core.
4. The module migrates an exact historical default row into its reserved custom row, preserving the existing catalog disabled flag. Unowned custom rows, duplicates or modified legacy defaults cause a fail-closed conflict; review them without overwriting tenant configuration. A modified module-owned template is preserved and not used for bundled backfill.
5. Verify the catalog, old/new domain states and Lua hashes before separately approving activation. A previous Lua revision whose bytes differ from the bundled resources is intentionally refused; resolve its ownership and upgrade procedure explicitly.

The verified compatibility target is single-database stock FS PBX v2.4.0. Module lifecycle hooks serialize on a PostgreSQL session advisory lock, including filesystem compensation. Multi-node replication, concurrent external provisioning and real FreeSWITCH calls are separate acceptance items; use a maintenance window.

## Activation procedure

Activation is a separate change from installation.

1. Take a fresh database backup and record its path and SHA-256 hash.
2. Verify the module migration and runtime Lua assets.
3. Verify the target domain, route, DID, extension, agent ownership, enabled state, and DND state.
4. Confirm the callback template is still disabled for all other tenants.
5. Obtain fresh explicit approval immediately before enabling the target tenant or DID.
6. Enable only the approved target.
7. Clear the affected dialplan cache and reload FreeSWITCH XML.
8. Check FreeSWITCH logs and the callback table.
9. Use a controlled test call only after explicit approval for that call.

Do not use a production outbound call as a health check without that approval.

## Verification checklist

After installation or update, verify:

- `php artisan modules:configure LastAgentCallback --no-interaction` exits successfully.
- The migration exists exactly once.
- Callback rows are scoped by `domain_uuid`, `route_uuid`, customer number, and DID.
- A second concurrent claimant cannot claim the same active row.
- A claim cannot be consumed with a different UUID, version, or call UUID.
- An unanswered bridge releases only its own claim; an answered bridge cannot reactivate its mapping if the consume hook temporarily loses its database connection.
- An expired row is not returned.
- The target extension belongs to the selected agent, is enabled, and is not in DND.
- The target route is enabled and belongs to the same domain.
- Runtime Lua files resolve to the module-owned source.
- The XML template remains `continue="true"` and disabled unless activation was approved.
- No core routing file was modified.

## Rollback

If installation or verification fails:

1. Do not activate any tenant or DID. Preserve the command output and inspect catalog and runtime state.
2. If the lifecycle hook committed, deactivate any callback-referencing routes, clear affected caches, drain calls and run the catalog-aware uninstall **while the module is still enabled**:

```bash
php artisan modules:configure LastAgentCallback --uninstall --no-interaction
php artisan module:disable LastAgentCallback --no-interaction
```

3. The uninstall hook retires the module-owned catalog row without deleting disabled tenant routes or callback history. Do not remove Lua files manually if the hook refuses; resolve the reported conflict first.
4. For the patched-core migration only, retiring the module is not a restoration of the old legacy default row. Restoring the old deployment requires its reviewed database and module/core backup, including the original catalog inclusion flag. Do not silently recreate the legacy entry.
5. Roll back the module migration only when the release procedure confirms no callback data must be retained. Restore a verified database backup only when necessary.
6. Verify the catalog, disabled routes, caches, PostgreSQL and FreeSWITCH before resuming operations.

Never restore an unverified backup. Never delete unrelated files from `/usr/share/freeswitch/scripts`.

## Uninstall requirements

The uninstall hook is conservative and operates while the module is still enabled. Deactivate callback-referencing routes, reload the affected caches and drain any in-flight calls before uninstall. The hook refuses enabled/ambiguous referencing routes and unowned or modified same-key catalog rows. It removes only:

- this module's reserved, unchanged catalog row;
- this module's managed runtime links or files;
- no tenant dialplan rows or callback history automatically.

It preserves unmanaged runtime files, core dialplans, dormant tenant routes and historical records. After a successful hook, disable the module; do not re-enable retained dormant routes until the module is installed again.

```bash
php artisan modules:configure LastAgentCallback --uninstall --no-interaction
php artisan module:disable LastAgentCallback --no-interaction
```

## Isolated qualification

- Run `bash Tests/run-runtime-lab.sh /path/to/stock-fspbx-v2.4.0` with PostgreSQL binaries, Lua 5.4 and lua-cjson installed. The script starts a new disposable loopback PostgreSQL database; it executes the actual module Lua through the stock `app.lua` dispatcher, using simulated channel/media and database transport. See [runtime qualification](../Tests/evidence/callback-runtime-v2.4.0.md). It does not start FreeSWITCH or place calls.
- Before activation, use two distinct test numbers: agent calls customer A presenting business DID B, then A calls B. Inspect the resulting mapping before the return call (do not seed it). Check another DID, expired mapping, DND/unavailable agent, and no answer. For the same spare DID, also compare international-format dialing with the usual national-format dialing. Verify redacted native `callee_id_number`, `effective_caller_id_number`, inbound caller ID, and `original_did`; inconsistent digit sequences should fall back to ordinary routing rather than match another tenant or DID. On a previously installed module, uninstall through the documented lifecycle before replacing changed Lua assets; the installer intentionally refuses mismatching unmanaged files.

- From this module checkout: `php Tests/Smoke/runtime-files.php` verifies actual filesystem install, conflict refusal, idempotence and rollback using synthetic catalog callbacks. It is not a database test.
- On a **disposable** exact stock FS PBX v2.4.0 checkout with PHP 8.4, Composer dependencies installed using `composer install --no-scripts`, and local PostgreSQL binaries, copy the module and feature/unit tests as directed by `Tests/run-stock-lab.sh`. The script refuses a different revision, creates a temporary loopback-only cluster and never starts FreeSWITCH. No production data, credentials or calls.
- Record separately: stock Artisan boot and command registration; old-provider reproduction; PostgreSQL catalog/tenant tests; runtime asset fixture; actual FreeSWITCH media/call and replication acceptance. See [the v2.4.0 qualification](../Tests/evidence/stock-v2.4.0.md). An unrun database or live call test is not evidence of successful installation or routing.

## Production change record

Record these values for every deployment:

```text
release commit:
database backup path:
database backup SHA-256:
operator:
start time:
module migration result:
runtime asset verification:
XML reload result:
target tenant/domain:
target route/DID:
activation approval reference:
rollback result, if used:
```

Production activation and production calling require fresh explicit confirmation. Installation alone is not activation.
