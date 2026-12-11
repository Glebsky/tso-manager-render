# Авторизация на серверах игры (The Settlers Online)

> Срез: 2026-12-05. Составлено чтением кода `admin` (рабочее дерево; в нём были незакоммиченные правки слоя
> авторизации) и эталонного клиента `tso_client`. Игровые серверы при подготовке не вызывались.
> Не путать со входом оператора в саму админку (Laravel session + Sanctum, `AuthController`, ADR-001):
> здесь только вход игровых аккаунтов. Навык с порядком работы: `.agents/skills/tso-game-auth/SKILL.md`.

## 1. Источники и их вес

Протокол игры это внешний контракт (`docs/spec/constitution.md`, §7). Менять его можно только по явному
требованию или по снятому доказательству. Вес источников по убыванию:

1. Живой AMF-трафик: `docs/references/amf/` (сессия браузера 2026-08-28, 8 пар запрос/ответ).
2. Эталонный клиент `tso_client` (`C:/OSPanel/home/tso_client`, upstream `fedorovvl/tso_client`, лаунчер 1.6.0.1):
   `client/login.xaml.cs`, `client/PostSubmitter.cs`, `client/Servers.cs`, `client/Main.xaml.cs`.
3. Декомпилированный клиент `docs/references/client_scripts.txt`. Это снимок старше живой игры: в нём нет
   `dZoneLoginVO`, команды входа в зону 1002 и Unified Load Server.
4. Спеки: `docs/spec/session-reuse/` (INV-1…INV-6, `contracts/auth-session.md`),
   `docs/spec/scheduler-reliability/requirements.md` (FR-008, FR-009, INV-004),
   `docs/spec/session-readiness-planner-load/README.md`.

## 2. Модель: три слоя сессии

| Слой | Что это | Чем подтверждается | Где в admin |
| --- | --- | --- | --- |
| 1. Веб-сессия портала | cookie `SESS*` сайта региона и пара `dsoAuthUser` / `dsoAuthToken` со страницы play | логин и пароль | `TsoAuthService`, `Auth/TsoPlayPageParser` |
| 2. Load server (BigBrother, `bb`) | выдаёт адрес игрового сервера для зоны, держит очередь входа | `DSOAUTHUSER` + `DSOAUTHTOKEN` | `Amf/Transport/HttpTsoClient::resolveServerUrl` |
| 3. Игровая сессия | AMF-канал: `DSId` (выдаёт сервер), `dsoAuthRandomClientID` (идентичность запущенного клиента), вход в зону | каждый `dServerCall` несёт токен, пользователя и client id | `HttpTsoClient::dispatchCommand`, `TsoAmfService`, `Game/Session/*` |

Главное следствие: у аккаунта одна игровая сессия. Новый resolve на load server или новый client id
вытесняет прежнюю сессию, вытесненный получает ошибку 1012 (`NEWER_SESSION_DETECTED`). Поэтому почти все
правила ниже сводятся к одному: не создавать вторую сессию без необходимости.

## 3. Эталон: tso_client

### 3.1. Полный вход (`login.xaml.cs`, `MainAuth`, строки 147–255)

Одна cookie-банка (`CookieCollection`) на всю цепочку, не больше 6 попыток.

| № | Запрос | Тело формы | Что ожидается |
| --- | --- | --- | --- |
| 1 | POST `{domain}{loginPath}` | `name`, `password` (оба через `Trim()`), при капче ещё `recaptcha` | тело содержит `OKAY` |
| 2 | POST `{domain}{main}` | `start=1` | ответ не разбирается |
| 3 | GET `{domain}{play}` | нет | HTML со строкой flashvars |

`loginPath` это поле `uplay` из `Servers.cs` с заменой `uplay` на `login`, например `/ru/api/user/login`.

Разбор шага 3 (`PrepareFlash`, строка 274) и капчи (строка 183):

```
return "(?<tso>lang.*)"                      новая страница; старая: thisProgram: "(?<tso>lang.*)"
loggedInUserName = '([А-Яа-яёЁйЙA-Za-z0-9_-]+)';   ник; если не найден, ником считается логин
"captcha"\s*:\s*"(?<key>[^"]+)"              site key reCAPTCHA из ответа шага 1
```

