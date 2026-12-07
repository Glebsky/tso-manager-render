# Phase 1 Research — Zone Init Recovery (`1001`) & Home-Zone Routing

**Status:** Implemented  
**Navigation:** [README.md](README.md) · [requirements.md](requirements.md) · [design.md](design.md) · [contracts.md](contracts.md) · [tasks.md](tasks.md) · [verification.md](verification.md) · [deviations.md](deviations.md) · [implementation-report.md](implementation-report.md)

---

## 1. Root-Cause Chain for Recurring `1001` (`SERVER_ZONE_INIT_FAILED`)

Production failures of the form `"Production: failed (Failed to initialize zone)"` are caused by five interacting gaps verified across transport, session recovery, zone caching, and task handlers:

1. **Home-zone commands route via `zoneId = 0` instead of `dso_auth_user`** (`app/Services/TsoAmfService.php:155-193`, `app/Services/Amf/Transport/HttpTsoClient.php:483-560`):
   - `TsoAmfService::buildServerCall()` sets `$call->zoneID = $targetZoneId ?? (int) $account->dso_auth_user;` (`app/Services/TsoAmfService.php:160`).
   - However, `TsoAmfService::sendServerCall()` passes the raw `$targetZoneId` argument—not `$call->zoneID`—to `$this->client->sendCommand(...)` (`app/Services/TsoAmfService.php:188-193`).
   - Methods that omit `$targetZoneId` (`queueTimedProduction` at line 460, `applyBuff` for self at line 328, `buildBuilding` at line 289, `upgradeBuilding` at line 301, `stopProduction` at line 271, `startProduction` at line 281, `executePickup` at line 343, `collectCollectible` at line 355, `sendSpecialist` at line 434, `getMarketOffers` at line 236, `getFriendList` at line 254) pass `null` into `HttpTsoClient::sendCommand()`.
   - `HttpTsoClient::sendCommand()` passes `$targetZoneId ?? 0` (`app/Services/Amf/Transport/HttpTsoClient.php:502`) to `dispatchCommand()`.
   - Meanwhile, `TsoAmfService::getZone($account)` explicitly passes `$zoneId = (int) $account->dso_auth_user` (`app/Services/TsoAmfService.php:201, 216`).
   - Consequently, `CMD_ZONE_LOGIN(1002)` stores its resolved session under `tso:amf_session:{accountId}:{gen}:{dso_auth_user}`, while `queueTimedProduction` and other home-zone commands miss that key, look up `tso:amf_session:{accountId}:{gen}:0`, resolve ULS `POST .../zones/0` (`HttpTsoClient.php:260`) or legacy `/Z{ms}` with `zoneID=0` (`HttpTsoClient.php:411`), and open a second session/DSId against zone `0`.

2. **`Production\AmfZoneSnapshotProvider` bypasses `HomeZoneRepository` TTL and invalidation for `productionType !== 2`** (`app/Services/Game/Production/AmfZoneSnapshotProvider.php:26-36`):
   - When `$forceRefresh === false` (used by `ProduceBuffHandler` for `production_type !== 2`, e.g., ProvisionHouse at `ProduceBuffHandler.php:80-82`), `AmfZoneSnapshotProvider::forAccount()` checks `if (! $forceRefresh && ! empty($account->zone_data))` and returns `ZoneSnapshot::fromData($account->zone_data)` directly if `buildingCount() > 0`.
   - It never calls `HomeZoneRepository::get()`, so it ignores `game.home_zone_cache_ttl_seconds` (`600` seconds, `config/game.php:191`) and `VersionedZoneCacheInvalidator::homeZoneInvalidatedAt()` (`app/Services/Game/Zone/VersionedZoneCacheInvalidator.php:22-35`).
   - By contrast, `Mines\AmfZoneSnapshotProvider::forAccount()` (`app/Services/Game/Mines/AmfZoneSnapshotProvider.php:39-41`) delegates to `$this->homeZones->get($account, $forceRefresh, self::ZONE_CACHE_TTL_SECONDS, allowStaleFallback: true)`.

