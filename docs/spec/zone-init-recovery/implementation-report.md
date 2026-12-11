# Implementation Report — Zone Init Recovery (`1001`) & Home-Zone Routing

**Status:** Implemented  
**Date:** 2026-11-29  
**Navigation:** [README.md](README.md) · [research.md](research.md) · [requirements.md](requirements.md) · [design.md](design.md) · [contracts.md](contracts.md) · [tasks.md](tasks.md) · [verification.md](verification.md) · [deviations.md](deviations.md)

---

## Summary

Implemented end-to-end mitigation for recurring `1001` (`SERVER_ZONE_INIT_FAILED` / `"Production: failed (Failed to initialize zone)"`) task failures across home-zone AMF routing, `GameSessionGuard` recovery, home-zone caching/fallback, `ProduceBuffHandler`, and sibling task handlers while preserving the post-send no-retry invariant (`INV-001`) and fresh home-zone outbound-traffic caching (`INV-002`):

1. **Unified home-zone transport routing (`TASK-001`)**: `TsoAmfService::sendServerCall()` (`app/Services/TsoAmfService.php:188-193`) now passes `(int) $call->zoneID` (instead of raw `$targetZoneId`) to `TsoClientInterface::sendCommand()`. Home-zone commands (`queueTimedProduction`, self `applyBuff`, `stopProduction`, etc.) now reuse `tso:amf_session:{accountId}:{gen}:{dso_auth_user}` and ULS `/zones/{dso_auth_user}` established by `getZone()`, while explicit friend `$targetZoneId` overrides and direct `HttpTsoClient::sendCommand()` `null -> 0` behavior remain unchanged.
2. **Confirmed zone-init recovery & active-guard query (`TASK-002`)**: `GameSessionGuard` (`app/Services/Game/Session/GameSessionGuard.php:41-44, 168-181, 203-235`) adds `public static function isActiveFor(int $accountId): bool` and `confirmHomeZoneForInit()`, confirming `GameSessionRecovery::enterHomeZone($account)` after `$zoneInitDelay * $attempt` backoff (and once-per-call `renewGameIdentity` on `$attempt > 1`), delegating `1012`/`1005`/`SessionExpiredException` during zone confirmation to the call's takeover/single-relogin budget, and aborting immediately without replaying `$call()` when zone confirmation fails.
3. **Guard-aware fallback & production snapshot delegation (`TASK-003`)**: `HomeZoneRepository::get()` (`app/Services/Game/Zone/HomeZoneRepository.php:65`) gates `1001` stale-zone fallback on `! GameSessionGuard::isActiveFor((int) $account->id)` so `1001` bubbles to outer task recovery while read-only HTTP callers outside `GameSessionGuard` keep stale fallback. `Production\AmfZoneSnapshotProvider::forAccount()` (`app/Services/Game/Production/AmfZoneSnapshotProvider.php:26-29`) delegates to `$this->homeZones->get($account, $forceRefresh)`, enforcing `home_zone_cache_ttl_seconds` (`600s`) and `VersionedZoneCacheInvalidator`.
4. **`ProduceBuffHandler` `1001` classification (`TASK-004`)**: `ProduceBuffHandler` (`app/Services/Tasks/Handlers/ProduceBuffHandler.php:30, 84-87, 154-166`) includes `1001` in `SESSION_ERROR_CODES = [1001, 1005, 1012]`, throws `GameServerErrorException` pre-send for confirmed `SESSION_ERROR_CODES` regardless of `productionType`, logs `"Outcome unknown, NOT retrying"` on post-send `1001` from `queueOrder()`, and returns `tasks.produce_buff.unknown_outcome` (or `delivery_unconfirmed` on `deliverOrder()` `1001`).
5. **Sibling handler alignment (`TASK-005`)**: `ApplyBuffHandler` (`app/Services/Tasks/Handlers/ApplyBuffHandler.php:38`), `BuffAvailabilityManager` (`app/Services/Tasks/Execution/BuffAvailabilityManager.php:19`), and `CollectDailyLoginRewardHandler` (`app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php:25, 65, 86`) include `1001` in `SESSION_ERROR_CODES = [1001, 1005, 1012]` so pre-send reads release buffs and propagate `1001` to `GameSessionGuard`, while post-send daily login `1001` returns `tasks.daily_login.unknown_outcome` without retrying.

---

## Requirements completed