Строка flashvars обязана начинаться с `lang`: это якорь, который отличает её от прочих `return "..."` на
странице. Из неё берутся `dsoAuthUser`, `dsoAuthToken`, `bb` и остальные параметры запуска.

Ветки шага 1:

- `Captcha incorrect`, `Captcha required`, `CAPTCHA` (HTTP 409 превращается в ` CAPCHA `): показать окно reCAPTCHA
  (`CaptchaWindow.xaml.cs`, WebView2, страница отдаётся по адресу самого сайта), повторить с `recaptcha`,
  до 3 раз.
- `Login failed` (HTTP 401 превращается в ` FAILED `): неверные логин или пароль.
- Ответ шага 3 начинается с `https://`: сервер ответил редиректом, клиент пишет «Maintenance?».
  Редиректы клиент не проходит (`AllowAutoRedirect = false`, вместо тела возвращается `Location`).

После входа (`Main.xaml.cs`, строки 517–565): `tsoArg = "tso://{flashvars}&baseUri={domain}"`, идентификатор
аккаунта это `dsoAuthUser`, настройки шифруются DPAPI, игра стартует как `client-starter.exe {tsoArg}&version=...`.
Токены дальше использует сам SWF.

### 3.2. Быстрый вход (`FastAuth`, строки 110–146)

Условие: включена настройка `tryFast`, сохранён `tsoArg`, регион не менялся.

```
POST {bb}authenticate      form: DSOAUTHUSER={dsoAuthUser}&DSOAUTHTOKEN={dsoAuthToken}
```

Тело содержит `ERROR`: сессия мертва, выполняется полный вход. Иначе игра запускается с сохранёнными
параметрами, без логина. Это единственная проверка живости сессии в эталоне.

### 3.3. HTTP-слой (`PostSubmitter.cs`)

- `User-Agent: Mozilla/5.0 (Windows; U; Windows NT 6.1; en-US) AppleWebKit/534.12 (KHTML, like Gecko) Chrome/9.0.570.0 Safari/534.12`
- POST: `Content-Type: application/x-www-form-urlencoded`, `Referer: http://game-cdn.thesettlersonline.net/prestaging/PS5724/SWMMO/debug/SWMMO.swf`.
  GET: `Referer` это домен случайного сервера из таблицы.
- Сетевые сбои повторяются до 20 раз с паузой 100–300 мс, таймаут 300 с.
- Проверка сертификата в клиенте отключена. В admin этого повторять нельзя: `TSO_SSL_VERIFY=true`.

### 3.4. Серверы (`Servers.cs`, строки 15–33)

`de` diesiedleronline.de, `us` thesettlersonline.net, `en` .com, `fr` .fr, `ru` .ru, `pl` .pl, `es2` .es,
`es` juego-thesettlersonline.com, `nl` .nl, `cz` .cz (путь логина `/cz/`, страницы `/cs/`), `pt` .com.br,
`it` .it, `el` .gr, `ro` .ro, `ts` tsotesting.com, `si` tso.sirris.su (community-сервер, логин `/api/user/login`).
Пути `main` и `play` у каждого региона свои, в admin они продублированы в `TsoAuthService::SERVERS`.

### 3.5. Что в клиенте легаси

Вход через Ubisoft удалён (коммиты `7fe3009 remove ubi auth`, `5d5ec46 cipsoft migrated auth`). Константа
`ubiServices` и ключ TOTP (`totpKey`, `OtpSharp`) остались в коде, но в `login.xaml.cs` не используются.

## 4. Оригинальная игра: что делает SWF после запуска

По дампу (`ServerState.cClientMessagesII`, `ServerState.cBigBrotherMessage`) и живому трафику:

1. `defines.CLIENT_AUTHRANDOM = Math.floor(Math.random() * (int.MAX_VALUE - 1))`: создаётся один раз на
   запущенный клиент и уходит в каждом вызове как `dsoAuthRandomClientID` (дамп, строки 523829, 463640, 464900).
2. `POST {bb}authenticate` с `DSOAUTHTOKEN`, `DSOAUTHUSER` (строки 463695–463702). Сбои повторяются до 5 раз.
3. `POST {bb}Z{время в мс}` с `zoneID`, `DSOAUTHTOKEN`, `DSOAUTHUSER` (строки 462669–462681). HTTP 202 значит
   очередь входа: повтор через 5 с. 403 `BigBrother.AuthFailed`, 404 `BigBrother.ServerFull`, 405 и 503
   `BigBrother.ServiceFailed`. Иначе тело это адрес игрового сервера, из него вырезается `:123443`.
