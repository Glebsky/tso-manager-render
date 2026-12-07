# Zone Init Recovery (`1001`) & Home-Zone Routing

## Status

Implemented

## Goal

Eliminate recurring `1001` (`SERVER_ZONE_INIT_FAILED` / `"Production: failed (Failed to initialize zone)"`) task failures by making home-zone AMF transport routing, `GameSessionGuard` `zone_init_errors` recovery, `HomeZoneRepository` / `Production\AmfZoneSnapshotProvider` freshness and fallback gating, and `1001` error classification across `ProduceBuffHandler` and sibling handlers consistent — while strictly preserving the post-send no-retry invariant (`unknown_outcome`) and outbound traffic caching (`HomeZoneCacheBuffTest`).

## Non-goals

- Modifying `.env`, secrets, database schema/migrations, Composer/NPM dependencies, or frontend Vue components.
- Retrying mutating game commands (`queueOrder`, `deliverOrder`, `buildMine`, `upgradeMine`, `sendDailyLoginRewardOk`) after dispatch (`postSend = true`).
- Breaking `HomeZoneRepository` stale-zone fallback for read-only HTTP endpoints outside `GameSessionGuard`.
- Breaking `HomeZoneCacheBuffTest` outbound-traffic caching (`0` extra `getZone` calls while persisted `zone_data` is fresh `< 600s` and un-invalidated).
- Altering post-send error handling in `CollectBuildingHandler`, `CollectPickupsHandler`, `SendSpecialistHandler`, `StartProductionHandler`, `StopProductionHandler`, `AccountSyncFetcher`, or `MarketOfferFetcher` (documented in [research.md](research.md); outside this package's change scope).

## Read order

1. [research.md](research.md)
2. [requirements.md](requirements.md)
3. [design.md](design.md)
4. [contracts.md](contracts.md)
5. [tasks.md](tasks.md)
6. [verification.md](verification.md)
7. [deviations.md](deviations.md)
8. [implementation-report.md](implementation-report.md)

Governing references: [constitution.md](../constitution.md), [laravel-constitution.md](../laravel-constitution.md), [01-process.md](../security-refactor/01-process.md), [02-architecture-rules.md](../security-refactor/02-architecture-rules.md), [04-quality-gates.md](../security-refactor/04-quality-gates.md), [05-security-checklist.md](../security-refactor/05-security-checklist.md).

## Baseline summary (Phase 0)

- Working tree pre-existing uncommitted changes observed via `git status --short`: `M AGENTS.md` and `M package-lock.json` (neither belongs to this spec package and neither may be overwritten or claimed). `.env` is intentionally absent and read-only/forbidden to create or modify.
- Baseline PHPUnit before `Py3AMF` installation: `Tests: 852, Assertions: 5770, Errors: 7` (all 7 errors in `DailyLoginParserTest`, `RewardSafetyTest`, and `ZoneParser*Test` due to missing `Py3AMF`). After installing `Py3AMF-0.9.1`, `DailyLoginParserTest|RewardSafetyTest|ZoneParser` passed (`16/16`).
- Baseline tool gates: `./vendor/bin/pint --test` (with `memory_limit=512M`) passed; `./vendor/bin/phpstan analyse` passed (`0` errors); `npm run build` passed; `node --test tests/js/*.test.mjs` passed `29/30` (`1` pre-existing failure in `tests/js/taskActionList.test.mjs:66`).
- Dependency audits (`composer audit --locked` and `npm audit`) reported pre-existing advisories on locked dependencies (dependency upgrades require separate explicit approval).

## Mandatory constraints

- PHP `^8.5` (`declare(strict_types=1);`), Laravel `^12.0`, PostgreSQL production semantics, Redis cache and locks.
- Never modify `.env` or secrets, and never log tokens, passwords, cookies, or raw credentials.
- Never retry mutating commands after they have been sent to the game server (`INV-001`).
- Preserve home-zone cache TTL (`home_zone_cache_ttl_seconds = 600`) and invalidation semantics (`INV-002`).
- Keep cache keys, locks, client identities, and guard state strictly isolated per account (`INV-003`).
- Keep status consistent across all files in this package (`Implemented`). Use relative links only and UTF-8 without BOM.

## Open questions

- None blocking. All protocol, transport routing, guard nesting, freshness, and handler behaviors are verified against the codebase and `docs/references/client_scripts.txt` in [research.md](research.md).
