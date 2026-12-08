# Requirements — Zone Init Recovery (`1001`) & Home-Zone Routing

**Status:** Implemented  
**Navigation:** [README.md](README.md) · [research.md](research.md) · [design.md](design.md) · [contracts.md](contracts.md) · [tasks.md](tasks.md) · [verification.md](verification.md) · [deviations.md](deviations.md) · [implementation-report.md](implementation-report.md)

---

## Functional Requirements

### FR-001 — Effective home-zone routing in `TsoAmfService::sendServerCall()`

`TsoAmfService::sendServerCall()` MUST pass the effective zone ID (`(int) $call->zoneID`, where `$call->zoneID = $targetZoneId ?? (int) $account->dso_auth_user`) to `TsoClientInterface::sendCommand()` instead of raw `$targetZoneId`.

Acceptance criteria:

- **Given** an account with `dso_auth_user = '1601416'` and a home-zone command omitting `$targetZoneId` (`queueTimedProduction`, `applyBuff` for self, `buildBuilding`, `upgradeBuilding`, `stopProduction`, `startProduction`, `executePickup`, `collectCollectible`, `sendSpecialist`, `getMarketOffers`, `getFriendList`), **when** `TsoAmfService` dispatches the call, **then** `TsoClientInterface::sendCommand()` receives `$targetZoneId = 1601416`, `HttpTsoClient` reuses `tso:amf_session:{accountId}:{gen}:1601416` established by `CMD_ZONE_LOGIN(1002)`, and ULS resolves `POST .../zones/1601416` (or legacy `zoneID=1601416`).
- **Given** an account with `dso_auth_user = '1601416'` and a friend-zone command passing explicit `$targetZoneId = 998877` (`getZone($account, 998877)` or `applyBuff(..., targetZoneId: 998877)`), **when** `TsoAmfService` dispatches the call, **then** `$call->zoneID` and `$targetZoneId` sent to `TsoClientInterface::sendCommand()` equal `998877`, keeping friend-zone session state separate from home-zone session state.
- **Given** a home-zone command when `dso_auth_user` is `'1601416'`, **when** `HttpTsoClient` resolves the server URL for the first time, **then** it MUST NOT send `POST .../zones/0` or `zoneID=0`.
- **Given** a test or synthetic `Account` whose `dso_auth_user` is `null`, `''`, or `'0'` and `$targetZoneId === null`, **when** `sendServerCall()` runs, **then** `$call->zoneID` and `$targetZoneId` passed to `sendCommand()` equal `0` without type errors.

---

### FR-002 — `GameSessionGuard` `zone_init_errors` (`1001`) recovery & active-state query

`GameSessionGuard::attempt()` handling of `zone_init_errors` (`[1001]`) MUST wait `$zoneInitDelay * $attempt` seconds (and call `GameSessionRecovery::renewGameIdentity($account, $attemptIdentity)` once when `$attempt > 1 && ! $tookOver`), AND MUST confirm home-zone entry via `GameSessionRecovery::enterHomeZone($account)` before retrying `$call()`. `GameSessionGuard` MUST also expose `public static function isActiveFor(int $accountId): bool`.

Acceptance criteria:

- **Given** `$call()` throws `GameServerErrorException(1001)` on attempt `1` (with `max_action_attempts = 3`, `zone_init_retry_delay = 3`), **when** `enterHomeZone($account)` succeeds (`errorCode === 0` with non-empty `buildings`), **then** `GameSessionGuard` sleeps `3s`, does NOT renew client identity yet, confirms `enterHomeZone($account)`, retries `$call()` on attempt `2`, and returns its result.
- **Given** `$call()` throws `GameServerErrorException(1001)` on attempt `1` (where `enterHomeZone` succeeds) and throws `1001` again on attempt `2`, **when** `attempt = 2 < max_action_attempts`, **then** `GameSessionGuard` sets `$tookOver = true`, calls `renewGameIdentity($account, $attemptIdentity)` once, sleeps `6s` (`$zoneInitDelay * 2`), confirms `enterHomeZone($account)`, and retries `$call()` on attempt `3`.
- **Given** `enterHomeZone($account)` during `1001` recovery throws `GameServerErrorException(1012)`, `GameServerErrorException(1005)`, or `SessionExpiredException`, **when** takeover/single-relogin budget permits (`! $tookOver` for `1012`, `! $reloggedIn` for `1005`/`SessionExpiredException` or post-takeover `1012`), **then** `GameSessionGuard` recovers via existing `takeOver()` / `relogin()` rules (including confirming `enterHomeZone`) before retrying `$call()`; if the recovery budget is exhausted, it throws without replaying `$call()`.
- **Given** `enterHomeZone($account)` exhausts its internal retries or fails with `1001` (or throws `RuntimeException` / non-recoverable `GameServerErrorException`), **when** `GameSessionGuard` catches that failure during `1001` recovery, **then** it aborts immediately by throwing the zone error and MUST NOT replay `$call()`.
- **Given** `GameSessionGuard::run($account, ...)` is executing for `$account->id`, **when** `GameSessionGuard::isActiveFor((int) $account->id)` is called inside `$call()`, **then** it returns `true`, returns `false` for any other account ID, and returns `false` once `run()` returns or throws.

