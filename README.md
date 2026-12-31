# Last Agent Callback

A standalone FS PBX module that routes a returning customer to the Contact Center agent who last made an answered outbound call to that customer.

**Version:** 0.1.0 (pre-release) · **Verified core:** FS PBX v2.4.0

## How it works

1. Agent 101 calls a customer using a configured business DID.
2. After the answered outbound call ends, the module records the customer, business DID, tenant, inbound route and agent.
3. If the customer calls that same DID within 24 hours, the module tries the agent's current extension.
4. If the agent is unavailable, the mapping expired, or the bridge is unanswered, the ordinary incoming dialplan continues. Once the agent answers the callback, the mapping is consumed.

The callback is tenant- and DID-route-scoped. It uses the native Contact Center agent identity and FS PBX's Phone Number dialplan. It does not modify core code, add a background worker, or require a separate frontend.

## Install

Download the versioned module ZIP from [GitHub Releases](https://github.com/md-riaz/fspbx-last-agent-callback/releases). Extract the `LastAgentCallback/` directory into your FS PBX application's `Modules/` directory. The resulting path must be `Modules/LastAgentCallback/module.json`.

Run from the FS PBX application root:

```bash
php artisan module:enable LastAgentCallback --no-interaction
php artisan modules:configure LastAgentCallback --no-interaction
```

The configure command installs the migration and managed Lua files, registers the custom **Dialplan Templates** entry and provisions the disabled route for existing accounts. Native account provisioning handles future accounts. It does not activate any tenant or DID.

For a source checkout, copy only the `LastAgentCallback/` directory; `Tests/` is for development.

## Validate before activation

- Use an authenticated Contact Center callback agent and enabled extension.
- Use an enabled literal inbound Phone Number route and an outbound business caller ID matching its native `original_did`.
- Confirm outbound and inbound customer numbers use equivalent digit formats. Formatting and leading `00` are normalized; local numbers are not converted to international format automatically.
- In staging, test an answered outbound call followed by a customer return call, another DID, DND, expiry and no answer. Compare an internationally formatted number with the normal local dialing format.

The template `045_last_agent_callback.xml` is disabled by default (order 45, continue=true). See the [module guide](LastAgentCallback/README.md) for configuration, activation, upgrades, and uninstall.

## Verification

Stock FS PBX v2.4.0: 24 actual module Lua / disposable PostgreSQL checks with simulated calls, 10 lifecycle tests (85 assertions), and 40 filesystem checks passed. Real SIP, media, carrier number formatting and multi-node operation still require staging qualification.

- [Runtime qualification](Tests/evidence/callback-runtime-v2.4.0.md)
- [Native installation qualification](Tests/evidence/stock-v2.4.0.md)
- [Changelog](CHANGELOG.md)
