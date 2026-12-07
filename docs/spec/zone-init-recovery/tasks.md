# Atomic Tasks — Zone Init Recovery (`1001`) & Home-Zone Routing

**Status:** Implemented  
**Navigation:** [README.md](README.md) · [research.md](research.md) · [requirements.md](requirements.md) · [design.md](design.md) · [contracts.md](contracts.md) · [verification.md](verification.md) · [deviations.md](deviations.md) · [implementation-report.md](implementation-report.md)

Execute tasks strictly in order (`TASK-001` -> `TASK-005`). Each task follows TDD: write failing tests first, verify failure, implement minimal production code, verify narrow tests + Pint + PHPStan.

---

## TASK-001 — Pass effective home-zone ID in `TsoAmfService::sendServerCall()`

### Links

FR-001, INV-003, SEC-001, COMP-001

### Allowed files

- `app/Services/TsoAmfService.php`
- `tests/Unit/Amf/StartTimedProductionEncodingTest.php`
- `tests/Unit/Amf/TsoAmfZoneRoutingTest.php` (new unit test file, if separated from `StartTimedProductionEncodingTest.php`)

### Forbidden files

- `.env*`
- `app/Services/Amf/Transport/HttpTsoClient.php`
- `app/Services/Game/*`
- `app/Services/Tasks/*`
- `database/migrations/*`
- `resources/*`

### Preconditions

- `TsoAmfService::buildServerCall()` sets `$call->zoneID = $targetZoneId ?? (int) $account->dso_auth_user;`.
- `TsoAmfService::sendServerCall()` passes raw `$targetZoneId` (`null` for `queueTimedProduction`, `applyBuff` self, `stopProduction`, etc.) to `TsoClientInterface::sendCommand()`.

### Exact steps

1. Read `app/Services/TsoAmfService.php`, `app/Services/Amf/Transport/HttpTsoClient.php`, and `tests/Unit/Amf/StartTimedProductionEncodingTest.php`.
2. Add failing unit tests asserting:
   - `TsoAmfService::queueTimedProduction()`, `applyBuff()` (self, `$targetZoneId = null`), and `stopProduction()` pass `(int) $account->dso_auth_user` as the 6th argument (`$targetZoneId`) to `TsoClientInterface::sendCommand()`.
   - `TsoAmfService::applyBuff()` with explicit friend `$targetZoneId = 998877` passes `998877` to `TsoClientInterface::sendCommand()`.
   - `TsoAmfService::queueTimedProduction()` on an account with `dso_auth_user = '395894'` reuses ULS `/zones/395894` / `tso:amf_session:{id}:1:395894` established by `getZone($account)` instead of hitting `/zones/0`.
   - Synthetic account with `dso_auth_user = null` passes `0` without errors.
3. Run the focused PHPUnit filter and confirm the new routing assertions fail because `sendCommand` receives `null` instead of `(int) $call->zoneID`.
4. Update `TsoAmfService::sendServerCall()` (`app/Services/TsoAmfService.php:192`) to pass `(int) $call->zoneID` as `$targetZoneId` to `$this->client->sendCommand(...)`.
5. Run verification commands.

### Expected state before implementation

`sendCommand` mock assertions expecting `(int) $account->dso_auth_user` receive `null`, and loopback/cache test hits `/zones/0` instead of `/zones/{dso_auth_user}`.

### Acceptance criteria

- All new routing tests plus `StartTimedProductionEncodingTest`, `RewardCommandsEncodingTest`, `HttpTsoClientMaintenanceTest`, and `HttpTsoClientRedirectSafetyTest` pass.
- No Pint or PHPStan errors on changed files.

### Verification

```bash
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/Amf/StartTimedProductionEncodingTest.php tests/Unit/Amf/RewardCommandsEncodingTest.php tests/Unit/Amf/HttpTsoClientMaintenanceTest.php tests/Unit/Amf/HttpTsoClientRedirectSafetyTest.php
php -d memory_limit=512M vendor/bin/phpunit --filter=TsoAmfZoneRoutingTest
php -d memory_limit=512M vendor/bin/pint --test app/Services/TsoAmfService.php tests/Unit/Amf/
./vendor/bin/phpstan analyse app/Services/TsoAmfService.php tests/Unit/Amf/
```

### Rollback

`git checkout -- app/Services/TsoAmfService.php tests/Unit/Amf/` (and remove `tests/Unit/Amf/TsoAmfZoneRoutingTest.php` if created).

### Stop conditions