---

### FR-003 — `HomeZoneRepository` guard-aware fallback & `Production\AmfZoneSnapshotProvider` TTL/invalidation delegation

`HomeZoneRepository::get()` MUST NOT suppress `1001` via `$allowStaleFallback` while `GameSessionGuard::isActiveFor((int) $account->id)` is `true`. `App\Services\Game\Production\AmfZoneSnapshotProvider::forAccount()` MUST delegate to `HomeZoneRepository::get($account, $forceRefresh)`.

Acceptance criteria:

- **Given** `HomeZoneRepository::get($account)` runs inside an active `GameSessionGuard::run($account, ...)` (`isActiveFor((int) $account->id) === true`), persisted `zone_data` is stale (`1200s` old `< 3600s`), and live `getZone()` returns `errorCode === 1001`, **when** `get()` catches `GameServerErrorException(1001)`, **then** it MUST NOT return stale `zone_data` and MUST rethrow `GameServerErrorException(1001)` to the outer `GameSessionGuard`.
- **Given** `HomeZoneRepository::get($account)` runs outside an active `GameSessionGuard` (`isActiveFor((int) $account->id) === false`, e.g., read-only API endpoints `BuffProducerController`, `BuildableDepositController`, `UpgradableMineController`), persisted `zone_data` has buildings and `last_sync_at` is `1200s` old (`<= 3600s`), and live `refresh()` exhausts retries with `1001`, **when** `get()` catches `GameServerErrorException(1001)` after `refresh()` exits its guard `finally` block, **then** `get()` falls back to the stale persisted zone (`allowStaleFallback = true` default).
- **Given** `Production\AmfZoneSnapshotProvider::forAccount($account, false)` is called when persisted `zone_data` has buildings, `last_sync_at` is younger than `game.home_zone_cache_ttl_seconds` (`600s`), and `VersionedZoneCacheInvalidator` has not invalidated it, **when** `forAccount()` executes, **then** it returns the persisted `ZoneSnapshot` with `0` `getZone` AMF calls.
- **Given** `Production\AmfZoneSnapshotProvider::forAccount($account, false)` is called when `zone_data` is older than `600s`, lacks `last_sync_at`, or was invalidated by `VersionedZoneCacheInvalidator`, **when** `forAccount()` executes, **then** it triggers a live `HomeZoneRepository::refresh()` (and persists on `errorCode === 0`), never trusting stale or invalidated `accounts.zone_data`.
- **Given** `Production\AmfZoneSnapshotProvider::forAccount($account, true)` (e.g., Bookbinder `productionType === 2` or `?refresh=1`), **when** `forAccount()` executes, **then** it bypasses cached freshness via `HomeZoneRepository::get($account, true)`.

---

### FR-004 — `ProduceBuffHandler` `1001` classification (pre-send & post-send)

`ProduceBuffHandler` MUST define `SESSION_ERROR_CODES = [1001, 1005, 1012]`. Pre-send confirmed `errorCode` in `SESSION_ERROR_CODES` on the initial snapshot (for ANY `productionType`) MUST throw `GameServerErrorException` before calling `deliverOrder` or `queueOrder`. Post-send `errorCode === 1001` from `queueOrder` MUST log `"Outcome unknown, NOT retrying"` and return `TaskActionResult::failed(__('tasks.produce_buff.unknown_outcome', ...))`.

Acceptance criteria:

