# TSO Manager: стабильная авторизация и полнота синхронизации

Статус: **Draft** (2026-12-07). Формат: однофайловая TDD-спецификация. Требует решений Q1 и Q2 перед реализацией.

## Цель

Аккаунт на любом методе входа (CipSoft-аккаунт после миграции или ещё не мигрированный Ubisoft Connect) должен входить с первой попытки нужным методом, не накапливать неудачные входы, ведущие к CAPTCHA, и не зацикливаться на повторных логинах. Синхронизация должна доставлять на сайт все здания острова, включая новые.

## Что установлено (доказательства)

### F1. Запомненный метод входа стирается при каждом логине — воспроизведено

`TsoAuthService::performLogin()` сначала вызывает `resetSession()`, а та делает `Cache::forget('tso:auth_flow:{id}')` (добавлено в `5d15f007`, 2026-09-10). Только после этого вычисляется `preferredFlow()`, которое поэтому всегда возвращает `legacy`. Фаза Ф6 `session-reuse` фактически отключена, тестов на неё нет.

Разовая проверка (подкласс `TsoAuthService` с заглушками `loginLegacy`/`loginOAuth`, array-кеш, без сети):

```
login#1 order: legacy -> oauth
remembered flow after #1: 'oauth'
login#2 order: legacy -> oauth   (ожидалось: oauth first)
```

### F2. CAPTCHA на legacy-входе блокирует OAuth — воспроизведено

Если CipSoft-форма отвечает CAPTCHA, `performLogin()` сразу ставит 15-минутный кулдаун и `session_expired`, OAuth не пробуется:

```
login#3 threw: Captcha required: ...
login#3 order: legacy
cooldown set: true
```

Связка F1+F2 объясняет «одни аккаунты синхронизируются, другие нет»: для не мигрированного (Ubisoft) аккаунта каждый вход начинается с заведомо неудачной CipSoft-попытки, портал копит неудачи и включает CAPTCHA, после чего аккаунт застревает, хотя Ubisoft-вход прошёл бы. Мигрированные аккаунты проходят legacy сразу и работают.

### F3. Unified Load Server (ULS) реализован без эталона — риск

С `b3919b0` парсер предпочитает ULS-адрес `{ls}/v1/territories/{t}/realms/{r}`, если на странице `uls=true`, даже когда есть `bb`. Протокол `POST .../zones/{id}` с `DSOAUTHUSER/DSOAUTHTOKEN` не найден ни в одном эталоне:

- `docs/references/client_scripts.txt` — только BigBrother: `bb + "authenticate"` и `bb + "Z" + time` (`cBigBrotherMessage`).
- Актуальный SWF-клиент `C:\OSPanel\home\tso_client_swf` (CHANGELOG до 2026-11-01): `gInitStaticForAllZones.as:155` читает только параметр `bb`; параметров `uls/ls/territory/realm` в исходниках нет.
- Лаунчер `C:\OSPanel\home\tso_client` 1.6.0.1 передаёт flashvars в клиент как есть.
- Подтверждение есть только в фикстурах тестов, живого дампа нет.

Если догадка неверна, аккаунт с `uls=true` получает `bb_url`, на котором проверка сессии даёт 404 → `alive=no` → новый логин при каждой синхронизации → ещё больше входов → CAPTCHA (см. F2). Неизвестно также, не создаёт ли проба `POST /zones/0` новую игровую сессию.

### F4. Эталонный лаунчер уже отказался от Ubisoft OAuth

`tso_client` `c5b20f2` (2026-10-04, «remove old auth logic») удалил ветку `/oauth/start` → Ubisoft целиком; остался только CipSoft-вход `POST /{lang}/api/user/login` (`name`, `password`) с поддержкой `recaptcha`-токена через окно капчи. Портал при этом всё ещё предлагает кнопку Ubisoft Connect, а логи от 2026-12-06 показывают живые ответы Ubisoft API. Вывод: OAuth пока работает, но это уходящий путь; не мигрированные аккаунты нужно явно помечать и подсказывать владельцу миграцию.

### F5. Тесты ходят в живую игру — подтверждено

