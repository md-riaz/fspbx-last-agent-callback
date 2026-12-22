# Last-Agent Callback Routing

This module stores the last eligible external caller for an agent and routes a later inbound callback to that agent when the callback is still valid.

The feature is module-owned. Core dialplan templates and core FreeSWITCH scripts must not be edited for this feature.

## Current release state

The dialplan template is disabled by default:

- template: `045_last_agent_callback.xml`
- order: `45`
- `continue="true"`
- `enabled="false"`
- application UUID: `c1e8a2d9-6b3f-4a71-9d24-5f8c0b7e2a11`

Do not activate a tenant, DID, or production call until the runtime installer, health checks, and full test suite are complete and a release approval is recorded.

## Data and lifecycle

Callback identity is tenant- and route-scoped:

```text
(domain_uuid, route_uuid, normalized customer_number)
```

Numbers are stored in canonical `+<digits>` form and must contain 7 to 15 digits.

A row moves through:

```text
active -> claimed -> consumed
```

A failed bridge releases the matching claim. Expired rows are ignored. Consumed rows remain as history.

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

Verify that the shared template catalog discovers the callback template and that the template remains disabled. Do not enable it during the migration step.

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
- A failed bridge releases only its own claim.
- An expired row is not returned.
- The target extension belongs to the selected agent, is enabled, and is not in DND.
- The target route is enabled and belongs to the same domain.
- Runtime Lua files resolve to the module-owned source.
- The XML template remains `continue="true"` and disabled unless activation was approved.
- No core routing file was modified.

## Rollback

If installation or verification fails:

1. Do not activate any tenant or DID.
2. Stop at the failed stage and preserve the command output.
3. Disable the module if it was enabled:

```bash
php artisan module:disable LastAgentCallback --no-interaction
```

4. Remove only module-created runtime links or files. Refuse removal if a path is not a module-managed link or file.
5. Roll back the module migration only when the release procedure confirms that no callback data must be retained.
6. Restore the database from the recorded backup only when migration rollback is insufficient.
7. Clear affected dialplan caches and reload XML.
8. Verify that core templates, `modules_statuses.json`, PostgreSQL, and FreeSWITCH are healthy.

Never restore an unverified backup. Never delete unrelated files from `/usr/share/freeswitch/scripts`.

## Uninstall requirements

A future uninstall command must remove only:

- this module's migration objects;
- this module's managed runtime links or files;
- this module's managed dialplan rows, if any.

It must preserve unmanaged runtime files, core dialplans, tenant configuration, and historical records unless retention removal is explicitly approved.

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
