# Changelog

## Этап 10 — аудит-исправления (закрыт 2026-12-08, переоткрыт санкцией 2026-12-10 под Dependabot, 2026-12-21 под 10.16 и Twig, 2026-12-28 под 10.30 HTML5 и 2026-12-31 под пилот Greptile и 2027-01-01 под 10.33 frontend handoff; 34/34, итого 94/94)

### Исправления
- **Frontend handoff pack** (10.33): `docs/FRONTEND.md` (quickstart с composer install/JWT chmod/var chown/health retry, Vite proxy `server.proxy`+`preview.proxy`, base URL/codegen, auth без refresh/`/me`, пагинация без total, слоты PATCH `value:null`, поиск/ghost hits, error-алгоритм, XSS-рецепт, демо, troubleshooting, ограничения); `.env.example` `MEILISEARCH_KEY=masterKey123` + compose `${MEILISEARCH_KEY:-masterKey123}` + guard-тест; `LICENSE` MIT (2026 YvBis) + `composer.json` `"license": "MIT"`; README quickstart/структура/ссылки синхронизированы.
- **OpenAPI contract alignment** (10.32): `Item.slots[].value` — `oneOf string|number|boolean`; create/PATCH slot объект `required [type,slot,value]` + `value` `anyOf` nullable-ветки; Collection `description`/`image` `nullable: true` + `required` во всех responses; search `theme` enum `books|games|movies|drinks`; `public/api/openapi.json` регенерирован; `OpenApiSchemaContractTest`; codegen proof `openapi-typescript@7.13.0` + `tsc --noEmit --strict`.
- **Пилот AI-ревью Greptile** (10.31, 2026-12-31): владелец установил Greptile GitHub App; в корне `greptile.json` (`effort: base`, `strictness: 2`, `autoReview: open/push/rebase`, `triggerOnDrafts: false`, `statusCheck: true`, `statusCommentsEnabled: true`, `excludeAuthors: []`, `instructions` с правилами проекта). OpenRabbit остаётся required-чеком и не тронут; 2-недельный замер (покрытие/латентность/валидность тредов/кредиты) — в `AssumptionLog.md`, cutover — отдельная задача.
- **Security-бамп `masterminds/html5` 2.14.0** (10.30): lock-only после волны 2026-12-28 (PKSA-6wck-thwd-6py1 / GHSA-qx53-78cf-2vg2, `<=2.13.0`), транзитивно через `symfony/dom-crawler`; оба в `packages-dev` (dev/CI-контур); `composer.json` не тронут, `Dependency Audit` снова зелёный.
- **Bulk-индексация fan-out** (10.29, поднята из fwd-35 по гейту 2026-12-23): `SearchIndexerInterface::indexItems(list<ItemDocument>)` — пустой список no-op; адаптер `MeilisearchSearchAdapter::indexItems` отправляет N документов одним `addDocuments()` в одном `write()` (fail-open/breaker — на страницу); `ItemReindexer::walk` собирает документы страницы до `clear()` и шлёт один `indexItems()` на страницу (1000 айтемов = 10 HTTP вместо 1000; rename-замер: медиана 10345 мс против baseline 598 мс); ≤100 stale на упавший enqueue, при outage breaker пропускает остальные страницы до TTL (как и старый per-item цикл) — чинится `search:reindex`.
- **Bulk get-or-create тегов** (10.16, поднята из `[future]` по гейту 2026-12-21): `TagRepositoryInterface::getOrCreateMany(list<TagName>)` — ordinal-маппинг по коллации БД, multi-row `INSERT … ON DUPLICATE KEY UPDATE`, locking re-read/гидратация против REPEATABLE READ; `TagService::resolveByNames` — один bulk-вызов (20 существующих = 2 statements, 20 новых = 4 вместо 60); `getOrCreate` удалён; дедлок-остаток (1213) на вызывающем с ретраем.
- **Security-бамп Twig `3.32.1`** (10.28): lock-only `composer update twig/twig twig/intl-extra --with-dependencies` после внешней волны 4 advisories 2026-12-21 (`<3.32.1`); `twig/twig v3.32.1`, `twig/intl-extra v3.32.0`, `composer.json` не тронут, `Dependency Audit` снова зелёный.
- **Порт хеширования пароля** (10.27, поднят из fwd-36): `PasswordHash` больше не вызывает `password_*` — порт `PasswordHasherInterface` (Application) и native-адаптер `BcryptPasswordHasher` (Infrastructure), cost — параметр `password.bcrypt_cost`, общий с guarded `security.password_hashers`; `User::verifyPassword`/`createFromPlain`/`BCRYPT_COST` удалены, 61 фикстурный вызов мигрирован на cost-4 адаптер, `hash()` держит правила plain, `verify()` — сырой `password_verify`; ADR-0005.
- **Security-бамп Symfony `7.4.27`** (10.26): lock-only `composer update "symfony/*" --with-dependencies` после волны 52 advisories в 16 пакетах; все затронутые пакеты на `7.4.27`, `composer.json` не тронут, `Dependency Audit` снова зелёный.
- **Security-бамп `json5` и `lcobucci/jwt`** (10.25): lock-only — `colinodell/json5` `3.0.0 → 3.1.1` (dev, via infection) и `lcobucci/jwt` `5.6.0 → 5.6.2` (runtime, via Lexik JWT; `5.7.0` требует PHP 8.4+ и на 8.3 исключён платформенным пином). `composer.json` не тронут; `Dependency Audit` снова зелёный.
- **Dependabot security-only** (10.24, поднят из fwd-37): `.github/dependabot.yml` — только composer, `lockfile-only`, одна сгруппированная PR на волну advisories вместо ручных lock-бюмпов (10.17/10.20/10.21); ключи ревью зеркалятся в Dependabot-секреты (ADR/0004). Доказательство первой волной — открытый триггер.
- **Мультибайтные длины** (review-17, review-19): `mb_strlen` с явной `UTF-8` вынесен в `TextEncoding::UTF8`; `CollectionName`/`Item`/`User` больше не считают байты вместо символов — 60 кириллических символов перестали давать 500.
- **Строгая валидация email** (10.2): `StrictEmail` делегирует доменному `Email::fromString`, `Assert\Email` в `Application` запрещён гардом; `a.@example.com` и `.a@example.com` дают 422 вместо 500.
- **Гонки уникальности** (10.3a, 10.3b): лайк — атомарный `likeOrGet` (`INSERT … ON DUPLICATE KEY UPDATE`); `DoctrineUnitOfWork` переводит нарушение уникальности в `ConflictException` → регистрация отвечает 409, а не 500.
- **Битые тела запросов** (10.4): `{}` на обязательных DTO даёт 422 `Missing required field`, а не 500.
- **PATCH коллекции** (10.5): отсутствующий ключ и явный `null` различаются; `description`/`image` очищаются, `name`/`theme` на `null` отвечают 422; тема редактируется.
- **Дубли слотов** (10.8): `{"type":"text","slot":1}` дважды в одном запросе — 422 с одним сообщением на дублирующуюся пару.
- **Last-admin TOCTOU** (10.6): `UserService::update/deleteUser` в транзакции, цель и счёт админов читаются `FOR UPDATE`; параллельное снятие двух админов больше не оставляет ноль.
- **Bulk-удаление индекса** (10.9): удаление коллекции/пользователя чистит документы одним `deleteDocuments`, а не по одному.
- **Гостевые чтения** (10.10): матрица публичных маршрутов приведена в соответствие с `security.yaml`; дока в контроллерах больше не обещает 401 там, где гость получает 200.
- **Аудит-полировка** (10.15): выдуманный лимит «100 полей» убран, `exclude` для сущностей, точные сообщения `ItemSlotDTO`, README про MySQL.
- **MySQL 8.4 LTS** (10.23): образ, `server_version: '8.4.0'`, DSN и README переведены на LTS; трёхчастный пин — потому что `version_compare('8.4','8.4.0')` оставил бы платформу 8.0. Гард `MySqlVersionConfigTest`.
- **Lexik за портом** (10.11): `TokenIssuerInterface`/`LexikTokenIssuer`, TTL из `%lexik_jwt_authentication.token_ttl%`; `src/Application` больше не импортирует вендоров, кроме Validator (allowlist-гард).
- **Identity guard** (10.12): `getUserOrThrow()` + ветка голого 401 в subscriber'е; 17 копий `instanceof`/`unauthorized()` убраны, `OwnerAccess::ownerIdOf` — единственная конверсия в `OwnerId`.
- **Сквош миграций** (10.1): четыре файла сведены в один baseline, три индекса (7.6a/7.6b/10.6) вписаны в `CREATE TABLE`; эквивалентность доказана двумя scratch-БД (`Compare-Object` — 0 расхождений, 9 FK и 26 индексов с обеих сторон), red-proof — снятый ручной FK красит `OwnerCascadeDeletionTest`.

