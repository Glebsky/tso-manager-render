# Design — Zone Init Recovery (`1001`) & Home-Zone Routing

**Status:** Implemented  
**Navigation:** [README.md](README.md) · [research.md](research.md) · [requirements.md](requirements.md) · [contracts.md](contracts.md) · [tasks.md](tasks.md) · [verification.md](verification.md) · [deviations.md](deviations.md) · [implementation-report.md](implementation-report.md)

---

## Current behavior

1. `TsoAmfService::sendServerCall()` (`app/Services/TsoAmfService.php:188-193`) builds `$call` with `$call->zoneID = $targetZoneId ?? (int) $account->dso_auth_user;` (line 160), but forwards `$targetZoneId` (`null` for `queueTimedProduction` and 10 other home-zone methods) to `TsoClientInterface::sendCommand()`. `HttpTsoClient::sendCommand()` (`app/Services/Amf/Transport/HttpTsoClient.php:502`) converts `null` to `0`, resolving a separate session (`tso:amf_session:{id}:{gen}:0` and ULS `/zones/0`) instead of sharing the `CMD_ZONE_LOGIN(1002)` home-zone session (`tso:amf_session:{id}:{gen}:{dso_auth_user}`).
2. `Production\AmfZoneSnapshotProvider::forAccount()` (`app/Services/Game/Production/AmfZoneSnapshotProvider.php:26-36`) short-circuits to `$account->zone_data` whenever `! $forceRefresh && ! empty($account->zone_data)` has buildings, ignoring `home_zone_cache_ttl_seconds` (`600s`) and `VersionedZoneCacheInvalidator`.
3. `HomeZoneRepository::get()` (`app/Services/Game/Zone/HomeZoneRepository.php:62-79`) suppresses `GameServerErrorException(1001)` via `$allowStaleFallback` even while executing inside an outer `GameSessionGuard::run()`.
4. `GameSessionGuard::attempt()` (`app/Services/Game/Session/GameSessionGuard.php:160-178`) sleeps and optionally renews identity on `1001`, then retries `$call()` directly without confirming `GameSessionRecovery::enterHomeZone($account)`.
5. `ProduceBuffHandler` (`[1005, 1012]`), `ApplyBuffHandler` (`[1005, 1012]`), `BuffAvailabilityManager` (`[1005, 1012]`), and `CollectDailyLoginRewardHandler` (`[1005, 1012]`) omit `1001` from `SESSION_ERROR_CODES`.

---

## Target flow

### Transport routing (`FR-001`)

```text
TsoAmfService::<method>($account, ..., ?int $targetZoneId = null)
  └─▶ sendServerCall(..., $targetZoneId)
        ├─ $call = buildServerCall(...)  // $call->zoneID = $targetZoneId ?? (int) $account->dso_auth_user
        └─ client->sendCommand($account, $call, ..., (int) $call->zoneID)
              └─ HttpTsoClient::dispatchCommand($account, $effectiveZoneId, ...)
                    ├─ Home commands  ──▶ tso:amf_session:{id}:{gen}:{dso_auth_user} (ULS /zones/{dso_auth_user})
                    └─ Friend commands ─▶ tso:amf_session:{id}:{gen}:{friendId}      (ULS /zones/{friendId})
```

### Task execution with pre-send `1001` recovery (`FR-002`, `FR-003`, `FR-004`, `FR-005`)

```text
ActionRetryPolicy::execute()
  └─▶ GameSessionGuard::run($account, label, $call)   [sets static $active[$accountId] = true]
        └─▶ Task Handler (ProduceBuff / ApplyBuff / BuildMine / UpgradeMine / CollectDailyLoginReward)
              ├─ Pre-send read (HomeZoneRepository::get / refresh / getLatestQuestList)
              │     ├─ Fresh (< 600s, un-invalidated) ─▶ 0 AMF calls, returns cached zone_data
              │     └─ Stale / invalidated / forceRefresh ─▶ live AMF read
              │           └─ 1001?
              │                 ├─ HomeZoneRepository::get checks isActiveFor($account->id) === true ─▶ NO stale fallback; rethrows 1001
              │                 ├─ Handler classifies 1001 in SESSION_ERROR_CODES ─▶ releases any acquired buff & rethrows 1001
              │                 └─ GameSessionGuard::attempt() catches 1001 (if $attempt < $maxAttempts):
              │                       ├─ if $attempt > 1 && ! $tookOver ─▶ renewGameIdentity($account, $attemptIdentity)
              │                       ├─ Sleep($zoneInitDelay * $attempt)
              │                       ├─ enterHomeZone($account)
              │                       │     ├─ 0 + non-empty buildings ─▶ retry $call()
              │                       │     ├─ 1012 / 1005 / SessionExpiredException ─▶ existing takeOver / single relogin ─▶ retry $call()
              │                       │     └─ 1001 / exhausted / RuntimeException ─▶ throw (DO NOT replay $call())
              │                       └─ retry $call()
              └─ Post-send mutation ($postSend = true: queueOrder / deliverOrder / buildMine / upgradeMine / sendDailyLoginRewardOk)
                    └─ 1001 / 1005 / 1012 / null / Throwable ─▶ log "Outcome unknown, NOT retrying" ─▶ TaskActionResult::failed(unknown_outcome)
```