- Any existing test mocks `TsoClientInterface::sendCommand()` expecting `$targetZoneId === null` via `TsoAmfService` with a non-zero `dso_auth_user`.
- Changes require editing `HttpTsoClient::sendCommand()` or `.env`.

---

## TASK-002 — Confirm `enterHomeZone()` on `1001` and expose `GameSessionGuard::isActiveFor()`

### Links

FR-002, NFR-001, INV-003, OBS-001, SEC-001

### Allowed files

- `app/Services/Game/Session/GameSessionGuard.php`
- `tests/Feature/GameSessionRecoveryTest.php`
- `tests/Feature/RetryPolicyTest.php`

### Forbidden files

- `.env*`
- `app/Services/Game/Session/GameSessionRecovery.php`
- `app/Services/Game/Zone/*`
- `app/Services/Tasks/*`
- `database/migrations/*`
- `resources/*`

### Preconditions

- `TASK-001` verified green.
- `GameSessionGuard::attempt()` sleeps and renews identity on `1001` without calling `enterHomeZone($account)`.

### Exact steps

1. Read `app/Services/Game/Session/GameSessionGuard.php`, `tests/Feature/GameSessionRecoveryTest.php`, and `tests/Feature/RetryPolicyTest.php`.
2. Add failing feature tests covering:
   - `GameSessionGuard::isActiveFor($account->id)` returns `true` inside `run()`, `false` for another account ID, and `false` after normal return or uncaught exception.
   - `1001` on attempt `1`: waits `zone_init_retry_delay * 1` (`3s`), does NOT renew identity, calls `enterHomeZone($account)` (`getZone`), and retries `$call()` to success.
   - `1001` on attempts `1` and `2`: attempt `2` renews identity (`renewGameIdentity` -> `invalidateSession`), waits `zone_init_retry_delay * 2` (`6s`), calls `enterHomeZone($account)`, and retries `$call()` on attempt `3`.
   - `enterHomeZone()` during `1001` recovery failing with `1012` triggers single `takeOver` (and single `relogin` if still `1012`) before retrying `$call()`, or aborts without replaying `$call()` if both exhausted.
   - `enterHomeZone()` during `1001` recovery failing with `1005` or `SessionExpiredException` triggers single `relogin` before retrying `$call()`, or aborts without replaying `$call()` if already relogged in.
   - `enterHomeZone()` exhausting retries / throwing `1001` (or `RuntimeException`) aborts immediately without replaying `$call()`.
3. Run focused PHPUnit tests and confirm the new `enterHomeZone` and `isActiveFor` tests fail.
4. Implement `public static function isActiveFor(int $accountId): bool` and update the `zoneInitCodes` branch in `GameSessionGuard::attempt()` (`app/Services/Game/Session/GameSessionGuard.php`) per `contracts.md` §2 (extracting a small private helper if needed to keep nesting shallow).
5. Run verification commands.

### Expected state before implementation

`GameSessionGuard::isActiveFor()` does not exist (throws Error) and `1001` retries `$call()` without invoking `getZone()` via `enterHomeZone()`.

### Acceptance criteria

- All tests in `GameSessionRecoveryTest`, `RetryPolicyTest`, `GameClientIdentityTest`, and `TsoSessionIsolationTest` pass.
- No Pint or PHPStan errors on changed files.

### Verification

```bash
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/GameSessionRecoveryTest.php tests/Feature/RetryPolicyTest.php tests/Feature/GameClientIdentityTest.php tests/Feature/TsoSessionIsolationTest.php
php -d memory_limit=512M vendor/bin/pint --test app/Services/Game/Session/GameSessionGuard.php tests/Feature/GameSessionRecoveryTest.php tests/Feature/RetryPolicyTest.php
./vendor/bin/phpstan analyse app/Services/Game/Session/GameSessionGuard.php tests/Feature/GameSessionRecoveryTest.php tests/Feature/RetryPolicyTest.php
```

### Rollback

`git checkout -- app/Services/Game/Session/GameSessionGuard.php tests/Feature/GameSessionRecoveryTest.php tests/Feature/RetryPolicyTest.php`.

### Stop conditions

- Any existing `1012` / `1005` / `SessionExpiredException` test regresses in `GameSessionRecoveryTest` or `RetryPolicyTest`.
- Implementing recovery requires modifying `GameSessionRecovery::enterHomeZone()` or adding DB state.

---

## TASK-003 — Gate `HomeZoneRepository::get()` stale fallback & delegate `Production\AmfZoneSnapshotProvider`