### Инфраструктура
- **Symfony 7.4.27** тремя волнами (10.17: 7.4.20→7.4.23, 10.21: →7.4.24, 10.26: →7.4.27) и **Twig 3.32.1** (10.20: 3.29→3.31.1, 10.28: →3.32.1) — security-бюмпы lock-only, `composer audit` чист.
- **bcrypt cost 13 в тестах** (10.13): `when@test`-переопределение удалено, порядок `password_hashers` закреплён гардом; измерено — ускорения нет, поэтому правило осталось только как контракт.
- **Fail-closed поиск** (10.14): битый документ индекса даёт 500, а не пустые поля; `InvalidSearchDocumentException` с именем поля.
- **NIM-фолбэк ревью** (10.18/10.19): мёртвая модель заменена на `nvidia/nemotron-3-ultra-550b-a55b`, выбранной замером `scripts/probe-nim-models.sh` (3/3, 12.9–21.4 с на review-масштабе).
- **CI Node 24** (10.22): job `e2e` обновлён с EOL Node 20; `NodeVersionConfigTest`.
- **Guard'ы**: `SchemaIndexDriftTest` (10.7, дрейф индексов + инертные `indexes:`), `MySqlVersionConfigTest`, `ApplicationLayerImportTest`, `ControllerAuthGuardTest`, `LiteralBoundRuleTest` (review-16), `MultibyteLengthGuardTest`.

### Известные ограничения
- Бэклог: `fwd-38` (Doctrine-proxy флаг) остаётся `triggered` (триггер — PHP 8.4); `fwd-35`/`fwd-36`/`fwd-37` закрыты как 10.29/10.27/10.24.
- Старый 8.0-том не совместим с образом 8.4; in-place апгрейд не испытывался, локальный том сносится (данные регенерируются сидом).

## Этап 9 — демо-данные для фронтенда (завершён 2026-10-27; CI-smoke login → коллекций ≥1 → айтемов ≥1)