4. AMF на `{сервер}/GameServer/amf`, `content-type: application/x-amf`. Порядок первых вызовов живой сессии:
   `CommandMessage` с `DSId=nil` (сервер выдаёт `DSId`), `GetFriends` (1014, `dGetFriendsVO.version`), вход в
   зону (`dZoneLoginVO`: `versionHash`, `operatingSystem`, `userAgent`; ответ типа 1002 с `dZoneVO`), дальше
   тик, рынок, гильдия, `dClientInitDataVO`.
5. Keep-alive: `defines.KEEP_ALIVE_URL = "/ping.php"`, интервал 30.
6. Ошибки сервера (`Enums.ERROR_CODES`, строки 70488–70503): 1001 `SERVER_ZONE_INIT_FAILED`, 1005
   `SERVER_NO_VALID_SESSION`, 1012 `NEWER_SESSION_DETECTED`, 1013 `SERVER_CLIENT_VERSION_MISMATCH`. На 1001, 1005
   и 1012 оригинальный клиент показывает окно и перезапускается. Перезапуск это новый `CLIENT_AUTHRANDOM` и
   новая сессия на load server.

Unified Load Server (CipSoft) в дампе отсутствует, известен по живой странице play (коммит `ef31746`):
flashvars содержат `uls=true`, `ls`, `territory`, `realm`, параметра `bb` может не быть.

## 5. Реализация в admin

### 5.1. Карта файлов (номера строк на дату среза)

| Файл в `app/` | Ответственность |
| --- | --- |
| `Services/TsoAuthService.php` | веб-вход: `ensureAuthenticated:543`, `login:115`, `performLogin:156`, `loginLegacy:288`, `verifySession:418`, `resetSession:94`, таблица `SERVERS:41` |
| `Services/Auth/TsoPlayPageParser.php` | разбор страницы play, вывод `bb_url` |
| `Services/Auth/UbisoftConnectAuthClient.php` | старый вход через Ubisoft Connect (запасной поток `oauth`) |
| `Support/Http/TsoCurlHelper.php` | Flash-заголовки, `isValidBbUrl:50`, `isUnifiedLoadServerUrl:36` |
| `Services/Amf/Transport/HttpTsoClient.php` | load server (`resolveLegacyServerUrl:390`, `resolveUnifiedServerUrl:290`), AMF (`sendCommand:521`, `dispatchCommand:554`), общая сессия в кэше |
| `Services/TsoAmfService.php` | сборка `dServerCall`, команды, `getZone:199` |
| `Services/Game/Session/GameSessionGuard.php` | единственное место, где решается, как вызов восстанавливает сессию |
| `Services/Game/Session/GameSessionRecovery.php` | примитивы: `renewGameIdentity`, `reauthenticate`, `enterHomeZone` |
| `Services/Game/Session/GameClientIdentity.php` | общий client id аккаунта (`tso:client_id:{id}`) |
| `Support/Security/CredentialRedactor.php` | вычистка паролей и токенов из логов |

### 5.2. Веб-вход

`ensureAuthenticated()`: флаг `tso:session_ok` свежий, значит ни одного сетевого запроса. Иначе
`verifySession()`. Только если сессия достоверно мертва, `login()`.

`login()`: лок `tso:login_lock:{id}`. Не взят за `session_lock_wait_seconds`: `SessionBusyException`, вход не
начинается. После взятия лока флаг проверяется повторно: если другой процесс уже вошёл, его сессия
переиспользуется.

`performLogin()`: кулдаун после капчи или 2FA (900 с), `resetSession()` (чистая cookie-банка), затем потоки
`legacy` и `oauth` в порядке, запомненном в `tso:auth_flow:{id}`. Поток `legacy` (CipSoft):

```
GET  {domain}{main}                    прогрев cookie (в эталоне этого шага нет)
POST {domain}{loginPath}  name, password      ожидается OKAY
POST {domain}{main}       start=1
GET  {domain}{play}                    -> TsoPlayPageParser
```

