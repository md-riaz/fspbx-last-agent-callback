# Issue #1 compatibility evidence (2026-12-25)

Target: stock FS PBX v2.3.8, commit `dcda76d229cfba01263ee019dbd2f8926d142488`; original module commit `e7728d90e5fddc50c4d64339293c00c00294f79d`. Local Linux, PHP 8.4.27, stock Composer lock installed. No production data, system install, FreeSWITCH reload, call or live tenant access.

| Check | Result |
|---|---|
| Old enabled provider, `php artisan list --raw` | FAIL (expected reproduction): undefined `App\Services\DialplanTemplateCatalog::registerDirectory()`, exit 1 |
| Corrected module, stock `package:discover`, `module:enable LastAgentCallback --no-interaction` and `artisan list --raw` | PASS, all 3 lifecycle commands registered; exit 0 |
| Module PHP syntax and stock core tracked diff | PASS; 11 PHP files lint, no tracked core edits |
| Event adapter unit test | 2 tests, 4 assertions PASS; mock expectations now verified and valid UUID fixtures, rather than an unverified assertion count |
| Standalone `php Tests/Smoke/runtime-files.php` | 31 checks PASS against actual filesystem with synthetic DB/catalog callbacks |
| `bash -n Tests/run-stock-lab.sh` | PASS (syntax only) |
| Native PostgreSQL install/backfill/update/uninstall fixture | **UNRUN** (5 tests skip without a disposable lab). PostgreSQL 17.12 initdb succeeded but the execution environment denied creation of a local Unix socket (Operation not permitted), including the isolated retry. No assertion that DB lifecycle passed. |
| Real FreeSWITCH / replication / calls | UNRUN |

Run `bash Tests/run-stock-lab.sh /path/to/disposable-stock-fspbx` on a supported local machine before merging into a production release. The stock checkout must be clean at the pinned revision with Composer dependencies installed using `composer install --no-scripts`. The harness uses a temporary local PostgreSQL cluster, a synthetic schema and no network listener. Inspect the results before any separate deployment approval.
