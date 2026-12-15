# fwd-37 — Dependabot grouped security-only

## Контекст

Три волны advisories за три недели (10.17 Symfony, 10.20 Twig, 10.21 Symfony) каждая чинилась ручным lock-only PR (~0.5ч) плюс простоем красного `main` до мержа. Детекция уже автоматическая (блокирующий `composer audit` в CI + advisory `dependency-drift`), отсутствует ремедиация: `.github/dependabot.yml` нет.

## Решение (санкция владельца 2026-12-09/10)

- Только composer-экосистема. Docker исключён: у docker-экосистемы нет security-режима (только version-апдейты образа по weekly), что нарушило бы собственное acceptance «non-security не сыплется»; образ Meilisearch пинится MINOR-тегом по ADR/0001, а EOL-образы видны внешним сканам (прецедент 10.22/10.23) и advisory-cron'у.
- `open-pull-requests-limit: 0` — глушит version-апдейты, security идут под отдельным фикс-лимитом 10.
- `versioning-strategy: lockfile-only` — политика проекта «бюмпы только lock» становится машинной, а не дисциплиной.
- Группа `security-fixes` (`applies-to: security-updates`, `patterns: ["*"]`) — одна PR на волну, как формы трёх ручных инцидентов. Commit-prefix бота — `chore` (конвенция репозитория), зашита в гард вместе с идентификатором группы.
- Отклонение от строки-кандидата: auto-merge на lock-only + зелёный CI **не** делается — merge за владельцем (§12.4).
- Секреты для бот-PR: зеркалить `LLM_API_KEY`/`NVIDIA_API_KEY` в Dependabot-секреты под теми же именами (решение владельца 2026-12-10, вариант А). Бот-workflow'ам GitHub не выдаёт Actions-секреты, поэтому без зеркалирования required-чек `OpenRabbit Review` на бот-PR недостижим никогда. Бот-специфичный путь чеков отклонён: второй путь ревью + ruleset-исключение расходятся дороже, чем дублируются секреты. Ротация ключа = два места (Actions + Dependabot) — записано здесь как runbook, гард невозможен (секреты нечитаемы из workflow).
- Предусловие вне репозитория (UI, владелец): Dependabot security updates включены в Settings → Advanced Security; оба ключа созданы в Dependabot-секретах. Без этого конфиг не срабатывает — это записано как открытое условие, а не close-acceptance. Окно первой волны: PR, открытый до зеркалирования, краснеет на required `OpenRabbit Review` — лечится re-run'ом джоба после создания секретов; remedy записан здесь, чтобы не чинить вслепую.

## Acceptance

- [x] `.github/dependabot.yml`: ровно одна composer-экосистема, `open-pull-requests-limit: 0`, `lockfile-only`, weekly, группа `applies-to: security-updates` с `patterns: ["*"]` (гард `DependabotConfigTest`, red-proof — чтение файла подменой значения)
- [ ] Конфиг принят самим Dependabot после мержа (нет banner configuration-error) — наблюдаемое условие после мержа, фиксируется при первой волне [ ]
- [ ] Доказательство волной: вердикт OpenRabbit на head реального бот-PR — открытый триггер с критерием reopen (не close-acceptance: волна может прийти через недели, а `composer audit` сегодня чист)

## Rollback

Revert одного сквош-коммита целиком (конфиг + гард + строки Roadmap вместе): удаление только `dependabot.yml` оставит гард красным. Состояние вне git после мержа существует и откатывается отдельно: UI-тоггл security updates и два Dependabot-секрета — оставить включёнными нельзя молча (некастомные security-PR продолжат приходить), при откате их снять.

## Декомпозиция

| # | Шаг | Оценка |
|---|---|---|
| 0 | PRD (этот файл) | 10 мин |
| 1 | `dependabot.yml` + гард + red-proof | 30 мин |
| 2 | `ci:all`, ревью ×3, сквош, PR | стена CI/ревью |