### Links

FR-003, INV-002, INV-003, COMP-001

### Allowed files

- `app/Services/Game/Zone/HomeZoneRepository.php`
- `app/Services/Game/Production/AmfZoneSnapshotProvider.php`
- `tests/Feature/HomeZoneRepositoryTest.php`
- `tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php`

### Forbidden files

- `.env*`
- `app/Services/Game/Mines/*`
- `app/Services/Tasks/*`
- `database/migrations/*`
- `resources/*`

### Preconditions

- `TASK-002` verified green (`GameSessionGuard::isActiveFor()` exists).

### Exact steps

1. Read `app/Services/Game/Zone/HomeZoneRepository.php`, `app/Services/Game/Production/AmfZoneSnapshotProvider.php`, `tests/Feature/HomeZoneRepositoryTest.php`, and `tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php`.
2. Add failing tests:
   - In `HomeZoneRepositoryTest`: when `HomeZoneRepository::get($account)` is invoked inside `GameSessionGuard::run($account, ...)` with stale `zone_data` (`1200s` old) and live `getZone()` returns `1001`, `get()` MUST rethrow `GameServerErrorException(1001)` instead of returning stale data (and when invoked outside `GameSessionGuard::run()`, existing `test_get_falls_back_to_stale_zone_when_live_read_fails_with_1001` still returns stale data).
   - In `Unit\Game\Production\AmfZoneSnapshotProviderTest`:
     - `forAccount($account, false)` returns persisted `zone_data` with `0` `getZone` calls when `last_sync_at` is `< 600s` and un-invalidated.
     - `forAccount($account, false)` calls live `getZone()` and persists when `last_sync_at` is `>= 600s` or missing or invalidated via `VersionedZoneCacheInvalidator::invalidateHomeZone()`.
     - Inside `GameSessionGuard::run()`, `forAccount($account, false)` with stale `zone_data` and live `1001` rethrows `GameServerErrorException(1001)` instead of falling back to stale data.
3. Run focused PHPUnit tests and confirm failures (stale data returned instead of `1001` / live refresh).
4. Update:
   - `HomeZoneRepository::get()` (`app/Services/Game/Zone/HomeZoneRepository.php:65`) to check `$allowStaleFallback && ! GameSessionGuard::isActiveFor((int) $account->id) && (int) $e->getCode() === 1001`.
   - `Production\AmfZoneSnapshotProvider::forAccount()` (`app/Services/Game/Production/AmfZoneSnapshotProvider.php:26-36`) to `return new ZoneSnapshot($this->homeZones->get($account, $forceRefresh));`.
5. Run verification commands including `HomeZoneCacheBuffTest` and `BuffProducerControllerTest`.

### Expected state before implementation

`HomeZoneRepository::get()` returns stale zone even inside `GameSessionGuard::run()`, and `Production\AmfZoneSnapshotProvider::forAccount($account, false)` returns stale/invalidated `zone_data` without calling `HomeZoneRepository::get()`.

### Acceptance criteria

- All tests in `HomeZoneRepositoryTest`, `Unit\Game\Production\AmfZoneSnapshotProviderTest`, `Unit\Game\Mines\AmfZoneSnapshotProviderTest`, `HomeZoneCacheBuffTest`, and `BuffProducerControllerTest` pass.
- No Pint or PHPStan errors.

### Verification

```bash
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/HomeZoneRepositoryTest.php tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php tests/Unit/Game/Mines/AmfZoneSnapshotProviderTest.php tests/Feature/HomeZoneCacheBuffTest.php tests/Feature/Game/BuffProducerControllerTest.php
php -d memory_limit=512M vendor/bin/pint --test app/Services/Game/Zone/HomeZoneRepository.php app/Services/Game/Production/AmfZoneSnapshotProvider.php tests/Feature/HomeZoneRepositoryTest.php tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php
./vendor/bin/phpstan analyse app/Services/Game/Zone/HomeZoneRepository.php app/Services/Game/Production/AmfZoneSnapshotProvider.php tests/Feature/HomeZoneRepositoryTest.php tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php
```

### Rollback

`git checkout -- app/Services/Game/Zone/HomeZoneRepository.php app/Services/Game/Production/AmfZoneSnapshotProvider.php tests/Feature/HomeZoneRepositoryTest.php tests/Unit/Game/Production/AmfZoneSnapshotProviderTest.php`.

### Stop conditions

