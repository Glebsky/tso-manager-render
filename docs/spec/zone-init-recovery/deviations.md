# Deviations — Zone Init Recovery (`1001`) & Home-Zone Routing

**Status:** Implemented  
**Navigation:** [README.md](README.md) · [research.md](research.md) · [requirements.md](requirements.md) · [design.md](design.md) · [contracts.md](contracts.md) · [tasks.md](tasks.md) · [verification.md](verification.md) · [implementation-report.md](implementation-report.md)

| Date | Task / Spec Section | Code vs Spec Deviation | Resolution / Justification |
|---|---|---|---|
| 2026-11-29 | `tasks.md` / `verification.md` (`Commands`) | `DEV-001`: `php -d memory_limit=512M artisan test` could not run the full test suite in this environment because `artisan test` spawns a child PHPUnit process without forwarding the parent `-d memory_limit=512M` flag under OSPanel's default `128M` `php.ini` (exhausting memory while loading `config/game_production.php`). In addition, `.env` is intentionally absent and forbidden to create/modify (`AGENTS.md` / `SEC-001`), preventing unconfigured `.env` Artisan execution and live game server startup. | Ran the full PHPUnit suite directly via `php -d memory_limit=512M vendor\bin\phpunit --no-progress` with ephemeral PowerShell environment variables (`$env:APP_ENV='testing'`, `$env:APP_KEY='base64:...'`), Pint via `php -d memory_limit=512M vendor\bin\pint --test`, and PHPStan / `npm run build` with ephemeral `$env:APP_ENV='local'`. No `.env` file was created or modified, no application code workarounds were introduced, and live `.env` server startup / real game account verification is deferred to the operator (`verification.md`, `implementation-report.md`). |
| 2026-11-29 | Phase 0 Baseline / `verification.md` | `DEV-002`: The local Python environment initially lacked `Py3AMF`, causing `7` baseline PHPUnit errors in `DailyLoginParserTest`, `RewardSafetyTest`, and `ZoneParser*Test`. | With explicit user authorization, `Py3AMF-0.9.1` was installed via `pip` in the local Python environment so Python-backed AMF parser tests run deterministically (`16/16` passed). Zero `composer.json`, `composer.lock`, `package.json`, or `package-lock.json` dependencies were added or modified. |


## Перенос на актуальный master (2026-12-07)

Реализация была написана на базе `e0eaa6c` (до `1376a94`, session-readiness-planner-load). В рабочей копии поверх нового master это выглядело как откат гардов `HomeZoneRepository` (проверка `errorCode`/`server_response_confirmed`, запрет персиста пустой зоны, повторное чтение пустой зоны). Изменения перенесены трёхсторонним слиянием (`e0eaa6c` → WIP → `master`):

- Гарды `1376a94` сохранены; из этого пакета в `HomeZoneRepository` осталась только проверка `GameSessionGuard::isActiveFor()` перед stale-фолбэком на `1001`.
- `tests/Feature/HomeZoneRepositoryTest.php`: хелперы объединены — `guard(?ZoneParserService)` и `repository(?ZoneParserService, ?GameSessionGuard)`; новые тесты пакета вызывают `repository(guard: $guard)`.
- Исходный снимок WIP сохранён в `refs/backup/zone-init-recovery-wip`.
- Ревью: замечания «последняя попытка не пробрасывает 1001» и «1001 при подтверждении обрывает цикл» проверены по коду и не подтвердились: `attempt()` делает `if ($last) throw $e;` до ветки zone-init, а `enterHomeZone()` сам повторяет 1001 до 3 раз с паузой, после чего проброс 1001 — ожидаемое поведение (тест `test_get_inside_game_session_guard_exhausting_1001_recovery_rethrows_1001_instead_of_returning_stale_zone`).
