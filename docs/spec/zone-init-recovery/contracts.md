# Contracts — Zone Init Recovery (`1001`) & Home-Zone Routing

**Status:** Implemented  
**Navigation:** [README.md](README.md) · [research.md](research.md) · [requirements.md](requirements.md) · [design.md](design.md) · [tasks.md](tasks.md) · [verification.md](verification.md) · [deviations.md](deviations.md) · [implementation-report.md](implementation-report.md)

Every contract below defines Inputs, Outputs, Errors, Side effects, Security, Idempotency, and Compatibility (`FR-001`..`FR-005`, `INV-001`..`INV-003`, `SEC-001`, `COMP-001`..`COMP-002`).

---

## 1. `TsoAmfService::sendServerCall()` (`app/Services/TsoAmfService.php`)

```php
private function sendServerCall(
    Account $account,
    int $commandType,
    mixed $actionData,
    string $destination = 'SMC',
    string $operation = 'ExecuteServerCall',
    ?string $source = 'com.bluebyte.game.servlet.EventHandler',
    ?int $targetZoneId = null
): string
```

- **Inputs**: `Account $account`, AMF `$commandType`, typed VO or primitive `$actionData`, Flex destination/operation/source, optional `?int $targetZoneId`.
- **Outputs**: Raw AMF binary response string from `TsoClientInterface::sendCommand()`.
- **Routing rule**: Builds `$call = $this->buildServerCall($account, $commandType, $actionData, $targetZoneId)` where `$call->zoneID = $targetZoneId ?? (int) $account->dso_auth_user`, then calls:
  ```php
  return $this->client->sendCommand($account, $call, $destination, $operation, $source, (int) $call->zoneID);
  ```
- **Errors**: Propagates `SessionBusyException`, `SessionExpiredException`, `GameServerMaintenanceException`, and `RuntimeException` from `TsoClientInterface::sendCommand()` without catching or retrying.
- **Side effects**: `HttpTsoClient` caches/reuses `tso:amf_session:{$account->id}:{$gen}:{(int) $call->zoneID}` and resolves ULS `/zones/{(int) $call->zoneID}` (or legacy `zoneID={(int) $call->zoneID}`), unifying all home-zone calls onto `tso:amf_session:{$account->id}:{$gen}:{(int) $account->dso_auth_user}`.
- **Security**: Never logs `dso_auth_token` or raw cookies; preserves `TsoCurlHelper::isValidBbUrl()` and `CURLOPT_FOLLOWLOCATION = false` inside `HttpTsoClient`.
- **Idempotency**: Single transport dispatch per call; no retry or re-login at transport layer.
- **Compatibility**: `TsoClientInterface::sendCommand()` signature is unchanged; direct callers to `HttpTsoClient::sendCommand()` with `$targetZoneId = null` continue resolving `zoneId = 0` (`HttpTsoClientRedirectSafetyTest`).

---

## 2. `GameSessionGuard::isActiveFor()` & `GameSessionGuard::attempt()` (`app/Services/Game/Session/GameSessionGuard.php`)

```php
public static function isActiveFor(int $accountId): bool
```

- **Inputs**: `int $accountId`.
- **Outputs**: `bool` — `true` iff `isset(self::$active[$accountId])` in the current PHP process, otherwise `false`.
- **Errors**: None (never throws).
- **Side effects**: None (pure read). `run()` sets `self::$active[$accountId] = true` on outer entry and unsets it in `finally`.
- **Security / Isolation**: Keyed strictly by `$accountId`; account A's guard state never affects account B (`INV-003`).
- **Idempotency / Compatibility**: Additive static helper; safe to call repeatedly within or outside `run()`.

```php
private function attempt(Account $account, string $label, callable $call, ?callable $retryGameError): mixed
```

- **Inputs**: `Account $account`, diagnostic `$label`, `callable $call`, optional `$retryGameError`.
- **Zone-init (`zone_init_errors = [1001]`) contract** when `GameServerErrorException` with code in `$zoneInitCodes` is caught and `! $last` (`$attempt < $maxAttempts`):
  1. If `$attempt > 1 && ! $tookOver`: set `$tookOver = true` and call `$this->recovery->renewGameIdentity($account, $attemptIdentity)`.
  2. Sleep `$delay = $zoneInitDelay * $attempt` seconds via `Sleep::for($delay)->seconds()`.
  3. Call `$this->recovery->enterHomeZone($account)`:
     - On clean return (`errorCode === 0` + non-empty `buildings`): `continue` to retry `$call()` on the next outer attempt.
     - On `SessionExpiredException`: if `! $reloggedIn`, set `$reloggedIn = true` and run `$this->relogin($account, $tookOver)`, then `continue`; otherwise rethrow without replaying `$call()`.
     - On `GameServerErrorException(1005)`: if `! $reloggedIn`, set `$reloggedIn = true` and run `$this->relogin($account, $tookOver)`, then `continue`; otherwise rethrow without replaying `$call()`.
     - On `GameServerErrorException(1012)`: if `! $tookOver`, set `$tookOver = true` and run `$this->takeOver($account, $attemptIdentity, $reloggedIn)`, then `continue`; else if `! $reloggedIn`, set `$reloggedIn = true` and run `$this->relogin($account, $tookOver)`, then `continue`; otherwise rethrow without replaying `$call()`.
     - On `GameServerErrorException(1001)` (from `enterHomeZone` exhaustion) or any other `Throwable`: rethrow immediately and NEVER replay `$call()`.