`TsoPlayPageParser`: `/return\s+"([^"]+)"/i` или `/thisProgram:\s+"([^"]+)"/i`, затем `parse_str`. `bb_url`
берётся из `bb`; если его нет, то из `ls` + `territory` + `realm` (ULS:
`{ls}/v1/territories/{territory}/realms/{realm}`), затем из `chatS` (`rNN-chat` превращается в `rNN-ls`), затем
из `realm` + `portal`. Итоговый адрес обязан пройти `isValidBbUrl` (HTTPS и домен из `game.allowed_bb_hosts`).

### 5.3. Проверка живости (`verifySession`)

- Обычный load server: `POST {bb}/authenticate`, как `FastAuth` эталона. HTTP 200 без `ERROR` значит жива;
  401 или 403 значит мертва.
- ULS: `POST {bb}/zones/0`, `Accept: application/json`. `invalid_token`, 401, 403 значит мертва; 200 или 202 с
  `state` `assigned` или `queued` значит жива.
- Сбой транспорта или любой другой ответ: исключение, вход НЕ выполняется. Неясная проверка не повод
  создавать новую сессию.

### 5.4. Load server

- Обычный: `/authenticate`, затем цикл `POST {bb}/Z{мс}` (`zoneID`, `DSOAUTHTOKEN`, `DSOAUTHUSER`). 200: адрес
  AMF. 202: очередь, повтор. 401, 403, 3xx или `ERROR`: `SessionExpiredException`. 503 или слова maintenance,
  wartung, обслуживан: `GameServerMaintenanceException`.
- ULS: `POST {bb}/zones/{zoneId}`, ответ JSON: `state` (`assigned`, `queued`), `url`, `code` (`invalid_token`,
  `maintenance`, `realm_unavailable`), `retryAfter`, `queuePosition`, `queueLength`.
- Попыток: 20 в консоли, 6 в веб-запросе (`game.load_server_max_retries`). Два подряд сбоя 0 или 5xx:
  остановка без релогина.

### 5.5. AMF-канал и идентичность

- Оболочка: `RemotingMessage` (`destination` SMC, `operation` ExecuteServerCall, `source`
  `com.bluebyte.game.servlet.EventHandler`, заголовки `DSId` и `DSEndpoint: SMC-Endpoint`) внутри AMF0-конверта.
  Рынок: TRADE / `GetAvailableOffers`. Друзья: PLAYER / `GetFriends`.
- `dServerCall`: `dsoAuthToken`, `dsoAuthUser`, `zoneID`, `type`, `dsoAuthRandomClientID`, `data`.
- `DSId` стартует как `nil`, настоящий выдаёт сервер в ответе; он читается из ответа и кладётся в общий кэш.
- Запись сессии (`url`, `ds_id`, `auth_token`) общая для всех процессов и привязана к токену: релогин делает
  её недействительной сам. TTL скользящий.
- Домашняя зона: команда 1002 с `dZoneLoginVO` (`game.zone_version_hash`). Чужая зона: 1001.
- В полёте не больше одной AMF-команды на аккаунт: лок `tso:amf_lock:{id}`.

### 5.6. Восстановление (`GameSessionGuard::run`)

| Сигнал | Действие | Релогин |
| --- | --- | --- |
| `SessionBusyException` | подождать `session_busy_retry_delay`, повторить | никогда |
| `SessionExpiredException` (load server отверг токен) | один принудительный вход на вызов, затем вход в зону | да, один |
| 1012 | перехват сессии как свежий клиент: новый client id (CAS), сброс общей AMF-сессии, подтверждённый вход в зону; токен сохраняется | только если 1012 остался |
| 1005 | один принудительный вход, пауза 2 с | да, один |
| 1001 | пауза и подтверждение домашней зоны (`enterHomeZone`); если 1001 держится в `enterHomeZone`, перехват сессии (`takeOver`) | только если 1001 остался после перехвата |
| таймаут, 500, 502 | ошибка наверх | никогда |

Вложенные вызовы guard для того же аккаунта исполняются как есть: бюджет восстановления принадлежит внешнему.
Команда с неизвестным исходом (отправлена, ответа нет) повторно не отправляется.

### 5.7. Ключи кэша