- **Given** `ProduceBuffHandler::handleResult($account, $payload)` receives an initial `ZoneSnapshot` with `['server_response_confirmed' => true, 'errorCode' => 1001]` for either `production_type = 1` (ProvisionHouse) or `production_type = 2` (Bookbinder), **when** `executeOrder()` inspects the snapshot, **then** it throws `GameServerErrorException(1001, ...)` before calling `deliverOrder()` or `queueOrder()`.
- **Given** `ProduceBuffHandler` has passed pre-send checks and dispatches `$this->gateway->queueOrder(...)` (`$postSend = true`), **when** the response decodes to `errorCode === 1001`, **then** it logs a warning containing `"Outcome unknown, NOT retrying"`, returns `TaskActionResult::failed(__('tasks.produce_buff.unknown_outcome', ['grid' => $grid, 'recipe' => $recipeName]))`, MUST NOT return `"Production: failed (Failed to initialize zone)"`, and MUST NOT retry `queueOrder()`.
- **Given** Bookbinder (`production_type = 2`) dispatches `$this->gateway->deliverOrder($account, 2)` (`$postSend = true`) and receives `errorCode === 1001`, **when** `executeOrder()` handles the response, **then** it returns `TaskActionResult::failed(__('tasks.produce_buff.delivery_unconfirmed'))`, MUST NOT call `queueOrder()`, and MUST NOT retry `deliverOrder()`.
- **Given** Bookbinder post-delivery or post-enqueue confirmation read (`confirmBookbinderDelivery` / `confirmBookbinderOrder`) throws `GameServerErrorException(1001)` while `$postSend === true`, **when** caught in `executeOrder()`, **then** `ProduceBuffHandler` logs post-send unknown outcome and returns `TaskActionResult::failed(__('tasks.produce_buff.unknown_outcome', ...))` without retrying any mutation.

---

### FR-005 — Sibling handlers (`ApplyBuffHandler`, `BuffAvailabilityManager`, `CollectDailyLoginRewardHandler`) `1001` classification

`ApplyBuffHandler`, `BuffAvailabilityManager`, and `CollectDailyLoginRewardHandler` MUST include `1001` in `SESSION_ERROR_CODES = [1001, 1005, 1012]` consistently for pre-send recovery and post-send `unknown_outcome`.

Acceptance criteria:

- **Given** `ApplyBuffHandler::handle($account, $payload)` runs inside `GameSessionGuard` and `HomeZoneRepository::get()` (in `resolveHomeZoneData()`) or `HomeZoneRepository::refresh()` (in `revalidateWithLiveHomeZone()`) throws `GameServerErrorException(1001)`, **when** caught by `ApplyBuffHandler`, **then** `ApplyBuffHandler` releases the acquired buff via `BuffAvailabilityManager::release($account, $payload, $acquiredBuff)` and rethrows `GameServerErrorException(1001)` to `GameSessionGuard` (never falling back to stale `zone_data` and never throwing `BuildingNotBuffableException`).
- **Given** `BuffAvailabilityManager::checkAndAcquire($account, $payload)` calls `refreshZoneFromServer($account)` and `HomeZoneRepository::refresh()` throws `GameServerErrorException(1001)`, **when** caught by `refreshZoneFromServer()`, **then** it rethrows `GameServerErrorException(1001)` to `GameSessionGuard`, MUST NOT mark the buff as `depleted` in cache, MUST NOT throw `BuffUnavailableException`, and MUST NOT persist `refreshed_from_server = true` to `buff_avail:{accountId}:...`.
- **Given** `CollectDailyLoginRewardHandler::handleResult($account, ['scope' => 'self'])` calls `getLatestQuestList($account)` pre-send and receives `['server_response_confirmed' => true, 'errorCode' => 1001]`, **when** `collect()` checks the error code, **then** it throws `GameServerErrorException(1001, ...)` to `GameSessionGuard` without calling `sendDailyLoginRewardOk()`.
- **Given** `CollectDailyLoginRewardHandler` dispatches `sendDailyLoginRewardOk($account, ...)` and receives `['server_response_confirmed' => true, 'errorCode' => 1001]`, **when** `collect()` checks the response code, **then** it returns `TaskActionResult::failed(__('tasks.daily_login.unknown_outcome'))` without retrying `sendDailyLoginRewardOk()` and without returning `tasks.daily_login.game_error`.

---

## Non-Functional Requirements

### NFR-001 — Bounded retries and outbound traffic discipline