- Any read-only HTTP endpoint test (`BuffProducerControllerTest`, `BuildableDepositControllerTest`, `UpgradableMineControllerTest`) or `HomeZoneCacheBuffTest` fails due to unexpected live `getZone` calls.

---

## TASK-004 — Classify `1001` in `ProduceBuffHandler` (pre-send recovery & post-send `unknown_outcome`)

### Links

FR-004, INV-001, OBS-001, OBS-002

### Allowed files

- `app/Services/Tasks/Handlers/ProduceBuffHandler.php`
- `tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php`
- `tests/Unit/Tasks/Handlers/RewardLifecycleTest.php`

### Forbidden files

- `.env*`
- `app/Services/Game/*`
- `app/Services/Tasks/Handlers/ApplyBuffHandler.php`
- `app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php`
- `app/Services/Tasks/Execution/BuffAvailabilityManager.php`
- `database/migrations/*`
- `resources/*`

### Preconditions

- `TASK-003` verified green.

### Exact steps

1. Read `app/Services/Tasks/Handlers/ProduceBuffHandler.php`, `tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php`, and `tests/Unit/Tasks/Handlers/RewardLifecycleTest.php`.
2. Add failing tests:
   - In `ProduceBuffHandlerTest`:
     - Pre-send snapshot with `['server_response_confirmed' => true, 'errorCode' => 1001]` for `production_type = 1` throws `GameServerErrorException` (`code = 1001`) before calling `queueOrder()`.
     - Post-send `queueOrder()` returning `['errorCode' => 1001]` logs `"Outcome unknown, NOT retrying"` and returns `TaskActionResult::failed(__('tasks.produce_buff.unknown_outcome', ...))` (NOT `"Production: failed (Failed to initialize zone)"`).
   - In `RewardLifecycleTest`:
     - `sessionCodes()` data provider includes `'zone_init' => [1001]` so pre-send `1001` on `production_type = 2` throws `GameServerErrorException(1001)` without calling `deliverOrder()`/`queueOrder()`.
     - Bookbinder post-send `deliverOrder()` returning `1001` returns `tasks.produce_buff.delivery_unconfirmed` without calling `queueOrder()`, and post-delivery/post-enqueue `1001` throws during confirmation return `failed` (`unknown_outcome`) without retrying.
3. Run focused PHPUnit tests and confirm the new `1001` cases fail (`"Production: failed (Failed to initialize zone)"` post-send, or `building_not_found` pre-send for `type = 1`).
4. Update `ProduceBuffHandler` (`app/Services/Tasks/Handlers/ProduceBuffHandler.php`):
   - Set `private const array SESSION_ERROR_CODES = [1001, 1005, 1012];` (line 30).
   - Remove `$productionType === 2 &&` from the pre-send `SESSION_ERROR_CODES` check (line 84) so confirmed `1001`/`1005`/`1012` throws `GameServerErrorException` for any `productionType`.
5. Run verification commands.

### Expected state before implementation

Post-send `1001` returns `"Production: failed (Failed to initialize zone)"` (`tasks.produce_buff.game_error`), and pre-send `1001` on `production_type = 1` or `2` is not classified as `SESSION_ERROR_CODES`.

### Acceptance criteria

- All tests in `ProduceBuffHandlerTest`, `RewardLifecycleTest`, and `TaskActionResultPersistenceTest` pass.
- No Pint or PHPStan errors.

### Verification

```bash
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php tests/Unit/Tasks/Handlers/RewardLifecycleTest.php tests/Feature/TaskActionResultPersistenceTest.php
php -d memory_limit=512M vendor/bin/pint --test app/Services/Tasks/Handlers/ProduceBuffHandler.php tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php tests/Unit/Tasks/Handlers/RewardLifecycleTest.php
./vendor/bin/phpstan analyse app/Services/Tasks/Handlers/ProduceBuffHandler.php tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php tests/Unit/Tasks/Handlers/RewardLifecycleTest.php
```

### Rollback

`git checkout -- app/Services/Tasks/Handlers/ProduceBuffHandler.php tests/Unit/Tasks/Handlers/ProduceBuffHandlerTest.php tests/Unit/Tasks/Handlers/RewardLifecycleTest.php`.

### Stop conditions

- Any existing `ProduceBuffHandlerTest` or `RewardLifecycleTest` expectation breaks because a post-send `1001` previously expected `game_error` (report as deviation if discovered).

---

## TASK-005 — Classify `1001` in sibling handlers & run full verification gates

### Links

FR-005, NFR-001, INV-001, INV-002, INV-003, SEC-001, OBS-002, COMP-002