В `storage/logs/laravel-2026-12-06.log` (окружение `testing`) есть настоящие ответы thesettlersonline.ru/.de/.com и `api.partners.ubisoft.com`, включая реальную CAPTCHA с `request_id`. Источник, например, `MarketServerConnectionTest::test_multi_server_scheduler_command_continues_on_single_server_failure` (аккаунты `ru_user@test.com`, `de_user@test.com` без мока `TsoAuthService`). Прогон 2026-12-07 с прокси-заглушкой `127.0.0.1:9` подтвердил попытки соединения с `www.thesettlersonline.com:443` из тестов. Это нарушает конституцию §7 и каждым прогоном отправляет неудачные входы с IP разработчика.

### F6. Незакоммиченная работа `zone-init-recovery` откатывает защиту готовности острова

Относительно `HEAD` рабочее дерево удаляет из `HomeZoneRepository` проверку `readLiveZone()` (некорректный код ответа, `server_response_confirmed`) и отказ `persist()` сохранять пустую зону, а также повторное чтение пустого ответа. Это возвращает дефект из `session-readiness-planner-load`: ответ `0` с пустыми зданиями снова может затереть рабочий снимок. Перед коммитом `zone-init-recovery` защиту нужно вернуть.

### F7. Новое здание не видно на сайте — не воспроизведено, нужны данные

Локально нет `.env` и базы, живые данные недоступны. Точки, где здание может потеряться (проверять по порядку):

1. AMF → `storage/app/parse_zone.py`: здание берётся, только если alias VO содержит `BuildingVO`.
2. Снимок → `accounts.zone_data`: при `1001` используется устаревший снимок (`HomeZoneRepository::get`, stale fallback), а `last_sync_at` может не обновиться.
3. Страница `AccountDetail.vue`: карточки рендерятся с `:key="b.buildingGrid"` — отсутствующий или повторяющийся `buildingGrid` ломает список; фильтр режима `27` скрывает `isBought`-исключения и названия с `Bandit/Mountain/Ruins/Camp/Loot`; неизвестное имя показывается как «очеловеченный» id и не находится поиском по русскому названию.

Нужно от владельца: точное название здания (как в игре) и аккаунт. Дальше — пункт D8.

## Глобальные ограничения

- PHP ^8.5, Laravel ^12, Vue 3; PostgreSQL + Redis в продакшене.
- Не создавать и не менять `.env` и секреты; не логировать токены, пароли, cookies.
- Не больше одного принудительного логина на синхронизацию (`AccountSyncFetcher::MAX_RELOGINS = 1`) и на действие (FR-009) — сохранить.
- Не повторять мутирующие команды после отправки (INV-001).
- Кулдаун при CAPTCHA/2FA: 900 с (`account_login_cooldown:{id}`) — сохранить значение.
- Тесты не обращаются к реальной игре (конституция §7).
- Гейты: `php -d memory_limit=1G vendor\bin\phpunit` с временными `APP_ENV=testing` и `APP_KEY` (так как `.env` нет и `artisan test` падает на `APP_KEY`), `vendor\bin\pint --test`, `vendor\bin\phpstan analyse`, `npm run build`, `node --test tests/js/*.test.mjs`.

## Открытые решения

- **Q1. Где хранить метод входа аккаунта.** Рекомендация: колонка `accounts.auth_method` (`auto|cipsoft|ubisoft`, по умолчанию `auto`) + `auth_method_confirmed_at`; переживает сброс Redis, видна в интерфейсе, позволяет вручную закрепить метод. Альтернатива: только кеш (исправить F1, TTL 30 дней) — без миграции, но после очистки Redis аккаунт снова начинает с неверного метода.
- **Q2. ULS.** Рекомендация: использовать `bb`, если он есть и валиден; ULS — только когда `bb` отсутствует и только при `TSO_ULS_ENABLED=true` (по умолчанию `false`) до получения живого дампа. Альтернатива: оставить предпочтение ULS как сейчас.

## Поставки (по порядку)

### D0. Тесты без сети (сначала, защищает IP)

- Файлы: `tests/TestCase.php`; `tests/Feature/MarketServerConnectionTest.php` и другие тесты, найденные прогоном с заглушкой.
- Решение: в `TestCase::setUp()` выставить процессу `http_proxy`/`https_proxy` на `http://127.0.0.1:9` и `no_proxy=127.0.0.1,localhost` (libcurl читает их сам; loopback-фикстуры `AuthTransportLoopbackServer` продолжают работать). Протекающие тесты перевести на мок `TsoAuthService` / `TsoClientInterface`.
- RED: новый `tests/Unit/NoLiveNetworkTest` — `curl` на `https://www.thesettlersonline.com/` из теста должен вернуть ошибку соединения через прокси.
- Проверка: полный прогон; в логе `testing` нет строк `[TsoAuth] Legacy (CipMigrated) login response` и `Failed to connect to www.` .

