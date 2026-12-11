# Проект: как устроен TSO Manager Admin

Пояснения к проекту для агентов. Срез: 2026-12-05. Правила стоят в `AGENTS.md`, вход в игру описан в
`game-auth.md`, справочники игры в `references.md`.

## 1. Что делает приложение

Админка и планировщик для The Settlers Online. Оператор подключает игровые аккаунты, приложение без запуска
игры входит на серверы, читает остров (здания, специалисты, бафы, ресурсы, предметы для сбора), выполняет
задачи по расписанию и собирает рынок. Модель одного оператора (ADR-001): первая регистрация создаёт
администратора, остальные запрещены.

Два разных входа, которые нельзя путать:

- вход оператора в админку: сессия Laravel + Sanctum, `app/Http/Controllers/AuthController.php`, `routes/web.php`;
- вход игрового аккаунта на серверы игры: `app/Services/TsoAuthService.php` и всё из `game-auth.md`.

## 2. Стек и окружение

- PHP 8.5, Laravel 12, Sanctum 4, Pulse, Sentry, Telescope (только локально).
- Vue 3.5 (`<script setup>`), vue-router, Vite 6, Tailwind 3.4, axios. SPA встроена в Laravel.
- PostgreSQL 17 в бою, SQLite в памяти в тестах. Redis: кэш, очереди, сессии, мьютексы игровой сессии.
- Python 3 + Py3AMF: разбор ответов игры (`storage/app/parse_zone.py`, `storage/app/parse_market.py`).
- Проверки: PHPUnit, Pint (пресет Laravel, файла `pint.json` нет), PHPStan уровень 8 (Larastan).
- Развёртывание: Docker (`docker-compose.yml`, `Makefile`), Render, локально OSPanel (хост `tso.local`,
  настройки в `.osp/`). На локальном стенде воркер очередей и планировщик запущены постоянно.
- В `require-dev` стоит `laravel/boost`: `docs/spec/laravel-constitution.md` это его правила. Если в твоём
  инструменте подключён MCP Laravel Boost, пользуйся его поиском по документации.

## 3. Слои

```
HTTP / Console / Jobs  ->  Services  ->  Models, кэш, внешние клиенты (сайт игры, load server, AMF, Python)
Vue views  ->  components + services/api  ->  JSON API
```

| Каталог | Содержимое |
| --- | --- |
| `app/Http/Controllers` | тонкие контроллеры; `Api/` отдаёт данные игры для конструктора задач, `Market/` рынок |
| `app/Http/Requests`, `Resources` | валидация и форма ответа API |
| `app/Http/Middleware` | `RequestId`, `SecurityHeadersMiddleware`, `SetLocale`, `ValidateTrustedHost`, `HttpCacheHeaders` |
| `app/Jobs` | `ExecuteScheduledTaskJob`, `AccountSyncJob`, `MarketSyncJob` |
| `app/Console/Commands` | `tso:*`: планировщик, задачи, рынок, языки, импорт каталогов |
| `app/Models` | `Account`, `ScheduledTask`, `TaskGroup`, `BotLog`, `Setting`, `User`, `Market*` |
| `app/Casts` | `SafeEncrypted` (пароль и токены аккаунта), `ZoneDataCast`, `SafeTaskStatusCast` |
| `app/Enums` | `TaskType`, `TaskStatus`, `AccountStatus`, `ScheduleType` и другие |
| `app/Exceptions` | доменные исключения; игровые ошибки это `GameServerErrorException` с кодом игры |
| `app/Providers` | `TsoServiceProvider` (синглтоны входа и транспорта), `TaskServiceProvider` (список обработчиков задач), `MarketServiceProvider` |
| `app/Support` | `Http/TsoCurlHelper`, `Security/CredentialRedactor`, `Zone/ZoneSnapshot` |

## 4. Сервисы

| Область | Где | Главное |
| --- | --- | --- |
| Вход и сессия | `TsoAuthService`, `Auth/`, `Game/Session/` | см. `game-auth.md` |
| Транспорт | `Amf/Amf3Encoder`, `Amf/Vo/*`, `Amf/Transport/HttpTsoClient`, `TsoAmfService` | кодирование AMF3 на PHP, отправка команд |
| Разбор ответов | `ZoneParserService`, `Zone/ZoneAmfExecutor`, `Game/Commands/CommandResponseDecoder`, `Tasks/Execution/GameResponseValidator` | зона и рынок разбираются Python-скриптами |
| Остров | `Game/Zone/HomeZoneRepository`, `HomeZoneResponseValidator`, `ZoneCacheInvalidator` | снимок в `accounts.zone_data`, кэш 600 с |
| Аккаунты | `AccountService`, `AccountSyncService`, `Account/Sync/*` | синхронизация, ручные действия, ручной ввод сессии |
| Задачи | `Tasks/*`, `TaskExecutionService` | раздел 5 |
| Шахты, производство | `Game/Mines/*`, `Game/Production/*`, `config/game_production*.php` | каталоги из XML игры |
| Рынок | `Market/*`, `MarketSyncService`, `MarketCacheService` | сбор лотов, история, арбитраж, публичный портал |
| Языки | `Lang/*` | импорт игровых переводов из XML, экспорт словарей во фронтенд |

