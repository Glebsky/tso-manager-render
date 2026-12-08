---
name: tso-game-ref
description: "Поиск по справочникам игры The Settlers Online в docs/references без чтения файлов на 5-21 МБ: классы, методы, константы, коды команд и ошибок в декомпилированном клиенте (ActionScript 3), названия зданий, ресурсов, бафов в игровых переводах. Используй, когда нужно подтвердить код команды, поле VO, код ошибки сервера, поведение оригинального клиента или найти внутреннее имя и перевод игровой сущности (client_scripts.txt, AS3, COMMAND, ERROR_CODES, loca, справочник)."
---

# Справочники игры

Угадывать имена и коды нельзя: ошибка проявится только на живом аккаунте. Обзор источников и их вес:
`docs/agents/references.md`.

## Порядок работы

1. Сначала посмотри, как нужное действие уже сделано в `app/Services/` (`TsoAmfService`, обработчики задач):
   рабочий пример надёжнее справочника.
2. Найди класс и его члены:
   ```
   node .agents/skills/tso-game-ref/scripts/find-as3.cjs class cBuff
   node .agents/skills/tso-game-ref/scripts/find-as3.cjs members cGeneralInterface Send
   ```
3. Прочитай исходник метода:
   ```
   node .agents/skills/tso-game-ref/scripts/find-as3.cjs show cGeneralInterface SendServerAction
   ```
4. Не знаешь, где объявлено или где вызывается:
   ```
   node .agents/skills/tso-game-ref/scripts/find-as3.cjs def SendServerAction
   node .agents/skills/tso-game-ref/scripts/find-as3.cjs grep "APPLY_BUFF" --max 20
   node .agents/skills/tso-game-ref/scripts/find-as3.cjs grep "GetAmount" --in cBuff
   ```
5. Название или внутреннее имя сущности:
   ```
   node .agents/skills/tso-game-ref/scripts/find-loca.cjs "Медный рудник"
   node .agents/skills/tso-game-ref/scripts/find-loca.cjs mine --section BUI
   node .agents/skills/tso-game-ref/scripts/find-loca.cjs --get BUI BronzeMine
   ```
6. Сверь находку с живым трафиком (`docs/references/amf/`), если речь о формате запроса или ответа. Дамп
   старше живой игры.
7. В коде или спеке оставь ссылку на источник: `client_scripts.txt:<строка>` или имя файла дампа.

## Что помнить

- Имена аргументов и локальных переменных в дампе потеряны (`_arg_1`, `_local_2`). Имена классов, методов и
  полей настоящие.
- Члены родительского класса в списке не показаны: смотри `extends` в первой строке вывода.
- В дампе нет того, что появилось в игре позже: `dZoneLoginVO`, вход в зону командой 1002, Unified Load Server.
- Группы переводов: `BUI` здания, `RES` ресурсы, `SPE` специалисты, `LAB` подписи интерфейса. Ключи не
  чувствительны к регистру.
- Подсказки в выводе скриптов про `game.def(...)` и юзерскрипты относятся к клиенту, для admin не нужны.

## Скрипты

| Файл | Назначение |
| --- | --- |
| `scripts/find-as3.cjs` | `class`, `members`, `show`, `def`, `grep`; опции `--max N`, `--all`, `--in Класс`, `--case`, `--help` |
| `scripts/find-loca.cjs` | `<запрос>`, `--get ГРУППА Ключ`, `--sections`; опции `--section`, `--exact`, `--text`, `--id`, `--limit`, `--json`, `--help` |

Код выхода 1, если ничего не найдено. Скрипты перенесены из `tso_client` с заменой путей на
`docs/references/`; данные читаются из `docs/references/client_scripts.txt` и `docs/references/xml/loca/`.