### D1. Не стирать запомненный метод при логине (F1)

- Файлы: `app/Services/TsoAuthService.php`; новый `tests/Unit/Services/Auth/TsoAuthFlowOrderTest.php`.
- Интерфейс: `resetSession(Account $account, bool $forgetFlow = false): void`; `performLogin()` вызывает `resetSession($account)` без забывания метода; `AccountService::updateSession()` при смене пароля и ручной сброс вызывают с `forgetFlow: true`.
- RED: заглушки как в F1. Ожидание: первый вход `['legacy','oauth']`, второй — `['oauth']`.
- GREEN: минимальная правка выше. Регрессия: `SessionReuseTest`, `SessionLockTest`, `UbisoftConnectAuthClientTest`.

### D2. CAPTCHA одного метода не блокирует другой (F2)

- Файлы: `app/Services/TsoAuthService.php`, тест в `TsoAuthFlowOrderTest`.
- Решение: CAPTCHA/2FA на методе X записывается как исключение этого метода, цикл переходит к следующему. Кулдаун 900 с и `session_expired` ставятся, только если все разрешённые методы провалились и хотя бы один — CAPTCHA/2FA. 2FA Ubisoft без возможности решения остаётся терминальной.
- RED: legacy = CAPTCHA, oauth = успех → вход успешен, кулдауна нет, порядок `['legacy','oauth']`. Оба CAPTCHA → `AuthChallengeException`, кулдаун есть, каждый метод вызван ровно один раз.

### D3. Явный метод входа на аккаунте (Q1, вариант A)

- Файлы: миграция `add_auth_method_to_accounts`; `app/Enums/AuthMethod.php`; `app/Models/Account.php` (cast); `app/Services/TsoAuthService.php`; `app/Http/Resources/AccountResource.php`; `app/Http/Requests/Account/*`; страница настроек аккаунта и бейдж в `AccountCard.vue`; `lang/{ru,en,uk}`.
- Поведение: `cipsoft` → только legacy; `ubisoft` → только oauth; `auto` → сначала запомненный/последний успешный, после успеха записать метод и `auth_method_confirmed_at`. Для `ubisoft` показывать подсказку о миграции (см. F4).
- RED: `AccountAuthMethodTest` — `ubisoft` не вызывает `loginLegacy`; `auto` после успешного oauth сохраняет `ubisoft`; ручной выбор не перезаписывается автоматикой.

### D4. Ограничение частоты полных логинов

- Файлы: `app/Services/TsoAuthService.php`, `config/game.php` (`login_budget_per_hour`, по умолчанию 3), тест.
- Решение: перед `performLogin()` проверять счётчик полных логинов аккаунта за 60 минут; при превышении бросать `AuthChallengeException::cooldown` без HTTP-запросов. Защищает от петли «проверка → 404 → логин» (F3) и планировщика, запускающего синхронизации подряд.
- RED: четвёртый логин за час не делает ни одного вызова `loginLegacy/loginOAuth`.

### D5. ULS только по флагу (Q2, вариант A)

- Файлы: `app/Services/Auth/TsoPlayPageParser.php`, `config/game.php` (`uls_enabled` из `TSO_ULS_ENABLED`), `tests/Unit/Services/Auth/TsoPlayPageParserTest.php`.
- Решение: при валидном `bb` вернуть его; ULS-адрес — только если `bb` пуст и флаг включён; иначе существующие запасные пути через `chatS`/`realm`. При каждом логине логировать набор ключей flashvars (`bb, uls, ls, territory, realm`) без значений — чтобы увидеть, какие аккаунты получают ULS.
- RED: переписать `test_prefers_uls_url_over_legacy_bb_when_uls_flag_is_true` → при выключенном флаге ожидается `https://r02-ls.thesettlersonline.ru/`; отдельный тест для включённого флага.
- Доказательство перед включением флага: снять в DevTools живой обмен с load server у мигрированного аккаунта и положить в `docs/references/uls/` (без токенов).

### D6. Вернуть защиту готовности острова (F6)