| Ключ | TTL | Смысл |
| --- | --- | --- |
| `tso:session_ok:{id}` | 300 с | веб-сессия недавно проверена |
| `tso:session_invalidated:{id}` | 300 с | сессия сброшена явно, проверку пропустить |
| `tso:auth_flow:{id}` | 30 дней | какой поток входа сработал последним |
| `account_login_cooldown:{id}` | 900 с | капча или 2FA, автоматический вход запрещён |
| `tso:login_lock:{id}`, `tso:amf_lock:{id}` | `session_lock_ttl_seconds` | мьютексы входа и AMF |
| `tso:amf_gen:{id}` | 1 день | поколение общей игровой сессии |
| `tso:amf_session:{id}:{gen}:{zone}`, `tso:amf_dsid:{id}:{gen}` | `session_ttl_seconds`, скользящий | адрес AMF и `DSId` |
| `tso:client_id:{id}` | 30 дней | `dsoAuthRandomClientID` |

Кэш обязан быть общим для веба, воркера и планировщика (Redis). На `file` и `array` каждый процесс создаёт
свою сессию и получает 1012; `TsoServiceProvider` об этом предупреждает в логе.

### 5.8. Конфигурация (`config/game.php`)

`ssl_verify`, `http_timeout` (30), `allowed_bb_hosts`, `session_ttl_seconds` (1800), `session_lock_wait_seconds`
(20), `session_lock_ttl_seconds` (`http_timeout * 4 + 10`), `home_zone_cache_ttl_seconds` (600),
`tasks.relogin_errors` [1005], `tasks.transport_retry_errors` [1012], `tasks.zone_init_errors` [1001],
`tasks.max_action_attempts` (3), `friends_version`, `zone_version_hash`. Два последних значения меняются с
патчами игры и берутся только из живого трафика.

### 5.9. Исключения

| Класс | Значение | Реакция |
| --- | --- | --- |
| `AuthChallengeException` | капча, 2FA или кулдаун после них | нужен человек, джобы падают сразу |
| `SessionExpiredException` | load server отверг сохранённый токен | один принудительный вход |
| `SessionBusyException` | мьютекс аккаунта занят | ждать, не входить |
| `GameServerErrorException` | код ошибки игры в `getCode()` | по таблице 5.6 |
| `GameServerMaintenanceException` | профилактика или очередь | не входить, повторить позже |

`UnrecoverableAuthError::isUnrecoverable()` решает по типу исключения, не по тексту.

### 5.10. Ручной ввод сессии

`PUT /api/accounts/{account}/session` (`AccountService::updateSession:159`): оператор вставляет `dsoAuthToken`,
`dsoAuthUser` и `bb_url` из браузера. Это штатный обход капчи и 2FA: admin их не решает и не должен
(`docs/spec/session-reuse/research.md`, раздел 11).

## 6. Инварианты

| № | Правило | Источник |
| --- | --- | --- |
| A1 | Один аккаунт, одна игровая сессия на все процессы | INV-1 |
| A2 | Полный вход только при достоверно мёртвой сессии | INV-2 |
| A3 | Прикладной код вызывает только `ensureAuthenticated()` | INV-3 |
| A4 | Сбой транспорта не равен истёкшей сессии: таймаут, 500, 502 не ведут к входу | INV-4 |
| A5 | Токены, пароли, cookie и HTML страницы play не пишутся на диск и в логи | INV-5 |
| A6 | Мьютекс не взят: команда и вход не выполняются, `SessionBusyException` | FR-008, INV-004 |
| A7 | Не больше одного принудительного входа на вызов, решение в одном слое | FR-009 |
| A8 | 1012 определяется по разобранному ответу, а не поиском цифр в байтах | FR-009 |
| A9 | Строки `User-Agent` и `Referer` Flash-запросов совпадают с эталоном байт в байт | контракт T3 |
| A10 | `bb_url` из ответа игры проверяется по списку доменов до любого запроса | `isValidBbUrl` |
| A11 | Успешный вход не доказывает готовность острова: перед изменениями нужна подтверждённая зона | session-readiness |
| A12 | Команда с неизвестным исходом не переотправляется; AMF-редирект не проходится | `dispatchCommand` |
| A13 | Капча и 2FA не решаются автоматически, реакция только кулдаун и ручная сессия | research.md, раздел 11 |
| A14 | В автотестах нет живых запросов | constitution §7 |