### Фичи
- **Фикстурный стек** (9.1): `zenstruck/foundry ^2` в `require-dev`, бандл только в `dev`/`test` (`bundles.php`), `FoundryExtension` в PHPUnit + фикс `collect_serializer_data` (Foundry включает профайлер, депрекейшен ронял прогон), гард `FixturesToolingConfigTest` (5 инвариантов: dev-зависимость, env-ограничение, порядок расширений, lock-секция, ноль `Zenstruck\Foundry` в `src/`).
- **Фабрики** (9.2): шесть Foundry-фабрик (`User` заменён, остальные новые); roundtrip-тесты с `clear()`; DAMA-proof с фиксированным email; `PersistentObjectFactory` вместо прокси (сущности `final`).
- **DemoStory** (9.3): 50 пользователей / 200 коллекций / 1000 айтемов / 40 тегов / 1500 лайков / 800 комментариев; литералы в `DemoCatalog`, слоты через `ItemSlotMapper`, золотой отпечаток БД (`DemoFingerprint`); регистрация Story-классов в `fixtures.yaml` под `when@dev/when@test`.
- **Команда сида** (9.4): `app:seed:demo` — каскадный purge, `DemoStory::load()`, сброс индексов и сверка счётчиков; `SearchIndexRebuilder` (единый порядок для двух команд), флаг `--reset` у `search:reindex`; таймаут `unit-tests` поднят 15→20 мин.
- **Доки и smoke** (9.5): README-секция, подсекция *Seed tooling* в `ARCHITECTURE.md`, CI пре-степ в job `e2e`.

### Изменения поведения
- **CI job `e2e` теперь сидит перед Bruno** (9.5): `app:seed:demo --batch-size 500` + HTTP-проверка; осознанно переоткрывает решение 8.2 «без CI-проводки» (там — про smoke-папку; здесь — проверка другого артефакта на уже поднятом стеке).

### Исправления
- **Чекбокс 9.3 в Roadmap** (9.5): статус давно done, маркер оставался `[ ]` — чинен drive-by.

### Находки в бэклог
- Два пути создания тегов (пул 9.3 vs `TagService::resolveByNames`) — один должен проиграть (periodic review 9.5, вопрос открыт).

## Этап 8 — Тестирование и полировка (завершён 2026-10-18; smoke 12/12 journeys + 5/5 smoke)

### Фичи
- **E2E-тесты** (8.1): Bruno-коллекция `tests/E2E/` + блокирующий job `e2e` в `ci.yml` — сквозные пользовательские пути против **собранного стека** (nginx → php-fpm → MySQL/Meilisearch), то есть слой, который in-kernel `WebTestCase` не пересекает. Выбор инструмента — `ADR/0002-e2e-client.md`.
- **Smoke-сабсет** (8.2): `tests/E2E/smoke/` (register → login → свои айтемы → гостевой поиск → admin-403), локальный прогон без CI-проводки; meta-тег `smoke` + `--exclude-tags=smoke` у journeys — иначе рекурсивный `bru run` гонял бы smoke внутри CI-job.
- **Аудит покрытия** (8.3): послойный гейт `scripts/coverage-gate.php` (Domain 96.04%, Application 99.69% при пороге 80%) + guard-тест на конфигурацию гейта.
- **Мутационное тестирование** (8.4): Infection над `src/Domain`+`src/Application` (962 мутанта, MSI 88.88%, порог `minMsi` 88 = целый пол базлайна), герметичный unit-конфиг `tests/infection/phpunit.xml` без сервисов; job `infection` — diff-scoped на PR/push, полный прогон вручную (`workflow_dispatch`).
- **Полнота OpenAPI** (8.5): `OpenApiCompletenessTest` — двустороннее равенство роутер ↔ спека, абсолютный deprecated-контракт, security по трём явным спискам, обязательные тела POST/PATCH. Замер показал, что API уже был полон (35 роутов == 35 операций) — задача про guard, а не про добивание гэпов.
- **Guard'ы безопасности** (8.6): `RouteAccessGuardTest` (каждая мутирующая дорога — либо явный публичный список с причиной, либо `IS_AUTHENTICATED_FULLY`; читает живую access map) и `ValidationUpperBoundTest` (D11: каждый `Assert\Length` в Application несёт кастомное сообщение).

### Изменения поведения
- **`maxLength: 255` на `email` в `POST /api/admin/users`** (8.6): спека не документировала ограничение, которое DTO инфорсил всегда. Осознанный documentation fix, единственное контрактное изменение этапа; значение зафиксировано guard-таблицей `ValidationConsistencyTest` к доменной константе.

### Исправления
- **Гонка готовности БД в job `e2e`** (8.7): healthcheck `db` пинговал unix-сокет (`-h localhost`), а entrypoint mysql:8.0 на пустом томе поднимает временный сервер с `--skip-networking`, который отвечает по сокету до появления TCP → `depends_on: service_healthy` стартовал app раньше готовности, миграции падали `SQLSTATE[HY000] [2002] Connection refused`. Фикс: TCP-проба `-h 127.0.0.1` + `start_period` в compose и в GHA service-контейнерах, шаг ожидания health-статуса `db` перед миграциями.
- **Фикстуры гейта покрытия съедались `.gitignore`** (8.3): широкое правило `coverage/` перекрывало `tests/Fixtures/Coverage/`, поэтому clover-фикстуры guard-теста не попадали в индекс; добавлено исключение `!tests/Fixtures/Coverage/` (`.gitignore:32`).
- **Падение печати выживших мутантов** (8.4): Symfony Console ронял прогон `Incorrectly nested style tag found.` на диффе мутанта; оба composer-скрипта идут с `--show-mutations=0`, диффы остаются в HTML/JSON-отчётах.
- **Граница длины имени** (8.6): мутационный гейт поймал `GreaterThan` в `User::changeName` — «ровно 100 символов принято» не было покрыто; добавлен граничный тест, а не подгонка порога.

