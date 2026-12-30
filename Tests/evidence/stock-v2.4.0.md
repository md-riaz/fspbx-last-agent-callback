# Stock FS PBX v2.4.0 dialplan lifecycle qualification

Date: 2026-12-30. This supersedes the unrun PostgreSQL portion of the v2.3.8 qualification for the current compatibility target.

- Stock FS PBX commit: `1d2afe1759ceda4ff0426311235bc2c200bb9ed3` (v2.4.0).
- PHP 8.4.29, PHPUnit 11.5.58, PostgreSQL 17 (dedicated disposable loopback cluster, no production data).
- Stock Composer dependencies from the same version, no core patches. Native FS PBX `modules:configure` exercised with synthetic settings and a temporary script directory.
- Reproduce: `bash Tests/run-stock-lab.sh /path/to/disposable-stock-fspbx-v2.4.0`. The optional `PGBIN` and `PG_LAB_PORT` parameters select the local binaries and unused loopback port.

## Results

| Check | Result |
| --- | --- |
| Stock module enable and install/update/uninstall command discovery | PASS |
| Native configure, including migration, repeated configure and native uninstall | PASS |
| Stock catalog seeding, existing-domain backfill and new-domain bootstrap | PASS |
| Disabled-by-default order-45 XML, native detail rows, idempotence | PASS |
| Existing tenant edits and administrator-disabled catalog preserved on update | PASS |
| Exact legacy disabled catalog migration, unknown custom conflict refusal | PASS |
| Active-route uninstall refusal, dormant tenant route and history table preserved | PASS |
| Explicit uninstall/reinstall resets inclusion; new routes remain dormant | PASS |
| Independent PostgreSQL session holding lifecycle lock: concurrent command refuses before mutation; retry succeeds | PASS |
| PHP feature and unit tests | 10 tests, 85 assertions |
| Filesystem fixture | 40 checks; includes partial restoration cleanup, installation directory rollback, lock refusal and recovery |
| PHP lint, Bash syntax, whitespace and tracked core diff | PASS |

The earlier stock v2.3.8 evidence is retained for provenance. The current qualification does not include the recorder feature suite, real SIP/FreeSWITCH Lua call execution, replication, or privileged production filesystem ownership. No tenant or DID was activated, and no calls were made. Those are separate acceptance gates.