3. **`HomeZoneRepository::get()` masks `1001` with stale `zone_data` even inside an active `GameSessionGuard`** (`app/Services/Game/Zone/HomeZoneRepository.php:48-80`, `app/Services/Game/Session/GameSessionGuard.php:31-60`):
   - `HomeZoneRepository::get()` defaults `$allowStaleFallback = true` and catches `GameServerErrorException` with `(int) $e->getCode() === 1001`, returning `$this->stale($account, $maxStaleAgeSeconds)` (`<= 3600s`).
   - When a task action runs inside `ActionRetryPolicy::execute()` (`app/Services/Tasks/Execution/ActionRetryPolicy.php:31-52`), the outer `GameSessionGuard::run()` marks `self::$active[$accountId] = true` (`GameSessionGuard.php:50-58`).
   - The inner `HomeZoneRepository::refresh()` call to `$this->guard->run()` returns `$call()` immediately because `isset(self::$active[$accountId])` (`GameSessionGuard.php:50-52`), intending for errors to bubble to the outer guard.
   - However, `HomeZoneRepository::get()` intercepts `1001` and returns stale data before it ever reaches the outer `GameSessionGuard`, so pre-mutation recovery never runs and the subsequent mutation (`queueOrder`, `applyBuff`, `buildMine`, `upgradeMine`) hits an uninitialized zone (`1001`).

4. **`GameSessionGuard::attempt()` retries `$call()` after `1001` without confirming `enterHomeZone()`** (`app/Services/Game/Session/GameSessionGuard.php:160-178`):
   - In the `zoneInitCodes` (`[1001]`) branch, `attempt()` optionally renews identity (`renewGameIdentity()` when `$attempt > 1 && ! $tookOver`), sleeps `$zoneInitDelay * $attempt`, and then immediately executes `continue` to replay `$call()`.
   - Unlike `takeOver()` (`GameSessionGuard.php:200-218`) and `relogin()` (`GameSessionGuard.php:226-241`), it never calls `$this->recovery->enterHomeZone($account)` (`CMD_ZONE_LOGIN = 1002` with bounded retries in `GameSessionRecovery.php:83-107`) to confirm the zone actually finished initializing before replaying `$call()`.

5. **`ProduceBuffHandler` and sibling handlers exclude `1001` from `SESSION_ERROR_CODES`** (`ProduceBuffHandler.php:30, 84, 154`, `ApplyBuffHandler.php:38, 191, 239`, `BuffAvailabilityManager.php:19, 345`, `CollectDailyLoginRewardHandler.php:62, 83`):
   - `ProduceBuffHandler` sets `SESSION_ERROR_CODES = [1005, 1012]`, restricts pre-send session-code throwing to `$productionType === 2`, and post-send treats `1001` from `queueOrder` as a regular game error (`tasks.produce_buff.game_error` -> `"Production: failed (Failed to initialize zone)"`) instead of `unknown_outcome`.
   - `ApplyBuffHandler` (`[1005, 1012]`), `BuffAvailabilityManager` (`[1005, 1012]`), and `CollectDailyLoginRewardHandler` (`[1005, 1012]`) fail to classify `1001` as a session/zone-init error pre-send or post-send.

---

## 2. Protocol Evidence (`docs/references/client_scripts.txt`)

- **Error constant and server-error routing**:
  - `client_scripts.txt:70488-70500`: `SERVER_ERROR_CODES:int = 1000`, `SERVER_ZONE_INIT_FAILED:int = 1001`, `SERVER_NO_VALID_SESSION:int = 1005`, `NEWER_SESSION_DETECTED:int = 1012`.
  - `client_scripts.txt:70720-70721`: `ERROR_CODES.toString(SERVER_ZONE_INIT_FAILED)` returns `"ZoneInitFailed"`.
  - `client_scripts.txt:465429-465438`: any server result with `_local_2.errorCode >= ERROR_CODES.SERVER_ERROR_CODES` (`1000`) routes to `this.handleServerErrorCodes(_arg_1, _local_2)`.
  - `client_scripts.txt:465240-465257`: `handleServerErrorCodes` handles `ERROR_CODES.SERVER_ZONE_INIT_FAILED` (`1001`) by setting `mConnectionLost = true`, logging to BigBrother, displaying `"ServerZoneInitFailed"`, and redirecting the client (`this.handleRedirectClient`)—it is a server/zone-initialization failure, not a business rule rejection.
