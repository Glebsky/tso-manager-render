---
name: tso-game-auth
description: "Вход игровых аккаунтов на серверы The Settlers Online и игровая сессия в TSO Manager Admin: веб-логин портала, страница play, bb_url и load server, DSId, client id, восстановление после ошибок 1005 / 1012 / 1001, капча и 2FA. Используй при любой правке или разборе TsoAuthService, app/Services/Auth, HttpTsoClient, TsoAmfService (сессия), app/Services/Game/Session, TsoCurlHelper, а также когда в логах SessionExpired, SessionBusy, NEWER_SESSION_DETECTED, login cooldown (авторизация, логин, сессия, relogin, dsoAuthToken)."
---

# Вход в игру и игровая сессия

Правила проекта стоят в `AGENTS.md` (4.1–4.3). Полное описание: `docs/agents/game-auth.md`. Этот навык задаёт
порядок работы.

## Что прочитать

| Когда | Файл |
| --- | --- |
| Всегда | `docs/agents/game-auth.md`, разделы 2, 5, 6 |
| Меняется веб-вход или разбор страницы play | раздел 3 там же и `C:/OSPanel/home/tso_client/client/login.xaml.cs` |
| Меняется load server или AMF-канал | раздел 4 там же, навык `tso-game-ref` |
| Владелец просит работать по спеке | `docs/spec/session-reuse/`, `docs/spec/scheduler-reliability/requirements.md` |

## Порядок работы

1. **Состояние.** `git status --short`. Файлы входа часто в работе у владельца: чужие правки не трогать.
2. **Слой.** Определи, какой из трёх слоёв затронут: веб-сессия портала, load server, игровая сессия. Правка
   не должна переносить ответственность между слоями: `TsoAuthService` отвечает за веб-сессию,
   `HttpTsoClient` за транспорт, решение о восстановлении принимает `GameSessionGuard`.
3. **Эталон.** Найди, как то же делает `tso_client` и оригинальный клиент игры. Адрес, поле формы, заголовок,
   маркер ответа берутся оттуда или из живого трафика, а не подбираются.
4. **Инварианты.** Пройди таблицу A1–A14. Быстрая самопроверка:
   - появилось ли новое место, где возможен вход? Допустимо только `ensureAuthenticated()` и
     `GameSessionRecovery::reauthenticate()` из `GameSessionGuard`;
   - может ли таймаут, 500 или 502 привести к входу? Не должен;
   - может ли вход или команда пойти без мьютекса аккаунта? Не должны;
   - может ли одна и та же игровая команда уйти дважды после неясного ответа? Не должна;
   - попадает ли токен, пароль, cookie или HTML в лог, исключение, фикстуру? Не должны;
   - изменились ли строки `User-Agent`, `Referer` Flash-запросов? Не должны.
5. **Тесты.** Только подставной транспорт: `tests/Fixtures/AuthTransport/router.php`. Проверь ветки: успех,
   мёртвая сессия, неясный ответ, занятый мьютекс, капча, профилактика. Запусти:
   ```
   php artisan test --compact --filter=SessionReuseTest
   php artisan test --compact --filter=SessionLockTest
   php artisan test --compact --filter=RetryPolicyTest
   php artisan test --compact --filter=GameSessionRecoveryTest
   php artisan test --compact tests/Unit/Services/Auth
   ```
6. **Документ.** Если поведение изменилось, обнови `docs/agents/game-auth.md` в той же задаче: раздел 5, а
   при необходимости разделы 7 и 8.
7. **Отчёт.** Что изменено, какие инварианты затронуты, чем проверено. Отдельно список живой проверки для
   владельца: аккаунт, действие, ожидаемые строки лога `[TsoAuth]`, `[TsoAmf]`, `[GameSession]`.

## Чего не делать

- Не запускать вход, синхронизацию, задачи и любые запросы к игре на реальных аккаунтах: проверяет владелец.
- Не добавлять решатель капчи, TOTP, новые HTTP-клиенты, миграции под сессию: это отклонено в
  `docs/spec/session-reuse/research.md`, раздел 11. Обход капчи это ручной ввод сессии оператором.
- Не определять ошибку игры поиском цифр в ответе: только по разобранному коду (`GameResponseValidator`).
- Не сбрасывать client id «на всякий случай»: он меняется только при 1012 через `GameClientIdentity::renew`
  и при смене учётных данных.
- Не отключать проверку сертификата, даже если так сделано в эталонном клиенте.

## Как читать сигналы

| В логе или исключении | Что это | Что делает код |
| --- | --- | --- |
| 1012 `NEWER_SESSION_DETECTED` | нашу игровую сессию вытеснила другая | перехват: новый client id, новая сессия, вход в зону |
| 1005 `SERVER_NO_VALID_SESSION` | токен больше не действует | один принудительный вход |
| 1001 `SERVER_ZONE_INIT_FAILED` | сервер поднимает остров | повтор с паузой |
| `SessionExpiredException` | load server отверг токен | один принудительный вход |
| `SessionBusyException` | с аккаунтом работает другой процесс | ждать, не входить |
| `AuthChallengeException` | капча, 2FA или кулдаун | нужен человек |
| `GameServerMaintenanceException` | профилактика или очередь входа | повторить позже |