### Read-only HTTP API endpoints outside `GameSessionGuard` (`FR-003`, `COMP-001`)

```text
BuffProducerController / BuildableDepositController / UpgradableMineController
  └─▶ ListService -> AmfZoneSnapshotProvider::forAccount() -> HomeZoneRepository::get()
        ├─ GameSessionGuard::isActiveFor($account->id) === false
        ├─ HomeZoneRepository::refresh() runs its own GameSessionGuard::run() (sets & clears $active in finally)
        └─ If refresh() exhausts retries with 1001:
              └─ $active is false again ─▶ $allowStaleFallback === true ─▶ returns stale persisted zone (<= 3600s) if available
```

---

## Components

| Component | Responsibility | Must not do |
|---|---|---|
| `TsoAmfService` (`app/Services/TsoAmfService.php`) | Build AMF VOs, resolve effective `$call->zoneID`, pass `(int) $call->zoneID` to `TsoClientInterface::sendCommand()` | Rewrite `$targetZoneId` to `0` when `dso_auth_user` is set; perform retries or logins |
| `HttpTsoClient` (`app/Services/Amf/Transport/HttpTsoClient.php`) | Acquire per-account AMF lock, manage `tso:amf_session:{id}:{gen}:{zoneId}`, send AMF HTTP POST without following redirects | Retry `3xx`/ambiguous mutations; mix sessions across accounts or zones |
| `GameSessionGuard` (`app/Services/Game/Session/GameSessionGuard.php`) | Own per-account recovery budget (`1001`, `1005`, `1012`, `SessionBusy`, `SessionExpired`), confirm `enterHomeZone()`, expose `isActiveFor(int $accountId)` | Retry post-send `ActionOutcomeException`; leak `self::$active[$accountId]` on exception |
| `GameSessionRecovery` (`app/Services/Game/Session/GameSessionRecovery.php`) | Provide `renewGameIdentity()`, `reauthenticate()`, `enterHomeZone()` (`CMD_ZONE_LOGIN = 1002`) | Replay caller mutations; own forced-login budget across retries |
| `HomeZoneRepository` (`app/Services/Game/Zone/HomeZoneRepository.php`) | Enforce `home_zone_cache_ttl_seconds` & `VersionedZoneCacheInvalidator`, persist only `errorCode === 0` snapshots, gate `1001` stale fallback on `! GameSessionGuard::isActiveFor()` | Suppress `1001` with stale data while an outer `GameSessionGuard` is active; persist non-zero error snapshots |
| `Production\AmfZoneSnapshotProvider` (`app/Services/Game/Production/AmfZoneSnapshotProvider.php`) | Wrap `HomeZoneRepository::get($account, $forceRefresh)` into `ZoneSnapshot` | Bypass `HomeZoneRepository` TTL/invalidation via raw `$account->zone_data` |
| `ProduceBuffHandler` (`app/Services/Tasks/Handlers/ProduceBuffHandler.php`) | Validate params/policy, throw `GameServerErrorException` pre-send on `[1001, 1005, 1012]` for any `productionType`, return `unknown_outcome` / `delivery_unconfirmed` post-send | Retry `deliverOrder` or `queueOrder` post-send; map post-send `1001` to `game_error` |
| `ApplyBuffHandler` (`app/Services/Tasks/Handlers/ApplyBuffHandler.php`) | Acquire/release buff, validate building, rethrow `[1001, 1005, 1012]` from `resolveHomeZoneData` & `revalidateWithLiveHomeZone` | Swallow `1001` into stale `zone_data` or `BuildingNotBuffableException` |
| `BuffAvailabilityManager` (`app/Services/Tasks/Execution/BuffAvailabilityManager.php`) | Track per-run star-menu buff inventory; rethrow `[1001, 1005, 1012]` on `refreshZoneFromServer()` | Mark buffs `depleted` or save `refreshed_from_server = true` when zone refresh hits `1001` |
| `CollectDailyLoginRewardHandler` (`app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php`) | Rethrow `[1001, 1005, 1012]` on pre-send quest read; return `unknown_outcome` on post-send `[1001, 1005, 1012]` | Retry `sendDailyLoginRewardOk` post-send; map post-send `1001` to `game_error` |