### Рефакторинг
- **Константы ограничений в паблик** (8.6): `CollectionName`, `User`, `Collection`, `Email`, `PasswordHash`, ORM-колонки, пагинация `AbstractApiController`; OA-`enum` и `config/packages/dev/api_doc.yaml` остаются литералами под guard-таблицей (аргументы атрибутов не вызывают функции, YAML не видит PHP).
- **Единый источник ограничений** (8.6): доменные границы стали публичными именованными константами, DTO-атрибуты и OA-аннотации ссылаются на них, `Choice` — через `callback: [X::class, 'values']`. Числа, порядки и сообщения ответов не менялись (доказано структурным diff'ом спеки) — поведение не изменилось, поэтому рубрика рефакторинга, а не изменений поведения.

### Находки, вынесенные в бэклог
- `review-13` — rate limiter на login/register; `review-14` — продуктовые лимиты входов; `review-15` — bcrypt молча режет пароль на 72 байтах; `review-16` — PHPStan-правило против литералов в `Length`/`Range`; `review-17` — свип класса «длина байтами там, где контракт меряет code points» (достижимый 500 на кириллическом имени коллекции).

## Этап 7 — Админ (завершён 2026-10-12; smoke 16/16)

### Фичи
- **Список пользователей** (7.1): `GET /api/admin/users` — пагинация, `UserDTO` без хеша пароля, `#[IsGranted('ROLE_ADMIN')]`; гардрил по пути `/api/admin` + `AdminGuardTest`.
- **Блок/разблок и удаление** (7.2): `PATCH /api/admin/users/{id}` `{is_active}` (идемпотентно) и `DELETE` (204) с каскадом БД и очисткой поискового индекса; оба — через `UserService::update/deleteUser`.
- **Создание пользователя админом** (7.3): `POST /api/admin/users` (201, `UserDTO` без токена), опциональная `role` с `Assert\Choice` (мусор → 422, не 500); `RegistrationService::register(?Role)` расширен без ломки публичной регистрации.
- **Смена роли** (7.4): `PATCH /api/admin/users/{id}` расширен полем `role` (`user`|`admin`), идемпотентно; `promote`/`demote` существующего пользователя.
- **Айтемы чужого владельца** (7.5): `GET /api/items?owner={uuid}` — любой аутентифицированный, зеркало `collections?owner`; доказательство admin-as-owner override (чужой PATCH/DELETE коллекции и айтема).
- **Аудит-список** (7.6): `GET /api/admin/comments` + `GET /api/admin/likes` — сквозной read-only список чужих лайков/комментариев, новейшие первыми, `item_name` в ответе.
- **Юнит-тесты админки** (7.7): `listAll`×2 (Comment/Like) + `hasChanges`-матрица и нормализация DTO.

### Изменения поведения
- **Новый неймспейс `/api/admin/*`** — только `ROLE_ADMIN`; не-админ → 403, гость → 401 (единый конверт).
- **Инварианты неуправляемости**: нельзя заблокировать/удалить/понизить последнего активного админа, нельзя блокировать/понижать себя; все — с юнит-покрытием (по HTTP недостижимы при self-guard'е).
- **`items?owner=` — только аутентифицированные** (гость 401), в отличие от публичного `collections?owner=` — осознанная асимметрия (решение владельца).
- **`item_name` добавлен в ответы комментариев/лайков** (by-item/by-owner/admin, аддитивно) — читается из уже джойнутого айтема, лишних запросов нет.
- **Счётчик Roadmap `Итого`** приведён к механически верному `47/53` (был накопленный дрейф `44/49`).

### Исправления
- **Ловушка truthiness в PATCH**: `{role:"admin"}` давал `isActive=null`, а в булевом контексте это falsy — срабатывал блок; исправлено строгим сравнением `false === $isActive` (блок) / `true === $isActive` (разблок) в `UserService::update` (поймано синьором на плане 7.4).
- **Двойная инициализация `readonly`** в конструкторе `UpdateUserDTO` (promotion + присваивание) роняла десериализацию 500-й — исправлено переносом рол-нормализации в явное свойство.
- **Осиротевшие докблоки** от вставок методов (ломали `phpstan` iterable-тип): восстановлены в 7.6/7.7 (4 файла портов/репозиториев), последний — остаток от 7.1 в `UserRepositoryInterface` — удалён при закрытии этапа.
- Осиротевший `User::createAdmin()` удалён (потерял последнего production-caller'а в 7.3).

### Рефакторинг
- **Один update-метод** `UserService::update()` вместо `block`/`unblock`/`changeRole` — оба гварда, один flush; врапперы удалены.
- Гварды — новые фабрики `SelfActionForbiddenException::changeRole()/unblock()`, `LastAdminException::demote()`.
- Валидатор в юниты **не вводился** (Choice/normalization пинятся чистыми constructor-asserts; функциональное покрытие Choice — обе стороны).
- Два индекса `idx_comment_created`/`idx_like_created` `(created_at, id)` + EXPLAIN (comments — backward index scan на живой таблице; likes — на scratch-таблице той же формы).
- Периодический review этапа + smoke 16/16 (AssumptionLog 7.x).

## Этап 6 — Поиск (завершён 2026-10-09; smoke 9/9, review-9 вне скоупа)

### Фичи
- **Движок и клиент** (6.0–6.1): Meilisearch зафиксирован в `ADR/0001-search-engine.md` (sync-индексация post-commit, fail-open на записи, без messenger-очереди); клиент `meilisearch/meilisearch-php` ^1.16 на образе `v1.54`, конструктор без I/O.
- **Модель и порты** (6.2): документы `ItemDocument`/`CollectionDocument` (плоские поля + денормализованное имя коллекции + `owner_id`, без слотов); write-порт `SearchIndexerInterface`, настройки индексов как код, `ensureIndexes()` с ожиданием задач.
- **Движок в CI** (6.3): третий stateful-сервис + health-check, фиксированные `items_test`/`collections_test`, engine-backed acceptance-тесты.
- **Синхронизация айтемов** (6.4): вызовы строго после коммита; `search:reindex` (идемпотентный путь починки); отдельный HTTP-клиент движка с таймаутом 2 с.
- **Синхронизация коллекций** (6.5): документ `collections` на create/update/delete; fan-out переименования по айтемам коллекции; сбор id до каскадного delete; bulk обоих индексов одной командой.
- **Эндпоинты** (6.6): `GET /api/search/items` + `GET /api/search/collections` — публичные reads, фильтры `owner` (`me`|uuid) / `collection_id` / `tags[]` (AND) / `theme`, баре-массивы документов как есть (без гидратации из БД); `q` обязателен, HEAD поддержан.
- **Circuit breaker** (6.7/review-10): после первой ошибки записи последующие пропускаются на TTL (дефолт 30 с); семантика fail-open сохранена, reads не guarded.

### Изменения поведения
- **Поисковые reads — публичные** (`^/api/search` PUBLIC_ACCESS; `owner=me` без токена → 401). Других публичных путей этап не добавлял.
- **Read НЕ fail-open, write — да** (асимметрия — главный контракт этапа): мёртвый движок на чтении → голый 500-конверт, на мутации → успех с warning в логе.
- **Свежий движок требует `search:reindex`**: записи автосоздают индексы, но не настройки; фильтрованный поиск до провижининга отвечает 500. Deploy-шаг (README).

### Исправления
- Health-check CI-сервиса через `localhost` внутри образа резолвился в `::1` при движке на IPv4 — убил прогон PR #143; исправлено на `127.0.0.1:7700`, гард запрещает `localhost`-форму.
- `MockResponse` в версии Symfony проекта не принимает статус третьим аргументом — мок-тесты 6.2 крутили 200-е вместо 4xx/5xx, оставаясь зелёными; исправлено на `$info['http_code']`.
- `assertSame` на декодированном документе требовал порядок ключей, которого движок не обещает, — заменён на `assertEquals`.
- Read/write-контракты адаптера: `strval(...)` first-class callable (ложный finding бота, доказан `php -l` + тестами); экранирование фильтров через `addcslashes`, а не strip.

### Рефакторинг
- Привязка порта/адаптера живёт в `config/services.yaml` после ресурсного блока: прототип `App\Infrastructure\` молча затирал бы аргументы из `config/packages/` (поймано синьором на плане 6.4).
- `final readonly` адаптер не держит мутабельный breaker — выделен `WriteCircuitBreaker` (проверено фаталом).
- Периодический review этапа + smoke 9/9 (AssumptionLog 6.7).

## Этап 5 — Социальное (core завершён 2026-09-17; этап не закрыт: periodic review 20.09 — в работе; 5.10 и smoke test выполнены)

### Фичи
- **Like domain** (5.1): сущность с UNIQUE `(owner_id, item_id)`, `LikeId`, каскадные FK, индекс `idx_like_item`.
- **Comment domain** (5.2): сущность с Markdown-контентом 1..3000 (`CommentContent`, переносы строк сохраняются), правка с no-op при нормализованно равном контенте, композитные индексы под сортировку.
- **LikeService** (5.3): `like`/`unlike` идемпотентны, `toggle`, `isLikedBy`, `countByItem`, `listByItem`, админский `removeLike`.
- **CommentService** (5.4): `create`/`changeContent`/`delete`, списки по айтему и по владельцу, счётчики, `CommentDTO.owner_name`.
- **Likes & comments API** (5.5): 9 эндпоинтов — лайки (`POST`/`DELETE`/`GET /api/items/{id}/likes`, `DELETE /api/likes/{id}`), комментарии (`POST`/`GET /api/items/{id}/comments`, `GET /api/comments`, `PATCH`/`DELETE /api/comments/{id}`); автор или админ на модерации; карта ошибок id→404 / контент→422 / тело→400.
- **Like domain tests** (5.6): прямые unit-тесты `LikeId` и `Like` (паритет с `Comment`).
- **Social moderation Voter** (5.10): `SocialContentVoter` (`SOCIAL_EDIT`/`SOCIAL_DELETE` для `Like`/`Comment`, автор или админ; `Like`+`SOCIAL_EDIT` запрещён всем); ручной JSON-403 в контроллерах сохранён.
- **Symfony-aware диагностика** (5.11): `symfony-lsp check` в CI (source-only пилот, non-blocking) + локальный `composer ci:symfony-lsp`; первая находка — deprecated `lexik_jwt_authentication.encoder.crypto_engine` (задача 5.12).

### Изменения поведения
- **Чтение айтемов и коллекций** открыто любому аутентифицированному пользователю (требование соцфункций); `GET /api/items` остаётся списком своих айтемов.
- **`GET /api/items/{id}`** отдаёт счётчики `likes_count`, `comments_count` и флаг `liked_by_me` (`ItemDetailDTO`); списки счётчики не отдают во избежание N+1.
- **Валидация → 422** (5.9): семантически невалидный контент (слот, пустой PATCH) и DTO-валидация отвечают `422`; раньше у айтемов/коллекций/логина/регистрации было `400`, у комментариев `422` уже было. Битый JSON и невалидные query-параметры остаются `400` (правило: 400 — синтаксис и параметры, 422 — семантика). Внешних клиентов у API нет, изменение бесплатное (fwd-18).
- **Пагинация `GET /api/collections`** (fwd-20): `?limit=0` и `?limit>100` теперь отвечают `400`, как и во всех остальных списках; раньше первый молча отдавал пустой список, а второй уходил в репозиторий без потолка. Контракт `limit ∈ [1, 100]`, `offset ≥ 0` (дефолты 50/0) не менялся — к нему просто приведён последний неохраняемый маршрут.
- **`PATCH /api/collections/{id}` — owner-or-admin** (fwd-33): было owner-only, стало владелец или админ. **Поведение админа расширилось** (он может переименовать чужую коллекцию), поведение владельца и постороннего не изменилось. Ужесточения для кого-либо нет — требование `prd-taskflow-ru.md:114` («админ может модифицировать коллекцию любого пользователя») просто исполнено. Исключений из правила owner-or-admin больше нет.

### Исправления
- `GET /api/collections` валидирует `limit`/`offset` общим `parsePagination` (fwd-20): раньше сырой `(int)`-каст превращал `?limit=abc` в `LIMIT 0`, и клиент получал `200` с пустым списком вместо `400`; `?limit=-5` доходил отрицательным до репозитория. Теперь — `400` с конвертом `{error, message, details}`, как в остальных списках (7 других call-site уже использовали хелпер).
- Латентный 500 в `CollectionController::get` на некорректном UUID коллекции → 404.
- Списки айтемов и коллекций приведены к единому snake_case/ATOM-контракту (`toArrayPayload()`); ранее сериализовались camelCase-свойства DTO и сырые `DateTimeImmutable`.
- Некорректный id на путях лайков/комментариев → 404 вместо необработанного исключения (500).
- Битый JSON в `Item`/`Collection`/`Login`/`Registration` → `400` вместо необработанного serializer-исключения (500) (5.9).
- Некорректный id в `PATCH`/`DELETE /api/collections/{id}` → `404` вместо `500` (5.9).

### Рефакторинг
- **Единые конверты ошибок** (5.9): `AbstractApiController` получил `errorResponse()` и статусные хелперы (`unauthorized`, `notFound`, `forbidden`, `badRequest`, `unprocessable`, `conflict`, `internalError`); из 8 контроллеров удалены ~81 рукописный конверт и 23 guard'а `@var User`/`instanceof User`. В наследниках не осталось ни одного литерала `'error' =>` — конверт собирается в одном месте.
- **Тело ошибки не пересказывает внутренние сообщения** (5.9, ревью PR #74): `message` — стабильная обобщённая фраза (`Item not found` без id, `Invalid query parameters`, `Invalid content`, `Malformed request body`, `Forbidden`, `User already exists` без email), конкретика причин — в `details`; 56 конвертов и 6 примеров OpenAPI приведены к политике, из 409 убран email (user-enumeration).

### CI
- Провайдеры AI-ревью поменяны местами: OpenRouter free — основной, NVIDIA NIM — фолбэк; время ревью сократилось с ~13–15 мин до ~1 мин.
- `symfony-diagnostics`: `symfony-lsp check` в режиме source-only (пилот, non-blocking, GitHub-аннотации).
- `symfony-diagnostics` (5.13): job прогоняет checker **дважды** — source baseline и runtime-анализ с явным `--environment=test` (checker по умолчанию берёт `dev` и не читает `.env`; в `dev` кэш — Redis, в `test` приложение поднимается без БД/кэша/транспорта). Скачивание релиза получило retry с backoff и таймауты, а архив и `SHA256SUMS` кэшируются в `var/symfony-lsp/bin` с обязательной SHA256-проверкой на кэш-хите. Пилот остаётся non-blocking (блокирующим делает 5.14).
- `symfony-diagnostics` (5.17): второй прогон `--source-only` снят. Parity-зонд (PRD/5.17-parity-probe.md) инжектировал 6 boot-safe дефектов по классам route / template / service / parameter / bundle-config: runtime-прогон дважды (N=2, второй — с холодным индексом) нашёл 4 диагностики, `--source-only` — ни одной (исправный пустой прогон: `complete: true`, `analysis.mode: source-only`). Все поддерживаемые коды checker'а разрешают ссылки по runtime-индексу, так что второй прогон только тратил время; job делает один runtime-анализ с `--environment=test`, guard-тест переписан на «один вызов, без `--source-only`».
- `unit-tests` (5.24): депрекейшены стали видны — добавлен advisory-шаг `php bin/phpunit --no-coverage --display-deprecations` (`continue-on-error: true`). Прежняя схема с `SYMFONY_DEPRECATIONS_HELPER` оказалась no-op: `symfony/phpunit-bridge` не регистрирует свой обработчик на PHPUnit 11 (`vendor/symfony/phpunit-bridge/bootstrap.php:16-18` early-return), поэтому прогон «с `weak`» из 5.15 ничего не проверял. Из `.env.test` удалён мёртвый `SYMFONY_DEPRECATIONS_HELPER=999999`; `disabled=1` в `phpunit.xml.dist` оставлен осознанно. Жёсткий гейт `--fail-on-deprecation` — задача 5.25.
- `unit-tests` (5.30): второй, advisory-прогон suite удалён — он стоил те же 269 с, что и прогон с покрытием (272 с, замер CI run 36005787459), и не давал сигнала, потому что депрекейшены печатает тот же PHPUnit, а `--display-deprecations` не зависит от сбора покрытия. Флаг переехал в composer-скрипт `phpunit`, который запускает `coverage:gate`; шаг покрытия сам грепает `triggered N deprecation` → `::warning::` и публикует лог в step summary. `continue-on-error` убран (шаг — гейт), а статус сохраняется через `|| status=$?` + `exit "$status"`, поэтому падение тестов роняет job, но grep и summary всё равно отрабатывают. Job: 365 с вместо 608 с (CI run `36012715211`, PR #89), экономия 243 с.
- `unit-tests` (5.31): зонд формата депрекейшенов — отдельный шаг `Probe deprecation output format` (`scripts/deprecation-format-probe.sh`) после гейта. Строка `triggered N deprecation` принадлежит выводу самого PHPUnit, и его апгрейд мог бы молча ослепить `::warning::`. Скрипт извлекает паттерн из `grep -qE` шага и replay'ит две коммитированные фикстуры (`tests/Fixtures/Deprecation/`, без суффикса `Test`, вне testsuite): триггер обязан матчить, чистая — нет; exit 0 у обоих. Отдельным шагом, а не тестом в suite: дочерний прогон стоит 5.8 с (замер в контейнере), два — ~12 с поверх каждого локального `ci:all` при бюджете 5 с. Wiring пинится `DeprecationConfigTest`; 5 негативных проб кусаются.
- AI Code Review (5.16): таймаут job'а `OpenRabbit Review` поднят 15 → 30 минут (медленный free-tier убивался на середине и вердикта не было), а отмена прогона при новом push зафиксирована как ожидаемая политика — ревьюится только последний head, `cancelled` трактуется как «вердикта нет», а не как пройденное ревью.

### Зависимости
- **Миноры Doctrine/Twig/DAMA** (5.23): `doctrine/orm` 3.6.7 → **3.7.2**, `doctrine/doctrine-bundle` 2.18.3 → 2.19.1, `doctrine/doctrine-migrations-bundle` 3.7.0 → 3.7.1, `dama/doctrine-test-bundle` 8.2.2 → 8.6.0, `twig/twig` 3.28.0 → 3.29.0, `twig/intl-extra` 3.26.0 → 3.29.0. `composer.json` получил одну строку — `symfony/polyfill-php86: ^1.41` (явно, т.к. наш код напрямую ссылается на `\SortDirection`); транзитивных смен версий — ноль (`doctrine/collections` остался 2.6.0, точечный update без `-w` его не тронул). ORM 3.7 депрекейтит строковые направления сортировки — мигрированы все 15 мест на `\SortDirection::Ascending/Descending` (поведение-нейтрально), стиль — FQ по требованию php-cs-fixer. Нативный `--display-deprecations` — 0. Находки: (а) `doctrine:schema:validate` наполовину сломан upstream-перекосом — новый код 3.7 (`GenerateSchemaEventArgs::setSchema()`) требует DBAL API `Schema::edit()` из doctrine/dbal ^4.5, а стабильного 4.5 не существует (только 4.5.x-dev); mapping-половина — OK, в CI этот чек не входит; (б) пагинация Item/Collection/Tag недетерминирована (нет id-тай-брейкера) — backlog; (в) `CursorPaginator` 3.7 непригоден для `binary(16)` PK: пустой курсор → бесконечная первая страница, плюс биндинг без `BINARY`-типа (подробно — PRD/5.23-minor-deps.md).
- **Выравнивание Symfony и патч-бампы** (5.15): `symfony/redis-messenger` 7.3.10 → **7.4.19** (единственный пакет, отстававший на минор), 14 Symfony-компонентов до 7.4.17–7.4.19, `symfony/phpunit-bridge` 8.1.1 → 8.1.6, `ramsey/uuid` 4.9.3 → 4.9.4, `friendsofphp/php-cs-fixer` 3.95.13 → 3.95.27. `composer.json` не менялся (все бампы внутри существующих констрейнтов) — изменился только `composer.lock`. Флаг `-w` подтянул и транзитивные обновления (`symfony/routing`, `symfony/string`, `symfony/type-info`, `symfony/polyfill-*`, `masterminds/html5`) вместе с **мажором `brick/math` 0.18.0 → 1.0.0**, который потребовал расширенный констрейнт `ramsey/uuid` 4.9.4 (`^0.8 || ^1.0`); наш собственный phpstan при этом остался 1.12 — 2.x в lock попал как метаданные `require-dev` самого `brick/math`. Мажоры (phpunit 12, rector 2.6, phpstan 2.x с расширениями, lexik 3, nelmio 5) и миноры Doctrine/Twig/DAMA осознанно не тронуты (последние — задача 5.23, мажоры — 5.25). Депрекейшены проверены отдельным слабым прогоном — чисто.

### Тесты
- +154 теста с Этапа 4 (615 tests суммарно; coverage gate ≥80% зелёный).
- 682 tests / 1889 assertions после 5.7–5.12 (638 на момент review 20.09; 5.10: 634; 5.11: +4 guard-теста); финальная цифра — при закрытии этапа.

## Этап 4 — Доменная модель: Айтем (завершён 2026-09-15)

### Фичи
- **Item entity** (4.1): 12 типизированных слотов (text/num/date/bool × 1–3), санитизация имени (trim, control-символы, whitelist), `MAX_TEXT_SLOT_LENGTH = 1000`.
- **Tag + item_tags M2M** (4.2): глобальные теги, регистронезависимая уникальность (коллация `utf8mb4_0900_ai_ci`), имя иммутабельно, join-таблица с каскадным удалением.
- **TagService find-or-create** (4.3): `resolveByNames` — нормализация/дедуп, атомарный MySQL upsert (`getOrCreate`), без flush в репозитории.
- **ItemService + DoctrineItemRepository** (4.4): CRUD, списки по коллекции/владельцу, `ItemSlotMapper` (ISO-8601/UTC), теги replace-by-TagId, JOIN FETCH против ghost-proxy.
- **Item API** (4.5): `POST/GET /api/collections/{id}/items`, `GET /api/items`, `GET/PATCH/DELETE /api/items/{id}`; фильтры `?name` (LIKE, ci) и `?tags[]` (AND); доступ владелец+админ.
- **Tag API** (4.7): `GET /api/tags?search=&limit=&offset=` — список/поиск для выбора при тегировании.

### Фиксы
- Не-скалярные query-параметры отдают 400 нашим конвертом (fwd-25): `?owner[]=x`, `?name[]=x`, `?search[]=x`, `?limit[]`/`?offset[]`, скалярный `?tags` и вложенные элементы `tags[0][x]`. Эмпирика опровергла исходную посылку («молча отдают 200 со своими коллекциями»): `InputBag::get()` бросает `BadRequestException` раньше любого `is_string`, и клиент уже получал 400 — но фреймворковой HTML-страницей. Чтение переведено на сырой массив `$request->query->all()` с явной проверкой типа и броском `\InvalidArgumentException` внутрь существующего `try/catch`; `ctype_digit` вызывается только по строке (`is_string || is_int`, иначе deprecation). Приоритет «пагинация → фильтры» сохранён (`?name[]=x&limit=abc` отвечает пагинационной причиной); OpenAPI документирует 400 за неверный тип. 17 новых тестов, smoke 38/38.
- Ghost-proxy final-сущностей (Collection/User) во всех read-методах репозиториев Item/CollectionField — JOIN FETCH-цепочки.
- `ItemSlotMapper::asDate` — строгая ISO-8601 (Z, милли/микросекунды, offset-less), rejection джанка.
- `default => throw` в match-армах слотов (slot > 3 больше не пишет в text3 молча).
- Дедупликация исключений (Domain vs Application `CollectionNotFoundException`).

### Рефакторинг
- UoW: flush вынесен из репозиториев в Application (`UnitOfWorkInterface`), `transactional()` для атомарного create/update айтемов (fwd-1).
- `OwnerId` VO декоплт `findByOwnerId` от `User` (review-6).
- `ArrayableInterface` для response-DTO (fwd-3).
- `parsePagination` — общий для контроллеров, контракт выровнен (limit 1..100), границы — константы.
- `TagDTO` перенесён в bounded-context Tag (4.7).

### CI/инфраструктура
- Единый источник env (fwd-26): `environment:`-блок удалён из `docker-compose.yml`, остался только `env_file: .env` — правка `.env` больше не игнорируется молча. `REDIS_URL` и `MEILISEARCH_MASTER_KEY` из блока никем не читались и исчезли; заметка о миграции: машина с минимальным `.env` могла держать их только за счёт блока (ломаться нечему). Попутно: `.env.example` получил `DEFAULT_URI` и `JWT_PASSPHRASE` — без них свежий клон по README не поднимался даже до `/health` (проверено: `GET /health` 200; JWT-путь требует ключей — `README.md` шаг 4); `MEILISEARCH_KEY` убран из `.env.example` и `.env.test` (приложением не читается, Этап 6 вернёт по потребности).
- AI review (5.29): пошаговые границы probe 2 / detector 3 мин (зависший `gh api` больше не съедает бюджет), бюджет job'а 30 → 35 мин (худший путь 32, запас ~2.5 мин); guard пинит все четыре величины и запас ≥ 2.
- **Разрыв междоменной зависимости** (fwd-5): владение в `Collection`/`Like`/`Comment` — колонка `owner_id BINARY(16)` с `getOwnerId(): OwnerId`, а не `ManyToOne User`. Домены `Collection`, `Like`, `Comment` больше не импортируют `User`. FK на `users(id)` с `ON DELETE CASCADE` сохранены — вручную в базовой миграции, потому что ORM об ассоциации не знает и `doctrine:schema:update` их снёс бы. `User::isOwnerOrAdminOf()` заменён на `Infrastructure\Security\OwnerAccess::isOwnerOrAdmin()`, общий для контроллеров и вотера; `reassignOwner` удалён (промышленных вызывающих нет). `OwnerId` переехал в `Domain\Common\ValueObject` — оставься он в `Domain\Collection`, задача убрала бы одну междоменную связь и добавила бы пять. Имя владельца в лайках/комментариях резолвится батчем `findNamesByIds()` (один запрос на страницу), из-за чего `owner_name` стал `?string`; **ни один ответ API не меняется** — FK гарантирует наличие значения.
- **Миграции сквошены в одну базовую** (fwd-5): 7 файлов → 1 (`Version20261003120000`), релизов не было. Эквивалентность доказана измерением: две черновые БД (старые 7 миграций против базовой), `mysqldump --no-data` дал 118 DDL-строк с каждой стороны, diff пустой.
- AI review: Groq (мёртвые лимиты) → **NVIDIA NIM primary** (`gpt-oss-20b`) + OpenRouter free fallback.
- Coverage gate: консольный summary + clover, PHP-гейт `scripts/coverage-gate.php` (≥80%).
- `composer audit` — настоящий gate (убрано `|| true`); phpcpd удалён; symfony/cache 7.3→7.4.18 (CVE).
- Миграции сжаты в одну baseline (4 → 1); php-cs-fixer видит `migrations/`.
- Защита `main` (5.27): классическая branch protection заменена ruleset `main-protection` (id 18929859): те же два чека, `strict: false`, `~DEFAULT_BRANCH`; новый обход — «Merge with bypass» владельцем только на PR (прямой push в `main` невозможен). Скелет `Default` включать как есть было нельзя: без `required_status_checks` и с пустым `include`.
- `ci-summary` (5.27): греб `failure\|cancelled` заменён циклом по `toJSON(needs)` — `needs:` теперь единственная точка правки; `skipped` больше не молча-зелёный; отказ `jq` роняет шаг (`|| exit 1`).

### Тесты
- 457 → 461 (1048 ассертов), покрытие измеряемых строк (Domain+Application) 99.59%.
- Интеграционные тесты на реальном MySQL (ci-поиск, ghost-proxy, атомарность, фильтры).

---

*Этапы 1–3 (инфраструктура, пользователь, коллекция) — до начала ведения changelog; описание в `Roadmap.md`.*