- **Zone ID routing and endpoint reuse in the Flash client**:
  - `client_scripts.txt:465126-465147`: `SendMessagetoServer(_arg_1:int, _arg_2:int, _arg_3:Object, _arg_4:Responding=null)` checks `(this.mLastVisitedZoneID == _arg_2) && (this.mLastResultServerName != "")` to send directly to `this.mLastResultServerName`; otherwise it resolves the server via `new cBigBrotherMessage(_arg_1, _arg_2, _arg_3, true, _arg_4)`.
  - `client_scripts.txt:462644-462678`: `cBigBrotherMessage` posts `zoneID = _arg_2`, `DSOAUTHTOKEN`, `DSOAUTHUSER` to `Z{timestamp}`.
  - `client_scripts.txt:464894-464900`: `SendMessageDirectlyToServer` assigns `_local_6.zoneID = _arg_2`.
  - `client_scripts.txt:465624`, `309489`, `464831`: home-zone commands (`GET_ZONE_ON_LOGIN`, `TRADE_GET_UPDATES`, `GET_FRIEND_LIST`) always pass `this.mGameInterface.mCurrentViewedZoneID` (the player's home zone ID = `dsoAuthUser`), never `0`.

---

## 3. Transport, Session & Repository Layer Findings

### 3.1 `TsoAmfService` (`app/Services/TsoAmfService.php`)
- `ERROR_NEWER_SESSION = 1012` (line 27), `ERROR_ZONE_INIT_FAILED = 1001` (line 30), `CMD_ZONE_LOGIN = 1002` (line 46), `CMD_GET_ZONE = 1001` (line 44).
- `buildServerCall()` (lines 155-166): `$call->zoneID = $targetZoneId ?? (int) $account->dso_auth_user;`.
- `sendServerCall()` (lines 188-193): invokes `$this->client->sendCommand($account, $call, $destination, $operation, $source, $targetZoneId)`.
- Callers passing explicit `$targetZoneId`: `getZone()` (`$zoneId = $targetZoneId ?? (int) $account->dso_auth_user`, lines 201, 216, 227), `applyBuff()` when `$targetZoneId` is non-null (line 328), `sendBuildingSelectedQuestTrigger()` (line 377), `sendDailyLoginRewardOk()` (line 389), `deliverProduction()` (line 395), `getLatestQuestList()` (line 414).
- Callers passing `null` (falling back to `$zoneId = 0` in `HttpTsoClient::sendCommand`): `getMarketOffers()` (236), `getFriendList()` (254), `stopProduction()` (271), `startProduction()` (281), `buildBuilding()` (289), `upgradeBuilding()` (301), `applyBuff()` self-scope (328), `executePickup()` (343), `collectCollectible()` (355), `sendSpecialist()` (434), `queueTimedProduction()` (460).

### 3.2 `HttpTsoClient` & `TsoClientInterface` (`app/Services/Amf/Transport/`)
- `TsoClientInterface::sendCommand()` (`TsoClientInterface.php:27`) accepts `?int $targetZoneId = null`.
- `HttpTsoClient::sendCommand()` (`HttpTsoClient.php:483-506`) acquires `Cache::lock("tso:amf_lock:{$accountId}", ...)` (`INV-004` per-account mutex) and calls `dispatchCommand($account, $targetZoneId ?? 0, ...)` (line 502).
- `HttpTsoClient::dispatchCommand()` (`HttpTsoClient.php:516-653`):
  - In-memory key: `$accountId.':'.$zoneId` (line 519).
  - Shared Redis/Cache key: `tso:amf_session:{$accountId}:{$gen}:{$zoneId}` (`sharedSessionKey()` lines 95-98, sliding TTL `game.session_ttl_seconds` = `1800`s at lines 135-142 and `config/game.php:176`).
  - ULS URL resolution (`resolveUnifiedServerUrl()` lines 252-345): `POST .../zones/{$targetZoneId}` (line 260).
  - Legacy URL resolution (`resolveLegacyServerUrl()` lines 352-476): `POST .../Z{ms}` with `zoneID=$targetZoneId` (line 411).
  - Redirect safety (`HttpTsoClient.php:597-628`): `CURLOPT_FOLLOWLOCATION => false`; HTTP `3xx` throws `RuntimeException` without replaying POST.
  - Note: `tests/Unit/Amf/HttpTsoClientRedirectSafetyTest.php:41-44, 75-83` invokes `$client->sendCommand($account, ...)` directly with reflection key `'984202:0'`, so keeping `$targetZoneId ?? 0` in `HttpTsoClient::sendCommand()` preserves compatibility (`COMP-001`).

### 3.3 `GameSessionGuard` & `GameSessionRecovery` (`app/Services/Game/Session/`)
- `config/game.php:88-125`:
  - `tasks.max_action_attempts = 3` (line 90)
  - `tasks.relogin_errors = [1005]` (line 100)
  - `tasks.transport_retry_errors = [1012]` (line 109)
  - `tasks.zone_init_errors = [1001]` (line 117)
  - `tasks.zone_init_retry_delay = 3` (line 118)
  - `tasks.session_busy_retry_delay = 5` (line 124)
- `GameSessionGuard` (`GameSessionGuard.php:31-242`):
  - Re-entrancy map: `private static array $active = [];` (lines 33-34). `run()` returns `$call()` directly when `isset(self::$active[$accountId])` (lines 50-52), and clears `unset(self::$active[$accountId])` in `finally` (lines 54-59). Currently has NO public `isActiveFor(int $accountId): bool` accessor.
  - `attempt()` handles `SessionBusyException` (lines 97-106), `SessionExpiredException` (lines 107-117), `1012` takeover (`takeOver()`, lines 126-144, 200-218), `1005` single forced login (`relogin()`, lines 146-158, 226-241), and `zoneInitCodes` (`[1001]`, lines 160-178).
  - In `zoneInitCodes` (`lines 160-178`), when `$attempt < $maxAttempts`, it calls `renewGameIdentity` if `$attempt > 1 && ! $tookOver`, sleeps `$zoneInitDelay * $attempt`, and calls `continue` without `enterHomeZone($account)`.
- `GameSessionRecovery::enterHomeZone(Account $account, int $maxAttempts = 3)` (`GameSessionRecovery.php:83-107`):
  - Executes read-only `CMD_ZONE_LOGIN(1002)` via `$this->amf->getZone($account)`, retrying internally up to `$maxAttempts = 3` on `1001` (3s sleep) or `1012` (2s sleep).
  - Throws `RuntimeException` on missing/malformed `errorCode` or empty `buildings`, or `GameServerErrorException($code, ...)` when `$code !== 0`.

### 3.4 `HomeZoneRepository`, `VersionedZoneCacheInvalidator`, & Snapshot Providers
- `HomeZoneRepository` (`app/Services/Game/Zone/HomeZoneRepository.php:29-189`):
  - `ttlSeconds()`: `max(0, (int) config('game.home_zone_cache_ttl_seconds', 600))` (lines 38-41).
  - `get()` (lines 48-80): returns `fresh()` if `! $forceRefresh`, else calls `refresh()`, and in `catch (GameServerErrorException $e)` returns `stale($account, $maxStaleAgeSeconds)` when `$allowStaleFallback && (int) $e->getCode() === 1001`.
  - `refresh()` (lines 151-164): wraps `getZone()` + `parse()` in `$this->guard->run($account, 'Home zone read', ...)`, throws `GameServerErrorException` on non-zero `errorCode`, and persists only on `0` via `persist()` (lines 170-188, preserving `friends`).
  - `ageSeconds()` (lines 127-142): distrusts `last_sync_at` when `VersionedZoneCacheInvalidator::homeZoneInvalidatedAt($account->id)` is `>= $syncedAt` (`<= $invalidatedAt`).
- HTTP read-only callers outside `GameSessionGuard`:
  - `BuffProducerController` (`app/Http/Controllers/Api/BuffProducerController.php`) -> `BuffProducerListService` (`app/Services/Game/Production/BuffProducerListService.php:37`) -> `Production\AmfZoneSnapshotProvider`.
  - `BuildableDepositController` / `UpgradableMineController` -> `MineTargetListService` (`app/Services/Game/Mines/MineTargetListService.php:62, 105`) -> `Mines\AmfZoneSnapshotProvider`.
  - `ClickableBuildingController` -> `ClickableBuildingListService` (`app/Services/Game/ClickableBuildingListService.php:175`) -> `HomeZoneRepository::refresh()` inside `try/catch Throwable`.

---

## 4. Comparison Across All Task Handlers

| Handler / Component | Pre-send zone/state read | Pre-send `1001` behavior (current -> target) | Post-send mutation | Post-send `1001` behavior (current -> target) |
|---|---|---|---|---|
| `ProduceBuffHandler` (`app/Services/Tasks/Handlers/ProduceBuffHandler.php`) | `Production\ZoneSnapshotProviderInterface::forAccount()` (line 80-82); Bookbinder post-delivery `confirmBookbinderDelivery` (line 188) | Current: `AmfZoneSnapshotProvider` bypasses TTL/invalidation for `type !== 2`; line 84 checks `[1005, 1012]` only for `type === 2`. Target: `AmfZoneSnapshotProvider` delegates to `HomeZoneRepository::get()`; line 84 checks `[1001, 1005, 1012]` for **any** `productionType`. | `deliverOrder` (line 108), `queueOrder` (line 139) | Current: `queueOrder` `1001` falls through to `tasks.produce_buff.game_error` (`"Production: failed (Failed to initialize zone)"`). Target: `SESSION_ERROR_CODES = [1001, 1005, 1012]`; logs `"Outcome unknown, NOT retrying"` and returns `tasks.produce_buff.unknown_outcome` (no retry). |
| `ApplyBuffHandler` (`app/Services/Tasks/Handlers/ApplyBuffHandler.php`) | `resolveHomeZoneData()` (`homeZones->get()`, line 186); `revalidateWithLiveHomeZone()` (`homeZones->refresh()`, line 233); `BuffAvailabilityManager` (line 70) | Current: `SESSION_ERROR_CODES = [1005, 1012]` (line 38); `1001` falls back to stale `zone_data` or turns into `$rejection` (`BuildingNotBuffableException`). Target: `SESSION_ERROR_CODES = [1001, 1005, 1012]`; releases buff and rethrows `GameServerErrorException(1001)`. | `applyBuff()` (lines 145, 166) | Handled by `SingleActionExecutor::executeSingleAction()` (`GameResponseValidator::validateAndParse()`, line 62); throws `GameServerErrorException` for non-zero code (unchanged; friend scope throws `FriendZoneLoadException` on zone load error at line 125). |
| `BuffAvailabilityManager` (`app/Services/Tasks/Execution/BuffAvailabilityManager.php`) | `refreshZoneFromServer()` (`homeZones->refresh()`, line 335) | Current: `SESSION_ERROR_CODES = [1005, 1012]` (line 19); `1001` returns `null`, marks buff depleted, throws `BuffUnavailableException`. Target: `SESSION_ERROR_CODES = [1001, 1005, 1012]`; rethrows `GameServerErrorException(1001)` before `saveSessionState()`. | None (read-only) | N/A |
| `CollectDailyLoginRewardHandler` (`app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php`) | `amf->getLatestQuestList()` (line 60) | Current: checks `[1005, 1012]` (line 62); `1001` returns `tasks.daily_login.unavailable`. Target: `SESSION_ERROR_CODES = [1001, 1005, 1012]`; throws `GameServerErrorException(1001)` to `GameSessionGuard`. | `sendDailyLoginRewardOk()` (line 82) | Current: checks `[1005, 1012]` (line 83); `1001` returns `tasks.daily_login.game_error`. Target: returns `tasks.daily_login.unknown_outcome` without retrying. |
| `BuildMineHandler` (`app/Services/Tasks/Handlers/BuildMineHandler.php`) | `Mines\AmfZoneSnapshotProvider::forAccount()` (`homeZones->get(..., allowStaleFallback: true)`, line 62) | `Mines\AmfZoneSnapshotProvider` already lets `GameServerErrorException` bubble; once `HomeZoneRepository::get()` gates fallback with `! GameSessionGuard::isActiveFor()`, `1001` bubbles to `GameSessionGuard`. | `gateway->buildMine()` (line 100) | Already has `SESSION_ERROR_CODES = [1001, 1005, 1012]` (line 26); logs `"Outcome unknown, NOT retrying"` and returns `tasks.build_mine.unknown_outcome` (lines 109-119). |
| `UpgradeMineHandler` (`app/Services/Tasks/Handlers/UpgradeMineHandler.php`) | `Mines\AmfZoneSnapshotProvider::forAccount()` (line 55) | Same as `BuildMineHandler`: `1001` bubbles once `HomeZoneRepository::get()` checks `isActiveFor()`. | `gateway->upgradeMine()` (line 78) | Already has `SESSION_ERROR_CODES = [1001, 1005, 1012]` (line 25); logs `"Outcome unknown, NOT retrying"` and returns `tasks.upgrade_mine.unknown_outcome` (lines 91-101). |
| `CollectBuildingHandler` (`app/Services/Tasks/Handlers/CollectBuildingHandler.php`) | `amf->getZone($account)` (lines 57-63) | Already throws `GameServerErrorException($errorCode, ...)` for any `$errorCode !== 0` including `1001`. | `collectCollectible` / `sendBuildingSelectedQuestTrigger` (lines 100-103) | `SESSION_ERROR_CODES = [1005, 1012]` (line 26, throws `GameServerErrorException`; `1001` returns localized message). Outside scope of this package. |
| `CollectPickupsHandler` (`app/Services/Tasks/Handlers/CollectPickupsHandler.php`) | `amf->getZone($account)` (lines 64-69) | Already throws `GameServerErrorException($errorCode, ...)` for any `$errorCode !== 0` including `1001`. | `collectCollectible` loop (line 116) | `SESSION_ERROR_CODES = [1005, 1012]` (line 43, throws `GameServerErrorException`; `1001` increments `$skipped`). Outside scope of this package. |
| `SendSpecialistHandler`, `StartProductionHandler`, `StopProductionHandler` | None | N/A | `sendSpecialist`, `startProduction`, `stopProduction` | Return raw AMF string to `SingleActionExecutor::executeSingleAction()` (`GameResponseValidator::validateAndParse()`, line 62), throwing `GameServerErrorException` for any non-zero `errorCode`. Outside scope of this package. |

---

## 5. Relevant Existing Test Coverage

- `tests/Feature/HomeZoneCacheBuffTest.php`: verifies `0` `getZone` calls while fresh `< 600s`, `1` live read when stale, `1` live recheck on aged rejection, `0` reads on young rejection, and `1012` takeover in `BuffAvailabilityManager` / `ApplyBuffHandler`.
- `tests/Feature/HomeZoneRepositoryTest.php`: verifies TTL cache hit/miss, `VersionedZoneCacheInvalidator` invalidation, `forceRefresh`, `1012` recovery, and `1001` stale-zone fallback outside outer guard (`max_action_attempts => 1`).
- `tests/Feature/GameSessionRecoveryTest.php`: verifies `enterHomeZone` retries `1012` and `1001` without relogin, bounded `relogin` / `takeOver` budgets, and never replaying action on rejected zone confirmation.
- `tests/Feature/RetryPolicyTest.php`: verifies `GameSessionGuard` single relogin, `1012` takeover, nested guard budget sharing, and `TsoAmfService` `ensureZoneLoaded` decoded error check.
- `tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php` & `tests/Unit/Game/Mines/AmfZoneSnapshotProviderTest.php`: verify snapshot building and `friends` preservation on `persist`.
- `tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php` & `tests/Unit/Tasks/Handlers/RewardLifecycleTest.php`: verify `ProduceBuffHandler` & `CollectDailyLoginRewardHandler` pre-send/post-send error handling and no post-send retries.
- `tests/Unit/Amf/HttpTsoClientMaintenanceTest.php`, `tests/Unit/Amf/HttpTsoClientRedirectSafetyTest.php`, `tests/Unit/Amf/StartTimedProductionEncodingTest.php`, `tests/Unit/Amf/RewardCommandsEncodingTest.php`: verify transport routing, redirect safety, and AMF VO serialization.