---

## Dependency direction

```text
HTTP Controllers / Console / Jobs
  └─▶ Task Execution (ActionRetryPolicy, SingleActionExecutor, StepRunner) / List Services
        └─▶ Task Handlers & Availability (ProduceBuffHandler, ApplyBuffHandler, BuffAvailabilityManager, CollectDailyLoginRewardHandler)
              └─▶ Game Services (Production\AmfZoneSnapshotProvider, HomeZoneRepository, GameSessionGuard, GameSessionRecovery)
                    └─▶ Transport & Persistence (TsoAmfService -> TsoClientInterface/HttpTsoClient, Account)
```

- `HomeZoneRepository` already receives `GameSessionGuard` in its constructor (`app/Services/Game/Zone/HomeZoneRepository.php:34`); querying `GameSessionGuard::isActiveFor((int) $account->id)` adds zero new dependency edges or cycles.
- `TsoAmfService` depends only on `TsoClientInterface`, `GameResponseValidator`, and `GameClientIdentity`.

---

## Data and transaction boundary

- No database migrations or multi-table transactions are added or modified.
- `HomeZoneRepository::persist()` (`app/Services/Game/Zone/HomeZoneRepository.php:170-188`) updates `accounts.zone_data`, `last_sync_at`, and `status = 'online'` strictly after `errorCode === 0` is confirmed, preserving `friends`.
- `BuffAvailabilityManager::saveSessionState()` (`app/Services/Tasks/Execution/BuffAvailabilityManager.php:195-200`) is called only after successful buff deduction, release, or explicit exhaustion—never before `refreshZoneFromServer()` throws `1001`.

---

## Error model

| Condition | Domain/Application error | HTTP / Task mapping | Retryable |
|---|---|---|---|
| Pre-send `1001` (`SERVER_ZONE_INIT_FAILED`) in task handler / `HomeZoneRepository` | `GameServerErrorException(1001)` (`code = 1001`) | Task step/task `failed` if recovery exhausts; API `502` JSON via `HasApiPresentation` if unguarded & no stale fallback | Pre-send only via `GameSessionGuard` (`<= max_action_attempts`, `enterHomeZone` confirmed) |
| `enterHomeZone()` returns `1001` after its 3 internal attempts | `GameServerErrorException(1001)` | Aborts `GameSessionGuard` without replaying `$call()`; task `failed` | No (exhausted) |
| `enterHomeZone()` returns `1012` / `1005` / `SessionExpiredException` | `GameServerErrorException` / `SessionExpiredException` | Single takeover (`1012`) / single forced login (`relogin`), then retry `$call()` if confirmed | Bounded (`1` takeover + `1` forced login) |
| Post-send `1001` from `queueOrder` (`ProduceBuffHandler`) | `TaskActionResult::failed(unknown_outcome)` -> `ActionOutcomeException` | Task/step `failed` with `tasks.produce_buff.unknown_outcome` | **Never** (`INV-001`) |
| Post-send `1001` from `deliverOrder` (`ProduceBuffHandler`) | `TaskActionResult::failed(delivery_unconfirmed)` -> `ActionOutcomeException` | Task/step `failed` with `tasks.produce_buff.delivery_unconfirmed` | **Never** (`INV-001`) |
| Post-send `1001` from `sendDailyLoginRewardOk` (`CollectDailyLoginRewardHandler`) | `TaskActionResult::failed(unknown_outcome)` -> `ActionOutcomeException` | Task/step `failed` with `tasks.daily_login.unknown_outcome` | **Never** (`INV-001`) |
| Read-only HTTP endpoint `1001` with stale zone (`<= 3600s`) | Caught in `HomeZoneRepository::get()` | HTTP `200` with stale zone data | Internally retried in `refresh()` before fallback |
| `SessionBusyException` (AMF lock timeout) | `SessionBusyException` | Task `failed` if budget exhausted; API `500` redacted | Yes (wait `session_busy_retry_delay`, no relogin) |

---

## Idempotency and concurrency

