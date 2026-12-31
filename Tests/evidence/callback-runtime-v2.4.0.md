# Outbound customer → inbound callback qualification

2026-12-30, stock FS PBX v2.4.0 (1d2afe1759ceda4ff0426311235bc2c200bb9ed3), PostgreSQL 17.12, Lua 5.4.

Native references:
- [Outbound route actions](https://github.com/nemerald-voip/fspbx/blob/v2.4.0/app/Services/OutboundRouteService.php#L211-L235): outbound direction, effective caller ID and callee number.
- [Native original DID export and details](https://github.com/nemerald-voip/fspbx/blob/v2.4.0/app/Services/DialplanBuilderService.php#L469-L495).
- [Authenticated directory agent identity](https://github.com/nemerald-voip/fspbx/blob/v2.4.0/resources/freeswitch_scripts/agent_call_track.lua#L70-L92).
- [Dispatcher](https://github.com/nemerald-voip/fspbx/blob/v2.4.0/resources/freeswitch_scripts/app.lua): app name is argv[1].
- [FreeSWITCH native originate result](https://github.com/signalwire/freeswitch/blob/v1.11.0/src/switch_ivr_originate.c#L3875-L3915): `ignore_early_media=true` and `return_ring_ready=false` require answer for the successful `call accepted` disposition.
- [Native answer hook](https://github.com/signalwire/freeswitch/blob/v1.11.0/src/switch_channel.c) and [stock FS PBX uuid_setvar usage](https://github.com/nemerald-voip/fspbx/blob/v2.4.0/resources/freeswitch_scripts/cnam_lookup.lua#L174-L178).
- [FreeSWITCH channel variables](https://developer.signalwire.com/freeswitch/reference/channel-variables/): session_in_hangup_hook makes the session available in the API hangup hook.

Reproduce: `bash Tests/run-runtime-lab.sh /path/to/stock-fspbx-v2.4.0` (local PostgreSQL, Lua and lua-cjson). The fixture executes actual module Lua using stock app.lua, PostgreSQL tables with relevant native schema types and a simulated session/bridge/database transport. The happy path starts without an existing mapping; a simulated answered outbound call writes it, then a distinct customer/DID inbound call consumes it.

24 checks passed: unanswered/authentication/hook refusal; real INSERT and partial-index UPSERT; distinct customer/DID; tenant and DID isolation; DND and expiry fallback; extension number bridge; failed claim release; restoration of native bridge settings; stock argv consumption; consumed row not reused; history retention; disabled and ambiguous DID rejection. Review regressions additionally cover formatted international prefixes, consume-hook DB connection failure with caller cancellation, answer-only originate success without the marker, complete DB write outage leaving the claim unavailable, no overwrite of unexpired claims, and replacement of expired claims by a new answered outbound call.

Regression checks: stock native module lifecycle / unit suite 10 tests, 85 assertions; runtime installation smoke 40 checks. No tracked core changes.

Not tested: real FreeSWITCH/SIP/media, live agent registration, actual carrier caller-ID rewriting or region-specific number-format conversion, production filesystem privileges, multi-node runtime behavior, or inbound queue-call capture through the unwired PHP adapter. No tenant, DID or live call activated. This is not a release qualification.
