# Last-Agent Callback Routing

Standalone FS PBX Last-Agent Callback Routing module.

The module records an eligible answered outbound call from a Contact Center agent and routes a subsequent customer callback to that agent while the mapping is valid. It is designed to be installed under an FS PBX checkout at `Modules/LastAgentCallback`.

## Contents

- `LastAgentCallback/` module manifest, migration, provider, services, dialplan template, and FreeSWITCH Lua assets
- `Tests/` focused feature and unit tests from the host application

## Install in FS PBX

Copy or extract `LastAgentCallback/` to the FS PBX application's `Modules/LastAgentCallback/` directory, then run from the application root:

```bash
php artisan module:enable LastAgentCallback --no-interaction
php artisan modules:configure LastAgentCallback --no-interaction
```

The module registers a custom entry in **Dialplan Manager → Dialplan Templates** through the stock FS PBX database template catalog, without patching core. The stock importer creates its disabled route for existing accounts; the native account creation flow provisions it for new accounts. The configuration command runs the install and update hooks; repeating it is safe when there are no unmanaged conflicts. The template `045_last_agent_callback.xml` is disabled by default. Installation does not activate a tenant, DID, route, or production call. Follow the module README activation procedure and obtain explicit approval before enabling production traffic.

## Runtime assets

The installer manages only these module-owned Lua paths under `/usr/share/freeswitch/scripts`:

```text
app/last_agent_callback/index.lua
app/last_agent_callback/lib.lua
app/last_agent_callback_hangup/index.lua
app/last_agent_callback_consume/index.lua
```

It refuses to overwrite unmanaged files and removes only matching module-owned files during uninstall.

## Compatibility

This is an FS PBX module, not a standalone PHP application. The verified stock compatibility target is FS PBX v2.4.0 (1d2afe1759ceda4ff0426311235bc2c200bb9ed3). See the module README for the patched-install migration order and the disposable PostgreSQL acceptance test. It uses the host application's Laravel container, models, database, dialplan catalog, and FreeSWITCH runtime.

See `LastAgentCallback/README.md` for lifecycle, installation, activation, verification, rollback, and uninstall boundaries.
