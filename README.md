# Last-Agent Callback Routing

Standalone export of the FusionPBX Last-Agent Callback Routing module.

The module records the last eligible external caller for an agent and routes a later inbound callback to that agent while the callback is valid. It is designed to be installed under a FusionPBX checkout at `Modules/LastAgentCallback`.

## Contents

- `LastAgentCallback/` module manifest, migration, provider, services, dialplan template, and FreeSWITCH Lua assets
- `Tests/` focused feature and unit tests from the host application

## Install in FusionPBX

Copy or extract `LastAgentCallback/` to the FusionPBX application's `Modules/LastAgentCallback/` directory, then run from the application root:

```bash
php artisan module:enable LastAgentCallback --no-interaction
php artisan modules:configure LastAgentCallback --no-interaction
php artisan module:install-LastAgentCallback
```

The template `045_last_agent_callback.xml` is disabled by default. Installation does not activate a tenant, DID, route, or production call. Follow the module README activation procedure and obtain explicit approval before enabling production traffic.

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

This is a FusionPBX module, not a standalone PHP application. It uses the host application's Laravel container, models, database, dialplan catalog, and FreeSWITCH runtime.

See `LastAgentCallback/README.md` for lifecycle, installation, activation, verification, rollback, and uninstall boundaries.