- Файлы: `app/Services/Game/Zone/HomeZoneRepository.php` (рабочее дерево), `tests/Feature/HomeZoneRepositoryTest.php`.
- Решение: перенести поверх изменений `zone-init-recovery` проверку `readLiveZone()` и отказ `persist()` от пустой зоны из `HEAD`.
- RED: аккаунт с валидным снимком; ответ `errorCode=0`, `buildings=[]` → снимок, друзья, статус и `last_sync_at` не меняются. Регрессия: `HomeZoneCacheBuffTest`, `GameSessionRecoveryTest`, `TsoAmfZoneRoutingTest`.

### D7. Синхронизация не принимает пустой ответ как успех

- Файлы: `app/Services/Account/Sync/AccountSyncFetcher.php`, `AccountSyncPersister.php`, `tests/Feature/AccountSyncTest.php`.
- Решение: использовать ту же проверку снимка, что и D6; при пустом ответе — ошибка «остров ещё загружается», старый снимок сохраняется.

### D8. Новое здание (F7)

- Шаг 1, диагностика: artisan-команда `tso:zone:trace {account} {needle} [--file=]` — один охраняемый живой запрос зоны (или разбор сохранённого `.amf`), вывод: есть ли строка в сыром AMF, есть ли здание в разобранном `buildings`, его `buildingGrid`, `buildingMode`, `isBought`, имя. Без записи в базу.
- Шаг 2, по результату: (а) не в AMF-разборе — расширить `parse_zone.py` и добавить фикстуру; (б) в `zone_data`, но не на странице — исправить ключ карточки (`buildingGrid`, иначе `grid`, иначе `имя-индекс`), вынести в `resources/js/lang/buildingKey.js` с тестом `tests/js/buildingKey.test.mjs`, проверить фильтры; (в) имя неизвестно — добавить локализацию через `tso:lang:import` из свежих XML.
- RED (для б): два здания без `buildingGrid` дают разные ключи.

## Риски

- Не знаем реальный протокол ULS; D5 намеренно консервативен.
- Ubisoft OAuth может отключиться в любой момент (F4); D3 делает это видимым по аккаунту.
- CAPTCHA CipSoft нельзя решить на нашем домене (ключ reCAPTCHA привязан к порталу); остаётся ручная вставка сессии через `UpdateAccountSessionRequest`.
- D6 конфликтует с незакоммиченной работой; делать до её коммита.

## Вне области

Решение CAPTCHA в веб-интерфейсе, перенос десктопного лаунчера, изменение интервалов планировщика, развёртывание на Render.


## Живая проверка на боевой базе (2026-12-07)

Снимок: 19 аккаунтов, 15 уже на ULS (`login.thesettlersonline.com/v1/territories/{t}/realms/{r}`) и работают — гипотеза F3 про «выдуманный ULS» не подтвердилась, ULS живой.

| Аккаунт | Симптом | Причина (проверено) | Итог |
| --- | --- | --- | --- |
| #19 de | `error`, синк с 15.09, `Session verification unavailable (HTTP 522)` | старый load server `r11-ls.diesiedleronline.de` мёртв (Cloudflare 522). `verifySession()` трактует 5xx как «неизвестно» и откладывает вход навсегда → новый ULS URL никогда не получается | ручной вход → ULS `de/realms/11`, синк OK (починено в базе) |
| #7 de, #16 pl | то же 522 | тот же мёртвый load server + сохранённые логин/пароль отклоняют И CipSoft, И Ubisoft (errorCode 3, Invalid credentials) | нужны актуальные учётные данные |
| #11 es | `session_expired` с 25.11 (капча Ubisoft) | пароль отклоняют оба провайдера; повторные неудачи дали капчу | нужны актуальные учётные данные |
| #6 ru и др. | `last_sync_at` старый, хотя рынок синкается | `settings.sync_interval = 0` — автосинк аккаунтов выключен настройкой, только ручной | не баг |