- `FR-001` — Effective home-zone routing in `TsoAmfService::sendServerCall()` ([verification.md](verification.md#traceability)).
- `FR-002` — `GameSessionGuard` `zone_init_errors` (`1001`) recovery with `enterHomeZone()` confirmation & `isActiveFor()` query.
- `FR-003` — `HomeZoneRepository::get()` guard-aware stale fallback gating & `Production\AmfZoneSnapshotProvider` TTL/invalidation delegation.
- `FR-004` — `ProduceBuffHandler` `1001` pre-send recovery & post-send `unknown_outcome` / `delivery_unconfirmed`.
- `FR-005` — Sibling handlers (`ApplyBuffHandler`, `BuffAvailabilityManager`, `CollectDailyLoginRewardHandler`) `1001` classification.
- `NFR-001` — Bounded retries (`max_action_attempts = 3`, `enterHomeZone = 3`, max `1` forced login) and `0` `getZone` outbound calls during `< 600s` fresh windows.
- `INV-001` — Post-send mutations (`queueOrder`, `deliverOrder`, `buildMine`, `upgradeMine`, `sendDailyLoginRewardOk`) are never auto-retried.
- `INV-002` — Fresh home-zone cache TTL (`600s`) and invalidation semantics preserved.
- `INV-003` — Strict per-account isolation of guard state, AMF locks, client IDs, session keys, and invalidation timestamps.
- `SEC-001` — Zero `.env` edits, zero secret leakage in logs/exceptions, and preserved `isValidBbUrl()` / `CURLOPT_FOLLOWLOCATION = false`.
- `OBS-001` — Safe structured diagnostics (`[ProduceBuff]` `"Outcome unknown, NOT retrying"`, `[GameSession]` recovery logs).
- `OBS-002` — Operator-visible `failed` state with `unknown_outcome` / `server_error` (never `"Production: failed (Failed to initialize zone)"`).
- `COMP-001` — Preserved public contracts for `HttpTsoClient::sendCommand()` (`null -> 0`) and `HomeZoneRepository::get()` (`$allowStaleFallback = true` outside guard).
- `COMP-002` — Preserved `BuildMineHandler`, `UpgradeMineHandler`, `Mines\AmfZoneSnapshotProvider`, database schema, and locale keys parity.

---

## Files changed

Observed via `git status --short` (excluding pre-existing untouched `M AGENTS.md` which does not belong to this package):

| File | Reason |
|---|---|
| `app/Services/TsoAmfService.php` | `TASK-001` / `FR-001`: Pass `(int) $call->zoneID` in `sendServerCall()` instead of raw `$targetZoneId` |
| `app/Services/Game/Session/GameSessionGuard.php` | `TASK-002` / `FR-002`: Add `isActiveFor(int $accountId)` and `confirmHomeZoneForInit()` `enterHomeZone()` confirmation on `1001` |
| `app/Services/Game/Zone/HomeZoneRepository.php` | `TASK-003` / `FR-003`: Gate `1001` stale fallback with `! GameSessionGuard::isActiveFor((int) $account->id)` |
| `app/Services/Game/Production/AmfZoneSnapshotProvider.php` | `TASK-003` / `FR-003`: Delegate `forAccount()` to `$this->homeZones->get($account, $forceRefresh)` |
| `app/Services/Tasks/Handlers/ProduceBuffHandler.php` | `TASK-004` / `FR-004`: Add `1001` to `SESSION_ERROR_CODES` and classify confirmed pre-send `SESSION_ERROR_CODES` for any `productionType` |
| `app/Services/Tasks/Handlers/ApplyBuffHandler.php` | `TASK-005` / `FR-005`: Add `1001` to `SESSION_ERROR_CODES` for `resolveHomeZoneData()` and `revalidateWithLiveHomeZone()` |
| `app/Services/Tasks/Execution/BuffAvailabilityManager.php` | `TASK-005` / `FR-005`: Add `1001` to `SESSION_ERROR_CODES` and `@throws` annotations on `refreshZoneFromServer()` |
| `app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php` | `TASK-005` / `FR-005`: Extract `SESSION_ERROR_CODES = [1001, 1005, 1012]` for pre-send `getLatestQuestList()` and post-send `sendDailyLoginRewardOk()` |
| `tests/Unit/Amf/TsoAmfZoneRoutingTest.php` | `TASK-001` (new): Verify home-zone vs friend-zone `sendCommand` routing, `null` `dso_auth_user` -> `0`, and shared home-zone session key reuse |
| `tests/Unit/Amf/StartTimedProductionEncodingTest.php` | `TASK-001`: Assert `$targetZoneId = 1601416` on `queueTimedProduction` `sendCommand` expectation |
| `tests/Feature/GameSessionRecoveryTest.php` | `TASK-002`: Verify `isActiveFor()` lifecycle/isolation and `1001` `enterHomeZone()` takeover/relogin/abort paths |
| `tests/Feature/RetryPolicyTest.php` | `TASK-002`: Verify `1001` backoff (`3s`, `6s`), identity renewal on attempt `2`, `enterHomeZone()` confirmation, and exhaustion |
| `tests/Feature/HomeZoneRepositoryTest.php` | `TASK-003`: Verify guard-active `1001` rethrow vs unguarded stale fallback & cross-account isolation |
| `tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php` | `TASK-003`: Verify 600s TTL caching, `VersionedZoneCacheInvalidator` refresh, and guard-active `1001` rethrow |
| `tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php` | `TASK-004`: Verify ProvisionHouse pre-send `1001`, post-send `unknown_outcome` + log assertion, and end-to-end `1001` recovery |
| `tests/Unit/Tasks/Handlers/RewardLifecycleTest.php` | `TASK-004` & `TASK-005`: Verify Bookbinder pre-send/post-send `1001` and DailyLogin pre-send/post-send `1001` behavior |
| `tests/Feature/HomeZoneCacheBuffTest.php` | `TASK-005`: Verify `BuffAvailabilityManager` and `ApplyBuffHandler` `1001` recovery without losing buffs or breaking `< 600s` caching |
| `docs/spec/README.md` | SDD Phase 8–9: Update `zone-init-recovery` row format and status (`Implemented`) |
| `docs/spec/zone-init-recovery/*` | SDD Phase 0–9 documentation (`README.md`, `research.md`, `requirements.md`, `design.md`, `contracts.md`, `tasks.md`, `verification.md`, `deviations.md`, `implementation-report.md`) |

---

## Tests

All runs below executed **after** the final PHP and test edits:

| Test | Result |
|---|---|
| Full PHPUnit suite (`$env:APP_ENV='testing'; $env:APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='; php -d memory_limit=512M vendor\bin\phpunit --no-progress`) | **PASS** — `OK (904 tests, 6224 assertions)`, `Time: 02:46.796, Memory: 238.00 MB`, exit `0` |
| TASK-001 AMF suite (`StartTimedProductionEncodingTest`, `RewardCommandsEncodingTest`, `HttpTsoClientMaintenanceTest`, `HttpTsoClientRedirectSafetyTest`, `TsoAmfZoneRoutingTest`) | **PASS** — `OK (30 tests, 243 assertions)` + `RetryPolicyTest`: `OK (11 tests, 73 assertions)` |
| TASK-002 Session recovery (`GameSessionRecoveryTest`, `RetryPolicyTest`, `GameClientIdentityTest`, `TsoSessionIsolationTest`) | **PASS** — `OK (55 tests, 454 assertions)` |
| TASK-003 Zone repo & snapshot (`HomeZoneRepositoryTest`, `Unit\Game\Production\AmfZoneSnapshotProviderTest`, `Unit\Game\Mines\AmfZoneSnapshotProviderTest`, `HomeZoneCacheBuffTest`, `BuffProducerControllerTest`) | **PASS** — `OK (33 tests, 222 assertions)` |
| TASK-004 `ProduceBuffHandler` (`ProduceBuffHandlerTest`, `RewardLifecycleTest`, `TaskActionResultPersistenceTest`) | **PASS** — `OK (48 tests, 297 assertions)` |
| TASK-005 Sibling handlers (`HomeZoneCacheBuffTest`, `RewardLifecycleTest`, `ScheduledTaskBuffTest`, `DailyLoginTaskSchedulingTest`) | **PASS** — `OK (77 tests, 433 assertions)` |

---

## Quality gates

| Gate | Result |
|---|---|
| PHPUnit full suite (`vendor\bin\phpunit --no-progress`, `memory_limit=512M`, ephemeral `APP_ENV=testing` + `APP_KEY`) | **PASS** — `OK (904 tests, 6224 assertions)`, exit `0` |
| Pint (`php -d memory_limit=512M vendor\bin\pint --test`) | **PASS** — `{"tool":"pint","result":"passed"}`, exit `0` |
| PHPStan (`$env:APP_ENV='local'; php -d memory_limit=512M vendor\bin\phpstan analyse`) | **PASS** — `[OK] No errors` (`507/507` files), exit `0` |
| Frontend build (`$env:APP_ENV='local'; npm run build`) | **PASS** — `php artisan tso:lang:export-frontend` + `vite build`, `✓ built in 40.51s`, exit `0` |
| Diff formatting (`git diff --check`) | **PASS** — exit `0` |
| Security audits (`composer audit --locked`, `npm audit` run at baseline) | **PRE-EXISTING ADVISORIES** — `24` Composer advisories across `10` packages; `7` npm advisories (`1` moderate, `6` high); zero dependencies added or modified |

---

## Deviations

- `DEV-001`: Executed full PHPUnit directly via `php -d memory_limit=512M vendor\bin\phpunit --no-progress` with ephemeral `APP_ENV=testing` + `APP_KEY` (and PHPStan / `npm run build` with ephemeral `APP_ENV=local`) instead of `php -d memory_limit=512M artisan test`, because `artisan test` spawns a child PHPUnit process at `128M` (`php.ini` default) and `.env` is intentionally absent (`AGENTS.md` / `SEC-001`). Live `.env` server startup and real game account checks are deferred to the operator. See [deviations.md](deviations.md).
- `DEV-002`: Installed `Py3AMF-0.9.1` via `pip` in the local Python environment with user authorization so the existing Python-backed AMF parser tests (`16/16`) execute cleanly; zero Composer or NPM dependencies were altered. See [deviations.md](deviations.md).

---

## Known limitations

- **Live `.env` server & real game account verification not performed**: `.env` is intentionally absent and forbidden to create or modify (`AGENTS.md`, `constitution.md` §14). Runtime behavior against live CipSoft ULS / GameServer endpoints should be verified in the operator's live environment via `[TsoAmf]`, `[GameSession]`, and `[ProduceBuff]` logs.
- **Pre-existing JS unit test failure (out of scope)**: Baseline `node --test tests/js/*.test.mjs` passed `29/30` with `1` pre-existing failure in `tests/js/taskActionList.test.mjs:66`; no frontend Vue/JS code was modified by this package.
- **Pre-existing locked dependency advisories**: Baseline `composer audit --locked` (`24` advisories across `10` packages) and `npm audit` (`7` advisories: `1` moderate, `6` high) were left unchanged because dependency upgrades require separate explicit approval.
- **Out-of-scope handlers**: Post-send `1001` handling in `CollectBuildingHandler`, `CollectPickupsHandler`, `SendSpecialistHandler`, `StartProductionHandler`, `StopProductionHandler`, `AccountSyncFetcher`, and `MarketOfferFetcher` remains outside this package's scope as documented in [research.md](research.md).

---

## Rollback

No database migrations, `.env` changes, or dependency updates were performed.

- **If uncommitted in the working tree** (restores only code/tests from this package while keeping unrelated `AGENTS.md` untouched):

  ```bash
  git checkout -- \
    app/Services/TsoAmfService.php \
    app/Services/Game/Session/GameSessionGuard.php \
    app/Services/Game/Zone/HomeZoneRepository.php \
    app/Services/Game/Production/AmfZoneSnapshotProvider.php \
    app/Services/Tasks/Handlers/ProduceBuffHandler.php \
    app/Services/Tasks/Handlers/ApplyBuffHandler.php \
    app/Services/Tasks/Execution/BuffAvailabilityManager.php \
    app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php \
    tests/Unit/Amf/StartTimedProductionEncodingTest.php \
    tests/Feature/GameSessionRecoveryTest.php \
    tests/Feature/RetryPolicyTest.php \
    tests/Feature/HomeZoneRepositoryTest.php \
    tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php \
    tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php \
    tests/Unit/Tasks/Handlers/RewardLifecycleTest.php \
    tests/Feature/HomeZoneCacheBuffTest.php
  rm tests/Unit/Amf/TsoAmfZoneRoutingTest.php
  ```

  (Optionally also run `git checkout -- docs/spec/README.md` and remove `docs/spec/zone-init-recovery/` if reverting documentation as well.)
- **If committed**: run `git revert <commit-sha>`.
- **Optional cache cleanup in deployed environments**: `php artisan cache:clear` drops any cached `tso:amf_session:*` entries cleanly.
