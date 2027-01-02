# ADR-0006 — Agent glossary, ADR path override and pinned agent skills

- **Дата:** 2027-01-01
- **Статус:** принято
- **Контекст:** `AssumptionLog.md` (запись 2027-01-01), обзор `fabricioctelles/skills` и `mattpocock/skills`

## Контекст

Обновлённые скилы `mattpocock/skills` (`domain-modeling`, `diagnosing-bugs`, `grilling`, `grill-me`, а также новые `writing-for-agents`, `research`) ожидают доменный словарь `GLOSSARY.md` и ADR в `docs/adr/`. Проект уже держит ADR в `/ADR/` и исходное описание домена в `artifacts/domain-model-taskflow-ru.md`; без явного override агенты получили бы два конкурирующих соглашения о путях.

Владелец 2027-01-01 утвердил: принять `GLOSSARY.md` в корне, оставить ADR в `/ADR/`, ставить скилы только pinned copy и фиксировать решения/оценки в репозитории.

## Решение

1. **Глоссарий:** канонический агентский словарь — `GLOSSARY.md` в корне репозитория (формат из `domain-modeling/GLOSSARY-FORMAT.md`); исходный продуктовый материал остаётся в `artifacts/domain-model-taskflow-ru.md`. Термины с неоднозначностью фиксируются в `GLOSSARY.md` сразу при разрешении; ADR хранит только решения с trade-off, словарь — определения.
2. **ADR:** все архитектурные решения живут в `/ADR/` с нумерацией `000N-slug.md` (не `docs/adr/`). В локальных копиях `domain-modeling/SKILL.md` и `domain-modeling/ADR-FORMAT.md` прописан явный override на `/ADR/`.
3. **Установка скилов:** `writing-for-agents` и `research` установлены из `mattpocock/skills` на pinned commit `558baad362af1352fb24c7998d758ba15ed8d581`; `domain-modeling`, `grilling`, `grill-me`, `diagnosing-bugs` обновлены до того же SHA. Установка — copy, без автообновляемых plugin-каналов; обновление версии — отдельное ревью с новым SHA и записью в AssumptionLog.
4. **Заимствованные практики (без установки):** двухосевое ревью `code-review` (Standards → `php-senior-reviewer`, Spec → `tech-lead-reviewer`) и формат `pr` (Evidence + Merge Danger) встроены в `CLAUDE.md` §6.1/§12.4 как ручная транскрипция, не установленные скилы (ролевой конфликт с существующей линейкой ревьюеров и собственным PR-процессом); при обновлении pinned SHA или смене формата upstream синхронизировать вручную. `agent-plugin-eval` отложен до появления plugin-shaped цели (time-boxed trial); остальные кандидаты — по записи в AssumptionLog.
5. **Исходящие заметки `research`:** если скил создаёт файл с исследованием, он кладётся в `docs/research/` (по соглашению репозитория; каталог создаётся лениво).

## Последствия

- Единый словарь и один путь ADR для всех агентов; локальные копии skills имеют минимальные path-override правки, задокументированные здесь.
- Скилы не обновляются автоматически; дрейф версий контролируется вручную при ревью.
- Rollback: удалить установленные каталоги скилов и вернуть прежние копии из бэкапа; откатить `GLOSSARY.md`/этот ADR/правки `CLAUDE.md` коммитом.

## Что заставит пересмотреть

1. Появление второго bounded context — понадобится `GLOSSARY-MAP.md` и пересмотр структуры глоссариев.
2. Автоматическое обновление скилов или plugin-канал — пересмотреть правило pinned copy.
3. Расхождение `GLOSSARY.md` с `artifacts/domain-model-taskflow-ru.md` — пересмотреть владение источником истины.