## 7. admin и эталон: расхождения

| Тема | tso_client | admin | Оценка |
| --- | --- | --- | --- |
| Якорь flashvars | строка начинается с `lang` | первый `return "..."` на странице | риск: может совпасть чужой `return` |
| Порядок входа | сразу POST логина | сначала GET главной | намеренно, прогрев cookie |
| Заголовки веб-входа | Chrome/9 и Referer SWF | Chrome/124, `Accept-Language: ru-RU` | намеренно; для Flash-запросов заголовки эталонные |
| Редиректы на сайте | не проходит, считает профилактикой | проходит до 10 | отличается признак профилактики |
| Пробелы в логине и пароле | обрезает | поток `legacy` не обрезает | мелкое расхождение |
| Капча | окно reCAPTCHA, параметр `recaptcha` | кулдаун 900 с, ручная сессия | намеренно |
| Ник по умолчанию | логин | `Unknown` | косметика |
| Сервер `si` | есть | нет в `SERVERS` и `allowed_bb_hosts` | не поддержан |
| Первый AMF-вызов | `CommandMessage` (ping), затем `GetFriends` | сразу нужная команда с `DSId=nil` | работает, но это отступление |
| Keep-alive | `/ping.php` | нет, скользящий TTL | не подтверждено, нужен ли |
| Проверка сертификата | отключена | включена | admin строже, так и оставить |
| ULS | в лаунчере нет (делает SWF) | есть | в admin опережает эталон |

## 8. Расхождения документации и кода

1. Контракт V1: «`verifySession` не бросает». Код бросает при неясной проверке (правило A4).
2. Контракт V2: «не трогает cookie-файл». Код обновляет cookie-банку.
3. Контракт E3, R1–R2: повтор в `TsoAmfService::sendServerCall`. В коде повтора там нет, решает `GameSessionGuard`.
4. FR-009: «client id не сбрасывается». После A/B-проверки 2026-10-24 при 1012 client id обновляется (CAS).
   Комментарии в `TsoAmfService` ещё описывают старое поведение.
5. `README.md`: `TSO_SESSION_TTL` 300. В `config/game.php` по умолчанию 1800.
6. `research.md`: `bb_url` под `SafeEncrypted`. В `Account::$casts` шифруются `password`, `dso_auth_user`,
   `dso_auth_token`; `bb_url` хранится открыто.
7. Политика восстановления реализована трижды: `GameSessionGuard`, `AccountSyncFetcher`, `MarketOfferFetcher`.
8. `Account::$hidden` не содержит `dso_auth_token`; наружу он не уходит только благодаря `AccountResource`.

Эти пункты не исправлялись: решение за владельцем.

## 9. Порядок работы при изменении авторизации

1. `git status --short`: слой авторизации часто в работе у владельца, чужие правки не перезаписывать.
2. Прочитать затронутый файл целиком и этот документ. Спеки из раздела 1 читать по указанию владельца.
3. Найти, как то же делает эталон (раздел 3), и доказательство в трафике или дампе
   (навык `tso-game-ref`). Нет доказательства: остановиться и спросить.
4. Проверить изменение по инвариантам A1–A14. Любое новое место, где возможен вход, это нарушение A3 и A7.
5. Тесты только на подставном транспорте: `tests/Fixtures/AuthTransport/router.php`,
   `tests/Unit/Services/Auth/`, `tests/Feature/SessionReuseTest.php`, `SessionLockTest.php`,
   `RetryPolicyTest.php`, `GameSessionRecoveryTest.php`, `TsoSessionIsolationTest.php`.
6. Живую проверку делает владелец. Агент не запускает вход, синхронизацию и задачи на реальных аккаунтах.
7. В отчёте: что изменено, какие инварианты затронуты, что проверено и чем, что требует живой проверки.

## 10. Открытые вопросы к владельцу

1. Что сейчас отдаёт живая страница play: `bb=...` или только `uls`, `ls`, `territory`, `realm`? От этого зависит,
   какая ветка основная.
2. Проверка живости на ULS через `POST {bb}/zones/0`: создаёт ли она новую игровую сессию? Если да, проверка
   сама может вызывать 1012.