- **Outputs**: Return value of `$call()` on success.
- **Errors**: Exhausted `GameServerErrorException`, `SessionExpiredException`, `SessionBusyException`, or `RuntimeException` propagates to caller; `ActionOutcomeException` / `ActionSkippedException` are NOT in `GameServerErrorException` hierarchy and propagate immediately without retry (`INV-001`).
- **Side effects**: Bounded sleeps, optional identity renewal (`tso:client_id:{id}` + `invalidateSession`), optional single forced login (`relogin`), and `enterHomeZone` (`CMD_ZONE_LOGIN = 1002`), all logged without tokens/passwords (`OBS-001`, `SEC-001`).
- **Idempotency**: Bounded by `max_action_attempts` (default `3`), `1` takeover, `1` forced login; never replays `$call()` unless `enterHomeZone()` confirmed zone readiness.
- **Compatibility**: Preserves `run()` signature and existing `1012`, `1005`, `SessionExpiredException`, `SessionBusyException`, and `$retryGameError` (`550`) behavior.

---

## 3. `HomeZoneRepository::get()` (`app/Services/Game/Zone/HomeZoneRepository.php`)

```php
public function get(
    Account $account,
    bool $forceRefresh = false,
    ?int $maxAgeSeconds = null,
    bool $allowStaleFallback = true,
    int $maxStaleAgeSeconds = 3600
): array
```

- **Inputs**: `Account $account`, `$forceRefresh`, optional `$maxAgeSeconds` (defaults to `ttlSeconds()` = `600`), `$allowStaleFallback` (default `true`), `$maxStaleAgeSeconds` (default `3600`).
- **Outputs**: Decoded zone array (`array<string, mixed>`).
- **Fallback rule**: In `catch (GameServerErrorException $e)`, stale fallback executes ONLY when:
  ```php
  $allowStaleFallback
      && ! GameSessionGuard::isActiveFor((int) $account->id)
      && (int) $e->getCode() === 1001
  ```
  - Inside an outer `GameSessionGuard::run()` (`isActiveFor === true`): `1001` is NEVER suppressed by `$allowStaleFallback`; it bubbles to `GameSessionGuard` for recovery.
  - Outside an outer `GameSessionGuard::run()` (`isActiveFor === false`): `refresh()` executes its own `GameSessionGuard::run()`, which clears `$active[$account->id]` in `finally` before rethrowing `1001`; `get()` then applies `$allowStaleFallback` if `stale($account, $maxStaleAgeSeconds) !== null`.
- **Errors**: Throws `GameServerErrorException`, `SessionExpiredException`, `SessionBusyException`, or transport exceptions when not eligible for stale fallback.
- **Side effects**: On live refresh with `errorCode === 0`, calls `persist($account, $zone)` updating `accounts.zone_data`, `last_sync_at`, and `status = 'online'` (preserving `friends`). Never persists non-zero error responses.
- **Security**: No credentials logged; stale warning logs only `account->id` and age in seconds.
- **Idempotency / Compatibility**: Method signature and defaults unchanged (`COMP-001`); `HomeZoneCacheBuffTest` `0`-call fresh window preserved (`INV-002`).

---

## 4. `App\Services\Game\Production\AmfZoneSnapshotProvider::forAccount()` (`app/Services/Game/Production/AmfZoneSnapshotProvider.php`)

```php
public function forAccount(Account $account, bool $forceRefresh = false): ZoneSnapshot
```

- **Inputs**: `Account $account`, `bool $forceRefresh = false`.
- **Outputs**: `ZoneSnapshot` constructed from `$this->homeZones->get($account, $forceRefresh)`.
- **Errors**: Propagates `GameServerErrorException`, `SessionExpiredException`, `SessionBusyException`, and transport exceptions from `HomeZoneRepository::get()`.
- **Side effects**: Delegates caching (`home_zone_cache_ttl_seconds = 600`), `VersionedZoneCacheInvalidator` checks, live `refresh()`, and DB persistence to `HomeZoneRepository`.
- **Security**: Inherits `HomeZoneRepository` and `GameSessionGuard` redaction/isolation rules.
- **Idempotency / Compatibility**: Implements `App\Services\Game\Production\ZoneSnapshotProviderInterface` with zero signature changes (`COMP-001`), matching `Mines\AmfZoneSnapshotProvider` delegation pattern.

---

## 5. `ProduceBuffHandler` (`app/Services/Tasks/Handlers/ProduceBuffHandler.php`)

```php
private const array SESSION_ERROR_CODES = [1001, 1005, 1012];
```

