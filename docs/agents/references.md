# Справочники игры: что лежит в `docs/references` и как искать

Срез: 2026-12-05. Полный обзор каталога: `docs/references/README.md`. Здесь то, что нужно агенту: какой
источник чему верить и какими командами пользоваться. Целиком эти файлы не читать (62 МБ).

## 1. Источники и их вес

| Источник | Путь | Чему верить | Ограничение |
| --- | --- | --- | --- |
| Живой AMF-трафик | `amf/` | формат запросов и ответов, порядок вызовов | 8 пар одной сессии 2026-08-28 и ответ на команду 91 |
| Эталонный клиент | `C:/OSPanel/home/tso_client` (вне репозитория) | вход на сайт, быстрый вход, параметры запуска | лаунчер знает только веб-часть, остальное делает SWF |
| Декомпилированный клиент | `client_scripts.txt` (21 МБ, ActionScript 3) | имена классов, методов, констант, кодов команд и ошибок, поведение клиента | снимок старше живой игры; имена аргументов потеряны |
| XML игры | `xml/` (219 файлов), копии в корне | здания, бафы, ресурсы, рецепты, задания, магазин | снимок; живые значения могут отличаться |
| Игровые переводы | `xml/loca/localization_oasis.xml` (ru), `localization_oasis_en.xml` (en) | названия сущностей | снимок |
| Юзерскрипты клиента | `userscripts/` | как рабочие скрипты вызывают игру: коды команд, поля, порядок | код чужой, написан под клиент, не под сервер |

Если источники расходятся, прав живой трафик. Дамп отвечает на вопрос «как назывался и как вёл себя клиент»,
а не «что сейчас принимает сервер». Пример: в дампе нет `dZoneLoginVO` и входа в зону командой 1002, а в
трафике они есть.

## 2. Декомпилированный клиент

```
node .agents/skills/tso-game-ref/scripts/find-as3.cjs class cBigBrotherMessage
node .agents/skills/tso-game-ref/scripts/find-as3.cjs members cClientMessagesII Send
node .agents/skills/tso-game-ref/scripts/find-as3.cjs show cClientMessagesII InitializeServerCommunication
node .agents/skills/tso-game-ref/scripts/find-as3.cjs def SendServerAction
node .agents/skills/tso-game-ref/scripts/find-as3.cjs grep "NEWER_SESSION_DETECTED" --max 20
```

Полезные точки входа:

| Что нужно | Класс в дампе |
| --- | --- |
| Коды команд | `Enums.COMMAND` |
| Коды ошибок сервера | `Enums.ERROR_CODES` |
| Вход, отправка команд, реакция на ошибки | `ServerState.cClientMessagesII` |
| Load server, очередь входа | `ServerState.cBigBrotherMessage` |
| Константы клиента (`CLIENT_AUTHRANDOM`, keep-alive) | `defines` |
| Оболочка вызова | `Communication.VO.dServerCall`, `dServerAction`, `dUniqueID` |
| Интерфейс игры, действия игрока | `Interface.cGeneralInterface` |
| Здание, баф, специалист | `GO.cBuilding`, `BuffSystem.cBuff`, `Specialists.cSpecialist` |

Ссылки на строки дампа в коде и документах пишутся как `client_scripts.txt:69425`: так их легко проверить.

## 3. AMF-трафик

```
python docs/references/amf/decode.py docs/references/amf/call01_response.bin
python docs/references/amf/decode.py docs/references/amf/call03_response.b64 --schema
```

- `callNN_response.bin` это ответы байт в байт: годятся как тестовые фикстуры.
- `callNN_request.body.bin` восстановлены с потерями: только для чтения строк, не как фикстуры.
- `call03_response.schema.json` это структура `dZoneVO` (снимок зоны).
- В запросах лежит реальный токен сессии оператора. Не копируй его в код, тесты, логи и документы.
- Как снять новый дамп без потерь и на чём уже спотыкались: `docs/references/amf/README.md`.

Пути в разобранном ответе: `body.data.errorCode`, `body.type`, `body.data.data`.

## 4. Данные игры и переводы

```
node .agents/skills/tso-game-ref/scripts/find-loca.cjs "Переплётчик"
node .agents/skills/tso-game-ref/scripts/find-loca.cjs mine --section BUI
node .agents/skills/tso-game-ref/scripts/find-loca.cjs --get BUI BronzeMine
git grep -n "BronzeMine" -- docs/references/xml/gfx
```

- Реестр XML с описанием каждого файла: `docs/references/xml/README.md` (61 КБ, искать по нему, не читать).
- Номера зданий (уходят в команду постройки): атрибут `id` в определениях зданий. Пары «руда, шахта»:
  атрибут `restrictPlacingToDeposit`. Процедура сверки: `docs/spec/build-mine/data-sources.md`.
- Рецепты и производители: `docs/spec/production-recipe-sources/` и команда `tso:import-production-catalog`.
- Словари `lang/*/game.php` собирает `tso:lang:import`; руками их не править.
- В корне `docs/references/` остались старые копии XML (`globals.xml`, `icons.xml` и другие) ради старых
  тестов. Таблица соответствия новым файлам: `docs/references/README.md`, раздел 5.

## 5. Юзерскрипты

`docs/references/userscripts/user_*.js`: рабочие скрипты клиента (шахты, бафы, специалисты, торговля). Полезны
как пример того, какие команды и с какими данными отправляет живой клиент. Искать точечно:

```
git grep -n "SendServerAction" -- docs/references/userscripts
```

Скрипт шлёт команду изнутри запущенной игры, а admin собирает запрос сам: поля оболочки (`dServerCall`,
заголовки, `zoneID`) из скрипта не видны и берутся из трафика.

## 6. Правила пользования

1. Сначала рабочий пример в коде admin, затем трафик, затем эталонный клиент, затем дамп.
2. Каждый новый код команды, поле или адрес сопровождается ссылкой на источник в комментарии или в спеке.
3. Не нашёл подтверждения: не подбирай, скажи владельцу и предложи, какой дамп снять.
4. Справочник это снимок. Значения, которые меняются с патчами (`friends_version`, `zone_version_hash`),
   берутся только из свежего трафика.