## 5. Как выполняется задача

```
routes/console.php: каждую минуту tso:run-scheduler
  TaskSchedulerEngine: recoverStaleTasks -> processDueTasks -> processAccountSync -> рынок -> очистка логов
    reserveAndDispatchTask -> ExecuteScheduledTaskJob(taskId, executionToken)       очередь tso-tasks
      TaskExecutionService::execute
        TaskStateMachine      reserve / start / progress / heartbeat / finish, CAS по execution_token
        SequenceRunner -> StepRunner -> SingleActionExecutor
          ActionRetryPolicy -> GameSessionGuard            восстановление сессии
            TaskHandlerRegistry -> Handler::handle(Account, payload) -> TsoAmfService
```

- Режимы `TSO_SCHEDULER_MODE`: `queue` (отдельный воркер), `cron` (тик сам разбирает очереди), `sync`.
- Очереди: `tso-tasks`, `tso-accounts`, `tso-market`, `default` (`config/game.php`, ключ `queues`).
- `ExecuteScheduledTaskJob`: одна попытка, таймаут 150 с. `AccountSyncJob` и `MarketSyncJob`: уникальные,
  3 попытки, таймаут 120 с. `retry_after` очереди (200 с) обязан быть больше таймаута джобы.
- Типы задач: `App\Enums\TaskType`. Обработчики: `app/Services/Tasks/Handlers/`, список в
  `TaskServiceProvider`. Обработчик реализует `TaskActionHandlerInterface` (`supports`, `handle`).
- Состояния: `pending`, `queued`, `running`, `completed`, `failed`, `cancelled`. Зависшие задачи возвращает
  `recoverStaleTasks` по `heartbeat_at`.

## 6. API и фронтенд

- `routes/api.php`: группа `auth:sanctum` (`/accounts`, `/tasks`, `/task-groups`, `/game/*`, `/logs`,
  `/settings`, `/market/*`) и публичная `/public/market/*` с ограничением частоты и кэш-заголовками.
- `routes/web.php`: оболочка SPA, `/admin/login`, `/admin/register`, `/healthz`.
- `resources/js`: `views/` (экраны, `Tasks.vue` самый большой), `components/`, `services/` и `services/api/`,
  `composables/`, `lang/` (словари, `generated/` собирается командой).
- Тесты фронтенда: `tests/js/*.test.mjs` на `node:test`.

## 7. Наблюдаемость

Sentry, Pulse (`/pulse`), Telescope локально. `RequestId` проставляет `X-Request-Id` и передаёт его в логи и
в джобы. Медленные запросы дольше 200 мс пишутся как `[Slow query]`. Префиксы логов игры: `[TsoAuth]`,
`[TsoAmf]`, `[GameSession]`, `[TsoConfig]`. Журнал для оператора: модель `BotLog`.

## 8. Спецификации

`docs/spec/README.md` это индекс. Общие правила: `constitution.md`, `laravel-constitution.md`,
`security-refactor/` (процесс SDD, правила исполнителя, гейты, чек-лист безопасности). Пакеты фич:
`session-reuse`, `scheduler-reliability`, `architecture-hardening`, `build-mine`, `collect-building`,
`buff-production-queue`, `production-recipe-sources`, `market-tradeables` и другие. Читать по
CONSTITUTION POLICY из `AGENTS.md`.

## 9. На чём спотыкаются

- Успешный вход не значит, что остров готов. Ответ с кодом 0 и пустым списком зданий нельзя принимать за
  снимок (`session-readiness-planner-load`).
- Тип ответа игры не равен номеру команды: запрос зоны возвращает тип 1002, команда 91 возвращает 91.
- В AMF встречается `double` там, где ждёшь целое: в PHP это обязаны быть `float`.
- `ArrayCollection` в AMF несёт вложенное значение, пропуск которого молча сдвигает разбор.
- Долгоживущий воркер держит старый код: после правки PHP результат виден только после его перезапуска.
- Кэш `file` или `array` при работающем воркере ломает общую игровую сессию.
- `npm run build` требует рабочего PHP: перед сборкой вызывается `tso:lang:export-frontend`.