- `GameSessionGuard::attempt()` MUST remain bounded by `config('game.tasks.max_action_attempts', 3)`, `GameSessionRecovery::enterHomeZone()` by `$maxAttempts = 3`, and `GameSessionGuard` forced re-login budget by at most `1` per `run()` invocation.
- Multi-step buff sequences (`HomeZoneCacheBuffTest`) with fresh `zone_data` (`age < 600s`) MUST still perform `0` `getZone` AMF calls across consecutive `apply_buff` or non-Bookbinder `produce_buff` steps.

---

## Invariants

### INV-001 — Post-send mutations are NEVER auto-retried

Once a mutating AMF command (`queueOrder`, `deliverOrder`, `buildMine`, `upgradeMine`, `sendDailyLoginRewardOk`) is sent to transport, any `1001`, `1005`, `1012`, `null`/unconfirmed response, `3xx` redirect, or post-send exception MUST produce a non-retried terminal outcome (`unknown_outcome` / `delivery_unconfirmed`) and MUST NEVER propagate to `GameSessionGuard` to trigger command replay.

### INV-002 — Fresh home-zone cache TTL avoids redundant live `getZone` calls

Persisted `accounts.zone_data` younger than `config('game.home_zone_cache_ttl_seconds', 600)` and not invalidated via `VersionedZoneCacheInvalidator` is served locally with `0` outbound `getZone` requests for `ApplyBuffHandler`, non-Bookbinder `ProduceBuffHandler`, and read-only list services.

### INV-003 — Strict per-account isolation

All active-guard flags (`GameSessionGuard::$active[$accountId]`), AMF locks (`tso:amf_lock:{accountId}`), reward/production locks (`reward-production:account:{accountId}`), client identities (`tso:client_id:{accountId}`), shared session records (`tso:amf_session:{accountId}:{gen}:{zoneId}`), and zone invalidation timestamps (`home-zone:invalidated-at:{accountId}`) are strictly keyed by account ID. One account's `1001` recovery or failure MUST NOT block, invalidate, or alter another account's session.

---

## Security Requirements

### SEC-001 — Secret redaction, URL allowlisting, and environment protection

- `.env`, database credentials, `dso_auth_token`, `password`, and cookie jar contents MUST NOT be modified or written into logs, exception messages, API responses, or test fixtures.
- Existing `TsoCurlHelper::isValidBbUrl()` allowlist enforcement and `CURLOPT_FOLLOWLOCATION = false` redirect protection in `HttpTsoClient` MUST remain unmodified.

---

## Observability Requirements

### OBS-001 — Safe structured diagnostics for `1001` lifecycle

- `GameSessionGuard` MUST log `1001` recovery transitions (account ID, attempt number, delay seconds, identity renewal, and zone-init failure exhaustion) without credentials or raw AMF payloads.
- `ProduceBuffHandler` MUST log `[ProduceBuff] Account #{id}: grid {grid} recipe {recipe} returned session code 1001 after command was sent. Outcome unknown, NOT retrying.` on post-send `1001`.

### OBS-002 — Accurate operator-visible failure state

- Exhausted pre-send `1001` recovery surfaces `GameServerErrorException(1001)` (`tasks.error.server_error`), marking the step/task `failed`.
- Post-send `1001` surfaces `tasks.produce_buff.unknown_outcome` or `tasks.daily_login.unknown_outcome` with `TaskStatus::Failed`, never `"Production: failed (Failed to initialize zone)"` and never `TaskStatus::Completed`.

---

## Compatibility Requirements

### COMP-001 — Transport & repository public contract compatibility

- `TsoClientInterface::sendCommand()` and `HttpTsoClient::sendCommand()` preserve their existing signatures and `$targetZoneId ?? 0` behavior when invoked directly without `TsoAmfService` (`HttpTsoClientRedirectSafetyTest`).
- `HomeZoneRepository::get()` preserves its existing signature and `$allowStaleFallback = true` default for callers outside `GameSessionGuard`.

### COMP-002 — Sibling mine handlers & persistence compatibility

- `BuildMineHandler`, `UpgradeMineHandler`, `Mines\AmfZoneSnapshotProvider`, database schema, and translation keys remain compatible without migrations or breaking UI contract changes.

---

## Out of scope

- Modifying `.env`, secrets, database schema/migrations, Composer/NPM packages, or Vue components.
- Changing post-send `1001` handling in `CollectBuildingHandler`, `CollectPickupsHandler`, `SendSpecialistHandler`, `StartProductionHandler`, `StopProductionHandler`, `AccountSyncFetcher`, or `MarketOfferFetcher`.
- Fixing the pre-existing failure in `tests/js/taskActionList.test.mjs:66`.