### Allowed files

- `app/Services/Tasks/Handlers/ApplyBuffHandler.php`
- `app/Services/Tasks/Execution/BuffAvailabilityManager.php`
- `app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php`
- `tests/Feature/HomeZoneCacheBuffTest.php`
- `tests/Unit/Tasks/Handlers/RewardLifecycleTest.php`

### Forbidden files

- `.env*`
- `app/Services/TsoAmfService.php`
- `app/Services/Game/*`
- `app/Services/Tasks/Handlers/ProduceBuffHandler.php`
- `database/migrations/*`
- `resources/*`

### Preconditions

- `TASK-004` verified green.

### Exact steps

1. Read `app/Services/Tasks/Handlers/ApplyBuffHandler.php`, `app/Services/Tasks/Execution/BuffAvailabilityManager.php`, `app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php`, `tests/Feature/HomeZoneCacheBuffTest.php`, and `tests/Unit/Tasks/Handlers/RewardLifecycleTest.php`.
2. Add failing tests:
   - In `HomeZoneCacheBuffTest`:
     - `1001` on `BuffAvailabilityManager` live refresh recovers through `GameSessionGuard` (`enterHomeZone` confirmed) instead of falsely marking buff depleted (`BuffUnavailableException`).
     - `1001` on `ApplyBuffHandler` `resolveHomeZoneData()` (stale zone) or `revalidateWithLiveHomeZone()` releases buff and recovers through `GameSessionGuard` (`enterHomeZone` confirmed) instead of applying buff on stale `zone_data` or skipping with `BuildingNotBuffableException`, while fresh `< 600s` buff sequences still perform `0` `getZone` calls.
   - In `RewardLifecycleTest`:
     - Pre-send `getLatestQuestList()` returning confirmed `errorCode === 1001` throws `GameServerErrorException(1001)` without calling `sendDailyLoginRewardOk()`.
     - Post-send `sendDailyLoginRewardOk()` returning confirmed `errorCode === 1001` returns `tasks.daily_login.unknown_outcome` without retrying `sendDailyLoginRewardOk()`.
3. Run focused PHPUnit tests and confirm the new `1001` tests fail.
4. Update `SESSION_ERROR_CODES`:
   - `ApplyBuffHandler::SESSION_ERROR_CODES = [1001, 1005, 1012];` (`app/Services/Tasks/Handlers/ApplyBuffHandler.php:38`).
   - `BuffAvailabilityManager::SESSION_ERROR_CODES = [1001, 1005, 1012];` (`app/Services/Tasks/Execution/BuffAvailabilityManager.php:19`).
   - `CollectDailyLoginRewardHandler`: declare `private const array SESSION_ERROR_CODES = [1001, 1005, 1012];` and use `self::SESSION_ERROR_CODES` at lines 62 and 83.
5. Run focused verification, then full quality gates (`phpunit` / `artisan test`, `pint --test`, `phpstan analyse`, `npm run build`).

### Expected state before implementation

`BuffAvailabilityManager` returns `BuffUnavailableException` on `1001`, `ApplyBuffHandler` falls back to stale `zone_data` / `BuildingNotBuffableException`, and `CollectDailyLoginRewardHandler` returns `unavailable` pre-send and `game_error` post-send on `1001`.

### Acceptance criteria

- All tests in `HomeZoneCacheBuffTest`, `RewardLifecycleTest`, `ScheduledTaskBuffTest`, and the full PHP test suite pass (`0` errors, `0` failures).
- `pint --test`, `phpstan analyse`, and `npm run build` pass cleanly.

### Verification

```bash
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/HomeZoneCacheBuffTest.php tests/Unit/Tasks/Handlers/RewardLifecycleTest.php tests/Feature/ScheduledTaskBuffTest.php
php -d memory_limit=512M artisan test
php -d memory_limit=512M vendor/bin/pint --test
./vendor/bin/phpstan analyse
npm run build
```

### Rollback

`git checkout -- app/Services/Tasks/Handlers/ApplyBuffHandler.php app/Services/Tasks/Execution/BuffAvailabilityManager.php app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php tests/Feature/HomeZoneCacheBuffTest.php tests/Unit/Tasks/Handlers/RewardLifecycleTest.php`.

### Stop conditions

- Any pre-existing test in the full suite fails due to changes in this task, or PHPStan/Pint reports errors not resolved cleanly without `@phpstan-ignore` or baseline edits.
- Verification requires modifying `.env` or upgrading dependencies.