3. Нужен ли якорь `lang` в разборе страницы play, как в эталоне?
4. Обновлять ли контракт `docs/spec/session-reuse/contracts/auth-session.md` под текущий код (раздел 8, пункты 1–4)?
5. Сводить ли три реализации восстановления к одному `GameSessionGuard`?
6. Нужен ли community-сервер `si`?
7. Нужны ли ping-вызов перед первой командой и keep-alive, как у оригинального клиента?
8. В отслеживаемых `docs/references/amf/*_request.*` лежит реальный (старый) `dsoAuthToken`. Оставить, вычистить?

## 11. Находки 2026-12-05 (логи `storage/logs`, дамп клиента, захват AMF)

Источники: `storage/logs/laravel-2026-10-25 … 2026-12-01.log` (только строки `local.*`), `docs/references/client_scripts.txt`, `docs/references/amf/`, `tso_client` (`upstream/master` на 2026-12-04). Код и спеки в этот день не менялись, игровые серверы не опрашивались.

### 11.1 Что отдаёт живая play-страница

- До 2026-11-24 во flashvars был `bb=`. 2026-11-24 он пропал: коммит `f6ea556` стал выводить `bb_url` из `chatS`.
- 2026-11-25 с 16:52 до 19:24 проба `POST {bb}/authenticate` 356 раз вернула HTTP 522. В 21:26 вышел коммит `ef31746` с поддержкой ULS.
- С 2026-11-25 аккаунты RU, UK (`thesettlersonline.com`, territory `uk`), CZ, FR, IT, NL, RO ходят через `https://login.thesettlersonline.com/v1/territories/{territory}/realms/{realm}`. Ответ `POST …/zones/{zoneId}`: `{"url":"https://rNN-gsNNN.<host>/GameServer/amf","state":"assigned"}`.
- DE (`r11-ls`/`r12-ls.diesiedleronline.de`), PL и ES 2026-11-25 и 2026-11-28 работали через старый BigBrother: `/authenticate`, затем `/Z{ms}` вернул `https://r12-gs002.diesiedleronline.de:443/GameServer/amf`. Свежая play-страница этих регионов после 2026-11-28 не наблюдалась.
- Вывод: нужны обе ветки (`bb`/`chatS` и `ls`+`territory`+`realm`). После 2026-12-01 живых записей в логах нет.

### 11.2 Проба живости для ULS

- В лаунчере `tso_client` кода ULS нет (`git grep` по `upstream/master`: `territor`, `login.thesettlersonline`, `uls=`, `/zones/` дают ноль совпадений). `FastAuth` (`client/login.xaml.cs:110–146`) умеет только `POST {bb}authenticate` и маркер `ERROR`. Эталона пробы для ULS в клиенте нет.
- Логи 2026-11-25: 127 команд ушли по уже открытой игровой сессии сразу после пробы `POST …/zones/0`, ни одна не получила 1012. Проба не вытеснила сессию ни разу.
- `…/zones/0` и `…/zones/{dsoAuthUser}` назначают разные игровые серверы (2026-11-28: `gs002` против `gs001`). URL из пробы нельзя брать как AMF-endpoint. Команды домашней зоны должны идти с `zoneId = dso_auth_user`; незакоммиченная правка владельца в `TsoAmfService::sendServerCall` делает именно это.
- 2026-11-28: 7 ошибок 1012 и 38 ошибок 1001 на 66 команд. Для сравнения 2026-10-30: 9 ошибок 1012 на 2187 команд, 1001 нет.

### 11.3 DSId и пинг Flex-канала

