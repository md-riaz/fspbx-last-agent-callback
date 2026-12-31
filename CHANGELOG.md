# Changelog

## 0.1.0 — 2026-12-31 (pre-release)

- Register the module-owned dialplan in the native FS PBX template catalog and provision dormant per-account routes without patching core ([#2](https://github.com/md-riaz/fspbx-last-agent-callback/pull/2)).
- Capture answered outbound customer and business caller ID separately, resolve the tenant's native inbound DID route, validate agent/extension identity, and bridge to the extension number ([#3](https://github.com/md-riaz/fspbx-last-agent-callback/pull/3)).
- Normalize formatted international numbers and preserve an answered callback's consumed state when its answer hook cannot write immediately. Expired claims can be replaced by a new eligible outbound call.
- Preserve ordinary native routing when the callback cannot be used, and preserve tenant routes and callback history on conservative uninstall.

**Qualification:** stock FS PBX v2.4.0, 24 Lua/PostgreSQL runtime fixture checks, 10 lifecycle tests (85 assertions), 40 filesystem checks. The fixture simulates channel/media behavior; real SIP calls, carrier formatting, and production deployment remain unverified. The module is disabled for all newly provisioned tenant routes.