Новые здания (#22 MadFX): `QuestionableLab`, `HarbourAid`, `EW_Corn_*`, `EW_Ore_*` есть в `zone_data` и на странице, но их нет ни в `resources/js/lang/generated/*.json`, ни в `docs/references/xml`, ни в SWF-клиенте → рендерятся голым английским id («Questionable Lab», «E W Corn Seed To Water»), без иконки и не ищутся по-русски среди 1147 зданий. Там же 5 дублей `buildingGrid` (рудники) — ключ `:key="b.buildingGrid"` неуникален.

### Добавления в план

- **D-522 (первый приоритет).** `TsoAuthService::verifySession()` для не-ULS `bb_url`: Cloudflare 520–526 или N подряд неудачных проб → считать load server мёртвым, вернуть `false` и дать сделать один вход (страница игры выдаст ULS). Тест: локальный сервер отдаёт 522 → `verifySession` = false; 503 → по-прежнему исключение.
- **D-i18n.** Фолбэк-каталог `resources/js/lang/overrides/{ru,en,uk}.json` для зданий, которых нет в сгенерированном; команда `tso:zone:unknown-buildings` для списка неизвестных id по всем аккаунтам; пометка «новое» в UI. Уникальный ключ карточки `${buildingGrid}:${uniqueId1}:${uniqueId2}`.


## Реализация и новые факты (2026-12-07, ветка `fix/auth-stability`)

Сделано:

- `TsoAuthService::performLogin()` — запомненный flow читается до `resetSession()`, не теряется при неудаче; CAPTCHA на одном провайдере не блокирует другой, cooldown только если не сработал ни один.
- `TsoAuthService::verifySession()` — legacy `bb_url` с Cloudflare 520–526 → `false` (один перевход за новым ULS); 503 и пр. по-прежнему «deferred». HTTP-проба вынесена в `probeLegacyAuthenticate()`.
- UI: ключи карточек зданий через `resources/js/utils/buildingKeys.js`; бейдж «Новое» (`isKnownBuilding()` в `gameNames.js`, ключи `account.building_new*` в `lang/{en,ru,uk}/ui.php`). На MadFX помечены 8 зданий 6 типов.
- Тесты: `tests/Feature/AuthStabilityTest.php` (5), `tests/js/buildingKeys.test.mjs` (3).

Прогон: 918 PHP-тестов; после изоляции от локального `.env` (локаль `ru`, выключенный sync) остаётся только до правок падавший `SecurityHardeningTest::test_sensitive_account_action_endpoints_are_rate_limited` (500 вместо 429). JS: 1 предсуществующее падение в `taskActionList.test.mjs`. Важно: тесты читают `.env` — запускать с `APP_LOCALE=en`, `TSO_ACCOUNT_SYNC_ENABLED=true`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`.

Факты с живого портала:

- Игра переехала на **Unity WebGL** (`/frontend/debug/unity/SWMMO/Build/*.data|.wasm`, сборка от 30.11.2026). `gmGameVars()` на странице игры больше **не содержит `bb`**: только `uls=true&ls=https://login.thesettlersonline.com&territory=..&realm=..`, `s=<staticFilesURL>`, `chatS`, `dsoAuthUser/Token`.
- В метаданных официального клиента есть шаблоны `{0}/v1/territories/{1}/realms/{2}` и `{0}/zones/{1}` — формат ULS в проекте совпадает с клиентом (риск F3 снят). Значит фолбэк `https://r01-ls.<domain>/` в `performLogin()` строит заведомо мёртвый адрес — его стоит убрать (следующий шаг).
- Локализация больше не лежит отдельным `localization_oasis.xml`: клиент грузит `loca/` из `staticFilesURL` по шаблону `{0}/{1:x}/{2}` (контент-хэш), а список файлов — внутри `data.unity3d` (сжатый бандл). Для импорта русских названий нужен распаковщик Unity (напр. UnityPy) или перехват запроса `loca` в DevTools.


## Локализация из Unity-клиента (2026-12-07)

- Источник: `data.unity3d` внутри `/frontend/debug/unity/SWMMO/Build/<hash>.data` содержит TextAsset `filehashing.mapping` (имя файла → sha1). Файлы лежат по `{s}/GFX_HASHED/<dir>/<sha1>.<ext>`, напр. `https://www.thesettlersonline.ru/frontend/GFX_HASHED/loca/<sha1>.xml` (каталог сохраняется, имя заменяется хэшем). Распаковка — UnityPy.
- Формат `loca/<locale>.xml` совпадает со старым `<oasis><translations><s name=..><t id text/>`, `tso:lang:import` принимает его без изменений. Импортированы `ru-ru` (36953) и `en-uk` (37900), затем `tso:lang:sync-uk` и `tso:lang:export-frontend`.
- `EW_<Workyard>_<Chain>` не имеют записи в BUI; имя берётся из чертежа `RES.EffectBuff_UpgradeEpicChain_<Chain>` без префикса «Чертеж:» (`epicChainName()` в `gameNames.js`).
- `performLogin()` больше не подставляет `https://r01-ls.<domain>/`: без `bburl` допускается только уже сохранённый ULS URL, иначе исключение «Game page did not provide a load server URL».