- Сервер выдаёт `DSId` только в ответ на `CommandMessage` (operation 5, заголовки `DSMessagingVersion: "1"` и `DSId: "nil"`): `call01_response.bin`. В ответах на `RemotingMessage` (`call02…call08_response.bin`) строки `DSId` нет.
- В логах за все 14 дней нет ни одной строки `Game server assigned DSId`, и все команды ушли с `DSId nil` (2187 из 2187 за 2026-10-30, 66 из 66 за 2026-11-28). То есть admin ни разу не получал настоящий `DSId`.
- Оригинал: `NetConnectionChannel.internalConnect` (дамп, строки 419948–419974) шлёт пинг только при `defines.CLIENT_ZONEID == 0`, то есть один раз на запуск; `DSId` дальше общий для всех каналов. В захвате `call02` и `call03` несут `DSId` из ответа `call01` и `DSEndpoint: SMC-Endpoint`.
- Точные байты пинга: `docs/references/amf/call01_request.body.bin` (272 байта). В дампе запросов байты ≥ 0x80 заменены на 0x00: настоящая длина тела `00 00 00 FE`, traits `0A 81 23`. Порядок полей: `messageRefType`, `operation`, `correlationId`, `body`, `clientId`, `destination`, `headers`, `messageId`, `timestamp`, `timeToLive`; `body` это пустой динамический объект `0A 0B 01 01`.
- `Amf3Encoder` кодирует пустой `stdClass` как `0A 03 01`, а ассоциативный массив как динамический объект. Для побайтного совпадения с захватом нужна отдельная ветка под пустой динамический объект.
- Незакоммиченный тест владельца `test_dispatch_command_reuses_shared_dsid_across_zones_and_client_instances` и маршрут `/amf-dsid/` в `tests/Fixtures/AuthTransport/router.php` исходят из того, что `DSId` приходит в ответе на `RemotingMessage`. Захват и логи этого не подтверждают.
- Keep-alive: `cConnectionManager.SendKeepAlivePing` (строки 467523–467550) делает GET на относительный `/ping.php` раз в 30 минут (`KEEP_ALIVE_INTERVAL * 60 * 1000`), только при `definesMaster.MASTER_VERSION`, ошибки игнорирует. В `tso_client` упоминаний `ping.php` нет.

### 11.4 Якорь `lang`

- Клиент: `client/login.xaml.cs:277`, шаблон `(old_auth ? "thisProgram:" : "return") + " \"(?<tso>lang.*)\""`, `old_auth = html.Contains("thisProgram")`.
- В `TsoPlayPageParser::parse` якоря нет. Все фикстуры `TsoPlayPageParserTest` начинаются с `dsoAuthToken=`, поэтому при обязательном якоре они перестанут разбираться.

### 11.5 Три реализации восстановления сессии расходятся в закреплённом тестами поведении

| | `GameSessionGuard` | `AccountSyncFetcher` | `MarketOfferFetcher` |
| --- | --- | --- | --- |
| Попыток | `game.tasks.max_action_attempts` (3) | 6, не зависит от конфига | 3 |
| После перехвата по 1012 | `renewGameIdentity` + `enterHomeZone` | только `renewGameIdentity`, подтверждение следующим чтением зоны | `renewGameIdentity` + `enterHomeZone` |
| 1012 после перехвата и логина | сразу исключение | ждёт по 3 с до конца попыток, затем `AccountSyncException` 409 | ждёт по 3 с |
| Прочие исключения | не повторяет | повторяет через 3 с | повторяет через 3 с |
| Итоговые ошибки | `GameServerErrorException` | `AccountSyncException` 409/401/502 | `RuntimeException` |

Тесты, которые это закрепляют: `GameSessionRecoveryTest` (6 чтений зоны при стойком 1012, ровно 2 `invalidateSession`, 6 попыток при `SessionBusyException`), `MarketSyncTest` (3 чтения и 2 паузы при неподтверждённом ответе). Перевод обоих синхронизаторов на `GameSessionGuard::run()` меняет эти числа, то есть требует решения владельца о целевом поведении и живой проверки.

### 11.6 Не сделано

- Якорь `lang` в парсере и тесты к нему.
- Пинг Flex-канала перед первой командой, фикстура из `call01_response.bin`, тесты.
- Вычистка `dsoAuthToken` из `docs/references/amf/` и `docs/spec/buff-production-queue/references/`. Поиск по шаблону «32 hex-символа» нашёл в `*_request.strings.txt` только `zone_version_hash`; токен имеет другой формат, искать его надо по позиции после имён полей `dServerCall`.
- Приведение `docs/spec/session-reuse/contracts/auth-session.md` к коду.
- Адаптеры для Gemini CLI, Claude Code и Cursor (`GEMINI.md` или `.gemini/settings.json`, `.claude/skills`, `.cursor/skills`).
- Коммит и push. В рабочем дереве по-прежнему 37 файлов владельца и 4 записи агентной документации.