- **AMF transport mutex**: `tso:amf_lock:{accountId}` (`HttpTsoClient.php:487`, `GameClientIdentity.php:41`) serializes AMF calls and identity compare-and-swap rotation per account.
- **Reward/production compound lock**: `reward-production:account:{accountId}` (`AccountRewardProductionLock.php:24`) prevents concurrent `ProduceBuffHandler` / `CollectDailyLoginRewardHandler` sequences on the same account.
- **Unified home-zone session key**: `tso:amf_session:{accountId}:{gen}:{dso_auth_user}` is now shared by `getZone($account)` (`CMD_ZONE_LOGIN = 1002`) and every home-zone command, preventing split `:0` vs `:{dso_auth_user}` sessions from competing and provoking `1001`/`1012`.
- **Per-process guard state**: `GameSessionGuard::$active[$accountId]` is scoped to the current PHP process's synchronous call stack and released in `finally`.
- **At-most-once mutation rule**: `$postSend = true` in `ProduceBuffHandler` and `try` block in `CollectDailyLoginRewardHandler` prevent `1001` (or any exception) from re-entering `GameSessionGuard` after dispatch.

---

## Compatibility

- **API**: Response payloads for `BuffProducerController`, `BuildableDepositController`, `UpgradableMineController`, `ScheduledTask` endpoints remain unchanged; read-only endpoints keep `1001` stale fallback outside `GameSessionGuard`.
- **DB**: Zero schema or migration changes.
- **Jobs/Queues**: Queue job payloads, `TaskStateMachine`, and `StepOutcome` formats remain unchanged; Bookbinder/ProvisionHouse/DailyLogin post-send `1001` cleanly records `failed` step outcome with `unknown_outcome`.
- **Cache**: `tso:amf_session:{accountId}:{gen}:{zoneId}`, `tso:client_id:{accountId}`, `home-zone:invalidated-at:{accountId}`, `buff_avail:*` key formats remain unchanged; home-zone commands stop creating orphan `:0` session keys.

---

## Migration and rollback

- No database or configuration migrations are needed (`config/game.php` already declares `tasks.zone_init_errors = [1001]` and `tasks.zone_init_retry_delay = 3`).
- Rollback: revert the changed PHP service/handler files and associated tests via `git checkout -- <changed files>` (or `git revert` of the implementation commit). No cache flush or schema rollback is required, though `php artisan cache:clear` may optionally drop stale session keys.

---

## Alternatives rejected

### ALT-001 — Retry `queueOrder` or `sendDailyLoginRewardOk` post-send on `1001`

- **Option**: Throw `GameServerErrorException(1001)` after `queueOrder` / `sendDailyLoginRewardOk` so `GameSessionGuard` retries the command.
- **Rejected because**: Violates `INV-001`. Once the AMF HTTP POST leaves the client, a `1001` response cannot prove the server did not partially process or enqueue the order before returning an error; replaying the mutation risks duplicate resource spending or duplicate production orders.

### ALT-002 — Force live `getZone` on every step regardless of `home_zone_cache_ttl_seconds`

- **Option**: Change `ProduceBuffHandler` (all `productionType`s) and `ApplyBuffHandler` to always call `forAccount($account, true)` / `refresh()`.
- **Rejected because**: Each `getZone` payload is ~0.5–1.5 MB (`config/game.php:185`), dramatically increasing outbound bandwidth and breaking `HomeZoneCacheBuffTest` (`INV-002`, `0` `getZone` calls when `zone_data` is fresh `< 600s`). Delegating `Production\AmfZoneSnapshotProvider` to `HomeZoneRepository::get()` enforces the 600s TTL and invalidation markers while preserving zero extra reads during fresh windows.

### ALT-003 — Remove `$allowStaleFallback` completely from `HomeZoneRepository::get()`

- **Option**: Delete the `1001` stale-fallback branch in `HomeZoneRepository::get()`.
- **Rejected because**: Read-only HTTP list endpoints (`BuffProducerController`, `BuildableDepositController`, `UpgradableMineController`) run outside an outer `GameSessionGuard` and rely on graceful stale degradation (`<= 3600s`) during transient zone initialization (`HomeZoneRepositoryTest::test_get_falls_back_to_stale_zone_when_live_read_fails_with_1001`, `COMP-001`).

### ALT-004 — Thread a new `$allowStaleFallback` parameter through `ZoneSnapshotProviderInterface`

- **Option**: Change `ZoneSnapshotProviderInterface::forAccount()` signatures in `Production` and `Mines` to pass `$allowStaleFallback = false` from task handlers.
- **Rejected because**: `BuffProducerListService`, `MineTargetListService`, and task handlers share `ZoneSnapshotProviderInterface` and `HomeZoneRepository` already wraps `GameSessionGuard`. Exposing `GameSessionGuard::isActiveFor(int $accountId): bool` solves the distinction cleanly for ALL task handlers (including `ApplyBuffHandler`, `BuildMineHandler`, `UpgradeMineHandler`, `ProduceBuffHandler`) without altering provider interfaces (`COMP-001`, `COMP-002`).