- **Inputs**: `Account $account`, `array<string, mixed> $payload` (`grid`, `production_type`, `recipe_name`, `amount`, `stacks`).
- **Pre-send contract**:
  - Fetches `$snapshot = $productionType === 2 ? $this->zones->forAccount($account, true) : $this->zones->forAccount($account);`.
  - If `($snapshot->raw()['server_response_confirmed'] ?? false) === true && is_int($initialCode) && in_array($initialCode, self::SESSION_ERROR_CODES, true)` (for **any** `$productionType`), throws `GameServerErrorException($initialCode, GameErrorResolver::getMessage($initialCode))` BEFORE calling `deliverOrder()` or `queueOrder()`.
- **Post-send contract**:
  - Once `deliverOrder()` or `queueOrder()` is about to run, `$postSend = true`.
  - `deliverOrder()` returning `$code !== 0` (including `1001`) returns `TaskActionResult::failed(__('tasks.produce_buff.delivery_unconfirmed'))` without calling `queueOrder()` or retrying `deliverOrder()`.
  - `queueOrder()` returning `null` or `$responseCode` in `SESSION_ERROR_CODES` (`1001`, `1005`, `1012`) logs warning `"[ProduceBuff] Account #{$account->id}: grid {$grid} recipe {$recipeName} returned session code {$code} after command was sent. Outcome unknown, NOT retrying."` and returns `TaskActionResult::failed(__('tasks.produce_buff.unknown_outcome', ['grid' => $grid, 'recipe' => $recipeName]))`.
  - Any `Throwable` caught while `$postSend === true` (including `1001` during `confirmBookbinderDelivery()` / `confirmBookbinderOrder()`) logs post-send unknown outcome and returns `TaskActionResult::failed(__('tasks.produce_buff.unknown_outcome', ...))`.
- **Outputs**: `TaskActionResult` (`completed` | `skipped` | `failed`) from `handleResult()`, or `string` from `handle()`.
- **Side effects**: Acquires `AccountRewardProductionLock('reward-production:account:' . $account->id, 600)`; dispatches at most one `deliverOrder` and/or `queueOrder`.
- **Security / Idempotency**: Never logs tokens/payload secrets; post-send `1001` NEVER retries (`INV-001`); never outputs `"Production: failed (Failed to initialize zone)"` (`OBS-002`).
- **Compatibility**: Preserves `ResultAwareTaskActionHandlerInterface` contract and locale keys (`tasks.produce_buff.*`).

---

## 6. `ApplyBuffHandler`, `BuffAvailabilityManager`, & `CollectDailyLoginRewardHandler`

### 6.1 `ApplyBuffHandler` (`app/Services/Tasks/Handlers/ApplyBuffHandler.php`)
- `private const array SESSION_ERROR_CODES = [1001, 1005, 1012];`
- **Inputs/Outputs**: `handle(Account $account, array $payload): string`.
- **Contract**: Both `resolveHomeZoneData()` and `revalidateWithLiveHomeZone()` catch `GameServerErrorException`; when `(int) $e->getCode()` is in `[1001, 1005, 1012]`, they MUST call `$this->buffAvailabilityManager->release($account, $payload, $acquiredBuff)` and rethrow `$e` to `GameSessionGuard`.
- **Side effects / Idempotency**: Restores deducted buff stack count in `buff_avail:{accountId}:...` before retry (`FR-005`).

### 6.2 `BuffAvailabilityManager` (`app/Services/Tasks/Execution/BuffAvailabilityManager.php`)
- `private const array SESSION_ERROR_CODES = [1001, 1005, 1012];`
- **Inputs/Outputs**: `checkAndAcquire(Account $account, array $payload): BuffAcquisitionResult`.
- **Contract**: `refreshZoneFromServer()` rethrows `GameServerErrorException` when `(int) $e->getCode()` is in `[1001, 1005, 1012]`. Because `saveSessionState()` is not called before `refreshZoneFromServer()` throws, neither `refreshed_from_server = true` nor `depleted` entries are persisted to cache key `buff_avail:{accountId}:...`.

### 6.3 `CollectDailyLoginRewardHandler` (`app/Services/Tasks/Handlers/CollectDailyLoginRewardHandler.php`)
- `private const array SESSION_ERROR_CODES = [1001, 1005, 1012];`
- **Inputs/Outputs**: `handleResult(Account $account, array $payload): TaskActionResult`.
- **Pre-send contract**: `getLatestQuestList($account)` returning confirmed `errorCode` in `[1001, 1005, 1012]` throws `GameServerErrorException($code, GameErrorResolver::getMessage($code))` before calling `sendDailyLoginRewardOk()`.
- **Post-send contract**: `sendDailyLoginRewardOk()` returning `null` or `$code` in `[1001, 1005, 1012]` returns `TaskActionResult::failed(__('tasks.daily_login.unknown_outcome'))` without retrying `sendDailyLoginRewardOk()` (`INV-001`).

- **Security & Compatibility (all three)**: No secrets logged; `AccountRewardProductionLock` and `ActionRetryPolicy` contracts preserved (`COMP-002`).
