# Architecture — TaskFlow

## Обзор

TaskFlow — REST API для управления личными коллекциями. Clean Architecture на Symfony 7.

## Слои

```
┌─────────────────────────────────────────────┐
│              Infrastructure                  │
│  Controllers │ Repositories │ Doctrine │ etc │
├─────────────────────────────────────────────┤
│              Application                     │
│  Services (use cases) │ DTO │ Exceptions    │
├─────────────────────────────────────────────┤
│              Domain                          │
│  Entities │ Value Objects │ Repo interfaces  │
└─────────────────────────────────────────────┘
```

**Правило:** Зависимости идут только внутрь. Domain не знает ни о Application, ни о Infrastructure.
**Два принятых исключения** — импорт `*EnumType` из Infrastructure тремя VO домена и реализация
`UserInterface`/`PasswordAuthenticatedUserInterface` сущностью `User`; разбор и триггеры
пересмотра — в разделах «Doctrine Types» и `User` ниже.

## Доменные сущности

### User (`src/Domain/User/`)

| Компонент | Путь | Описание |
|-----------|------|----------|
| `User` | `Entity/User.php` | Сущность пользователя (id, name, email, passwordHash, role, isActive) |
| `UserId` | `ValueObject/UserId.php` | Бинарный UUID |
| `Email` | `ValueObject/Email.php` | Value Object email с валидацией |
| `PasswordHash` | `ValueObject/PasswordHash.php` | Хеш пароля: VO формата/равенства и API-константы длин; bcrypt — порт `PasswordHasherInterface` → `BcryptPasswordHasher` (10.27) |
| `Role` | `ValueObject/Role.php` | Роль (user/admin) через RoleEnum |
| `UserRepositoryInterface` | `Repository/UserRepositoryInterface.php` | Интерфейс репозитория |

**Бизнес-правила:**
- Уникальность email
- Роли: `user`, `admin`
- Блокировка через `isActive`
- Пароль создаётся и проверяется через порт `PasswordHasherInterface` (Application) → `BcryptPasswordHasher` (Infrastructure, 10.27); cost — параметр `password.bcrypt_cost` (13), общий с guarded `security.password_hashers` (`%password.bcrypt_cost%`). `User::verifyPassword()` удалён; VO `PasswordHash` хранит только формат/`equals` и API-константы длин.
- Вход bcrypt — максимум 72 байта (`PasswordHash::BCRYPT_MAX_BYTES`): создание аккаунта (`hash()`, adapter) отклоняет более длинный plain с 422, логин **не** ограничен, чтобы существующие хеши продолжали работать (review-15), а `verify()` — сырой `password_verify` без капов; NUL-байт отклоняется в обоих путях (создание — `InvalidArgumentException` до `ValueError`, логин — DTO-валидация 422)

**Асимметрия ответов по состоянию аккаунта (fwd-31, исключение из политики D7).** На логине неактивный аккаунт отвечает **403** со стабильным `User account is deactivated` — вы предъявили настоящие учётные данные, значит заслужили объяснение. Для уже выданного bearer-токена неактивный или удалённый аккаунт отвечает **401** `User not found`: файрвол `api` stateless, поэтому `UserProvider::loadUserByIdentifier()` перечитывает пользователя на каждом запросе, и заблокированный должен выглядеть как отсутствующий — иначе 401 стал бы оракулом перечисления аккаунтов для держателя токена. Проверка стоит в обоих методах провайдера, но боевой путь — именно `loadUserByIdentifier` (`refreshUser` зовут только сессионные файрволы, которых в проекте нет). Это «отзыв при следующем чтении», а не мгновенный: in-flight запросы не прерываются.

**Принятое исключение: `User` реализует security-интерфейсы (10.15).** Сущность домена
реализует `UserInterface` и `PasswordAuthenticatedUserInterface`, а не отдельный
Infrastructure-адаптер — то есть домен зависит от `symfony/security-core`. Это связка с
вендором, а не с нашим Infrastructure (в отличие от исключения про Doctrine-типы): тем же
классом пользуются `UserProvider::loadUserByIdentifier()` (отдаёт сущность в Lexik) и
`password_hashers` в `security.yaml`, где `App\Domain\User\Entity\User` — ключ фабрики
хешеров (bcrypt/13 через `%password.bcrypt_cost%`, гард `SecurityConfigTest`; сам
`src` ходит через `BcryptPasswordHasher`, 10.27). Сущность в сессию не сериализуется —
почему, разобрано выше в fwd-31.
Триггер пересмотра: второй файрвол (сессионный), либо не-парольная аутентификация, либо
второй security-субъект — тогда `User` перестаёт быть субъектом и появляется адаптер в
Infrastructure.

### Collection (`src/Domain/Collection/`)

| Компонент | Путь | Описание |
|-----------|------|----------|
| `Collection` | `Entity/Collection.php` | Коллекция (id, ownerId, name, theme, description, image) |
| `CollectionField` | `Entity/CollectionField.php` | Динамическое поле (id, collection, name, type, slotIndex) |
| `CollectionId` | `ValueObject/CollectionId.php` | Бинарный UUID |
| `CollectionName` | `ValueObject/CollectionName.php` | Название коллекции |
| `Theme` | `ValueObject/Theme.php` | Тема (Books, Games, Movies, Drinks) |
| `FieldType` | `ValueObject/FieldType.php` | Тип поля (text, number, date, bool) |
| `FieldName` | `ValueObject/FieldName.php` | Название поля |
| `OwnerId` | `Common/ValueObject/OwnerId.php` | ID владельца (бинарный UUID); лежит в `Domain\Common`, а не в `Domain\Collection`, потому что им пользуются `Collection`, `Like`, `Comment` и `Item` — иначе fwd-5 убрал бы одну междоменную связь и создал бы пять (review-6, fwd-5) |
| `CollectionFieldRepositoryInterface` | `Repository/CollectionFieldRepositoryInterface.php` | Интерфейс репозитория |

**Владение (fwd-5).** `Collection.owner` — не ассоциация, а колонка `owner_id BINARY(16)`
с аксессором `getOwnerId(): OwnerId`. FK на `users(id)` с `ON DELETE CASCADE` сохранён
в схеме, но объявлен вручную в базовой миграции: ORM о нём не знает, поэтому
`doctrine:schema:update` его снёс бы. Домен `Collection` больше не зависит от `User`.

**Бизнес-правила:**
- Каждая коллекция принадлежит одному пользователю (owner)
- Поля имеют порядок через `slotIndex`; максимум 3 поля на тип via
  `SlotLimits::MAX_SLOTS_PER_TYPE`, то есть не более 12 пар (type, slot) на коллекцию:
  4 типа × 3 слота. Отдельной константы-потолка полей в коде нет: прежнее правило про
  «100 полей» ссылалось на константу, которой никогда не существовало (10.15)
- UNIQUE `(collection_id, field_type, slot_index)` — per-type слот-уникальность
- Темы: Books, Games, Movies, Drinks
- **Стек `CollectionField` (сущность, репозиторий, VO, миграция) — дормантный задел:** ни один Application-сервис или `/api`-роут его не использует (CRUD полей не реализован); правила про `slotIndex`/UNIQUE описывают схему, а не текущий API. Айтемы хранят слоты по фиксированной паре (type, slot) из `SlotLimits`, поля коллекции в этот путь не задействованы

### Item (`src/Domain/Item/`)

| Компонент | Путь | Описание |
|-----------|------|----------|
| `Item` | `Entity/Item.php` | Айтем (id, collection, name, 12 typed slots: text/num/date/bool × 1-3) |
| `ItemId` | `ValueObject/ItemId.php` | Бинарный UUID |
| `ItemNotFoundException` | `Exception/ItemNotFoundException.php` | `withId(ItemId)` — паттерн CollectionNotFoundException |
| `ItemRepositoryInterface` | `Repository/ItemRepositoryInterface.php` | Интерфейс репозитория (`save`, `remove`, `findById`, `findByCollectionId`, `findByOwnerId`)

**Бизнес-правила:**
- Слоты типизированы и фиксированы: `Item.{type}_{slot}` для (type, slot 1..3)
- Поле CollectionField (type, slot) maps 1:1 на слот Item
- Имя айтема — простая строка, санитизируется (trim, control-символы, whitelist)
- Лимит слотов общий: `SlotLimits::MAX_SLOTS_PER_TYPE` (Domain/Common) на тип и
  `SlotLimits::MAX_SLOTS_PER_ITEM = 12` на айтем (структурный: все пары тип×слот);
  тегов на айтем — `Item::MAX_TAGS_PER_ITEM = 20` (продуктовый, review-14). Оба
  ограничения проверяются DTO (`Assert\Count`), не доменом: доменные `Assert\*`
  инертны, валидатор работает только на DTO в `deserializeAndValidate`

### Tag (`src/Domain/Tag/`)

| Компонент | Путь | Описание |
|-----------|------|----------|
| `Tag` | `Entity/Tag.php` | Глобальный тег (id, name, createdAt, updatedAt); имя иммутабельное |
| `TagId` | `ValueObject/TagId.php` | Бинарный UUID |
| `TagName` | `ValueObject/TagName.php` | Имя тега (нормализация, длина 2..30) |
| `TagRepositoryInterface` | `Repository/TagRepositoryInterface.php` | Интерфейс репозитория (`save`, `remove`, `findById`, `findByName`, `getOrCreateMany`) — bulk-get-or-create, 10.16 |

**Бизнес-правила:**
- Теги глобальные (без владельца), переиспользуются между пользователями
- Уникальность `name` регистронезависима (UNIQUE + коллация `utf8mb4_0900_ai_ci`); хранится регистр первого ввода
- `TagName`: trim, strip control-символов, collapse whitespace, длина 2..30, whitelist как у `FieldName`
- Связь с Item — many-to-many через `item_tags` (оба FK `ON DELETE CASCADE`)

### Like (`src/Domain/Like/`)

| Компонент | Путь | Описание |
|-----------|------|----------|
| `Like` | `Entity/Like.php` | Отметка «нравится» (id, ownerId, item, createdAt); **owner** — колонка `owner_id` (FK `ON DELETE CASCADE` объявлен вручную в миграции, ORM-ассоциации нет), **item** — `ManyToOne` с `ON DELETE CASCADE` |
| `LikeId` | `ValueObject/LikeId.php` | Бинарный UUID |
| `LikeRepositoryInterface` | `Repository/LikeRepositoryInterface.php` | Интерфейс репозитория (`save`, `remove`, `findById`, `findByOwnerAndItem`, `findByItemId`, `findByOwnerId`, `findAll` — аудит-список, 7.6, `countByItemId`) |

**Бизнес-правила:**
- Один лайк на пару (пользователь, айтем): UNIQUE `uniq_like_owner_item(owner_id, item_id)`; двойной лайк → `UniqueConstraintViolation`
- `idx_like_item(item_id)` — списки лайков айтема; `idx_like_created(created_at, id)` — глобальный аудит-список (7.6, `ORDER BY created_at DESC, id DESC` без filesort); `idx_like_owner(owner_id, created_at, id)` — «свои» лайки (`WHERE owner_id ORDER BY created_at, id`). UNIQUE `uniq_like_owner_item` покрывает только фильтр по `owner_id`, сортировку он обслужить не может, поэтому отдельный owner-индекс нужен — зеркало `idx_comment_owner`
- Удаление айтема/пользователя каскадно удаляет лайки

### Comment (`src/Domain/Comment/`)

| Компонент | Путь | Описание |
|-----------|------|----------|
| `Comment` | `Entity/Comment.php` | Комментарий (id, ownerId, item, content, createdAt, updatedAt); **owner** — колонка `owner_id` (FK `ON DELETE CASCADE` объявлен вручную в миграции, ORM-ассоциации нет), **item** — `ManyToOne` с `ON DELETE CASCADE` |
| `CommentId` | `ValueObject/CommentId.php` | Бинарный UUID |
| `CommentContent` | `ValueObject/CommentContent.php` | Markdown-текст (длина 1..3000; нормализация `\r\n`→`\n`, strip control-символов кроме `\n`/`\t`, trim краёв; внутренние пробелы/переносы сохраняются) |
| `CommentRepositoryInterface` | `Repository/CommentRepositoryInterface.php` | Интерфейс репозитория (`save`, `remove`, `findById`, `findAll` — аудит-список, 7.6, `findByItemId`, `findByOwnerId`, `countByItemId`, `countByOwnerId`) |

**Бизнес-правила:**
- Один пользователь может комментировать айтем многократно — **UNIQUE нет**
- Индексы композитные под сортировку: `idx_comment_item(item_id, created_at, id)` и `idx_comment_owner(owner_id, created_at, id)` → индекс обслуживает `ORDER BY created_at, id` без filesort (`id` указан явно; InnoDB добавляет PK и так); `idx_comment_created(created_at, id)` — глобальный админ-аудит-список (7.6)
- Правка `changeContent()` + `touch()`: `updatedAt` меняется, no-op при нормализованно равном контенте
- Удаление айтема/пользователя каскадно удаляет комментарии
- Контент хранится как есть (markdown); рендеринг/экранирование — забота фронтенда

## Связи

```
User 1 ──── * Collection
Collection 1 ──── * CollectionField
Collection 1 ──── * Item
Item * ──── * Tag   (item_tags)
User 1 ──── * Like
Item 1 ──── * Like   (UNIQUE owner_id + item_id)
User 1 ──── * Comment
Item 1 ──── * Comment
```

**Про три ребра от `User` (fwd-5b).** `Collection`/`Like`/`Comment` хранят владельца
колонкой `owner_id BINARY(16)`, а не ORM-ассоциацией: сущности отдают
`getOwnerId(): OwnerId`, а FK на `users(id) ON DELETE CASCADE` объявлен вручную в
миграции, потому что ORM о нём не знает. Поэтому эти три ребра — та же доменная связь,
выраженная колонкой, а не `ManyToOne`: на диаграмме они нарисованы одной нотацией с
ассоциациями ради читаемости. Остальные рёбра
(`Collection → CollectionField/Item`, `Item → Tag/Like/Comment`) — настоящие ассоциации
Doctrine. Подробности: «Владение (fwd-5)» в разделе `Collection` и «Доменные сущности»
для `Like`/`Comment`.

## Application Services

| Сервис | Путь | Use Case |
|--------|------|----------|
| `RegistrationService` | `src/Application/User/Service/RegistrationService.php` | Регистрация пользователя |
| `AuthenticationService` | `src/Application/User/Service/AuthenticationService.php` | Аутентификация (login), JWT |
| `UserService` | `src/Application/User/Service/UserService.php` | Админка пользователей (7.1–7.4): `listUsers` (пагинация), `getById` (404), `update` — блок/разблок и смена роли одним методом, идемпотентно по состоянию (повторный блок всё равно flush'ит и трогает `updatedAt`), с гвардами self-action/last-admin, `deleteUser` (каскад + очистка индекса). С 10.6 обе операции идут в `uow->transactional()`: цель перечитывается под блокировкой строки (`findByIdForUpdate`), а last-admin проверяется эксклюзивным чтением (`countByRoleExclusively`, `FOR UPDATE` по индексу `idx_user_role`) — иначе два параллельных снятия админа видели «двух админов» и оставляли ноль |
| `TagService` | `src/Application/Tag/Service/TagService.php` | `resolveByNames` — нормализация/дедуп имён, найти-или-создать тег (flush у вызывающего); `listTags` — список/поиск по подстроке (ci) |
| `ItemService` | `src/Application/Item/Service/ItemService.php` | CRUD айтемов + списки; слоты через `ItemSlotMapper`, теги через `TagService`; create/update в `uow->transactional()`, delete — remove+flush |
| `ItemSlotMapper` | `src/Application/Item/Service/ItemSlotMapper.php` | Коэрсия `{type, slot, value}` → слоты Item: date ISO-8601 (Z/милли/микро, UTC-нормализация), number→float, bool, text; `null` очищает слот |
| `CollectionService` | `src/Application/Collection/Service/CollectionService.php` | CRUD коллекций; `listAll`/`listByOwnerId` (пагинация); после `flush()` пишет индекс-документ коллекции и делает fan-out переименования (6.5). Коллекция правится по name/theme/description/image; в PATCH отсутствующий ключ означает «не менять», явный `null` очищает `description`/`image` (10.5, presence-флаги DTO). CRUD полей (`CollectionField`) не реализован, стек полей пока задел (см. раздел `Collection` выше) |
| `LikeService` | `src/Application/Like/Service/LikeService.php` | Лайки: `like`/`unlike` (идемпотентно), `isLikedBy`, `getById`, `countByItem`, `listByItem`, `listByOwner`, `listAll` (админ-аудит, 7.6), `removeLike` (админский путь), `toDTO`/`toDTOList`. `like` делегирует `LikeRepositoryInterface::likeOrGet` — атомарный upsert, коммитит сам, `flush` не нужен (10.3a); `toggle` удалён как мёртвый код. `unlike`/`removeLike` — по-прежнему `remove` + `uow->flush()` |
| `CommentService` | `src/Application/Comment/Service/CommentService.php` | Комментарии: `create`, `getById` (`?Comment` → 404), `changeContent` (no-op без flush), `delete`, `listByItem`/`listByOwner`, `listAll` (админ-аудит, 7.6), `countByItem`/`countByOwner`, `toDTO`/`toDTOList`; авторизация — на контроллере (5.5) |
| `SearchService` | `src/Application/Search/SearchService.php` | `searchItems`/`searchCollections` — чтение из движка через `SearchReaderInterface` (не fail-open), фильтры owner/collection_id/tags (AND)/theme (6.6) |

**Транзакции:** `UnitOfWorkInterface` (`src/Application/Common/Transaction/`) — `flush()` и `transactional(callable): mixed` (граница транзакции на уровне Application). Реализация `DoctrineUnitOfWork` (`src/Infrastructure/Common/Transaction/`) делегирует `EntityManager::wrapInTransaction`. ItemService create/update обёрнуты в `transactional()`; `getOrCreateMany` (bulk: ordinal-map, multi-row ODKU, locking re-read/гидратация) делит DBAL-соединение EM → атомарность тегов+item (10.16); вложенные вызовы безопасны (savepoints). `UserService::update`/`deleteUser` тоже в `transactional()` (10.6): внутри цель перечитывается `findByIdForUpdate()` (refresh + `FOR UPDATE` на её строке), а last-admin гвард считает админов эксклюзивным чтением `countByRoleExclusively()` — это `SELECT id … WHERE role = 'admin' ORDER BY id FOR UPDATE`, обслуживаемый индексом `idx_user_role`. Без индекса MySQL под REPEATABLE READ лочил бы все строки и гэпы таблицы, блокируя регистрации на время админской транзакции.

**Трансляция уникальности (10.3b).** Оба метода UoW ловят DBAL `UniqueConstraintViolationException` и бросают `App\Application\Exception\ConflictException` с исходным исключением в `previous`; прочие DBAL-ошибки идут как есть, кроме `LockWaitTimeoutException` и `DeadlockException` — с 10.6 они тоже становятся `ConflictException` («Concurrent modification, retry»), потому что означают проигранную гонку за блокировку, а не сбой сервера. Причина: ORM не оборачивает нарушение ключа (оно вылетает из `BasicEntityPersister` и минует `UnitOfWork::commit()`, который превращает в `OptimisticLockException` только неудачный commit), а Application-слою нельзя импортировать DBAL. Достижимые через flush ограничения сегодня — `users.email`, `tags.name`, `likes.(owner_id, item_id)`, дормантный `collection_fields.(collection_id, field_type, slot_index)`. Трансляция сама по себе не выбирает HTTP-статус: регистрация мапит `ConflictException` в `UserAlreadyExistsException` → 409, админские `PATCH`/`DELETE /api/admin/users/{id}` — в 409 «Concurrent modification, retry» (10.6), остальные коллизии остаются 500, пока не получат свой маппинг. Нарушение на commit (будущий deferred-констрейнт) не является `UniqueConstraintViolationException` и проходит без трансляции. После неудачного flush EM закрыт, поэтому повторить операцию на том же инстансе нельзя — остаётся только маппинг в доменную ошибку.

**DTO:**
- `RegisterUserDTO` — name, email, password
- `CreateUserDTO` — name, email, password, `?role` (`Assert\Choice` user|admin; мусор → 422, не 500) — админское создание (7.3)
- `UpdateUserDTO` — `?is_active`, `?role` (`Assert\Choice`); `hasChanges()` (пустое тело → 422) — `PATCH /api/admin/users/{id}` (7.2/7.4)
- `UserDTO` — id, name, email, role, is_active, timestamps (без хеша пароля) — админский список (7.1)
- `LoginUserDTO` — email, password
- `LoginResult` — accessToken, tokenType, expiresIn, user
- `CreateItemDTO` / `UpdateItemDTO` — name, tags, slots `array<ItemSlotDTO>`; обновление: теги replace по TagId, слоты частично (`null` очищает)
- `ItemDTO` — id, name, tags `array<TagDTO>`, слоты только заполненные, collection_id, timestamps (ATOM)
- `ItemSlotDTO` — type, slot (1..`SlotLimits::MAX_SLOTS_PER_TYPE`), value
- `TagDTO` — id, name
- `LikeDTO` — id, owner_id, owner_name, item_id, item_name, created_at (ATOM)
- `CommentDTO` — id, owner_id, owner_name, item_id, item_name, content, created_at, updated_at (ATOM)
- `CommentRequestDTO` — content (Application/Comment/DTO; тонкий, валидация в `CommentContent` → 422) 
- `ItemDetailDTO` — `ItemDTO::toArray()` + likes_count, comments_count, liked_by_me (только `GET /api/items/{id}`)

`owner_name` в `LikeDTO` и `CommentDTO` — `?string` (fwd-5): после перехода владения
на колонку имя владельца резолвится отдельным батчем
(`UserRepositoryInterface::findNamesByIds()`), и отсутствие строки представимо
впервые. FK на `users(id)` гарантирует, что на реальных данных `null` не бывает,
так что ни один ответ не меняется.

`item_name` в `LikeDTO`/`CommentDTO` — `string` (7.6), не `?string`: читается
прямо из айтема, который `withAll()` уже джойнит на всех read-путях, поэтому
лишнего запроса нет и `null` непредставим. Поле появилось ради админского
аудит-списка, но аддитивно присутствует и в by-item/by-owner ответах.

## Авторизация

Авторизация в проекте **не централизована**, и это важно понимать перед чтением
любой строки про «права». Механизмов три, и стратегия из третьего относится
только к одному из них.

| Механизм | Где живёт | Что покрывает |
|----------|-----------|------------|
| Voter через `AccessDecisionManager` | `SocialContentVoter` | `SOCIAL_EDIT` / `SOCIAL_DELETE` для `Comment` и `Like` — решение по атрибуту над загруженной сущностью |
| `canManage` / `denyUnlessCanManage` | `AbstractApiController` | owner-or-admin для **всех** мутаций айтемов и коллекций — делегат к `OwnerAccess::isOwnerOrAdmin()` (fwd-14 → fwd-5); сравнение сырых id, **вне** ADM |
| `access_control` через `AccessDecisionManager` | `config/packages/security.yaml` | гейт по URL+method — `IS_AUTHENTICATED_FULLY` / `PUBLIC_ACCESS` / `IS_AUTHENTICATED_REMEMBERED`; никакой бизнес-логики |

**Админский неймспейс `/api/admin/*`** (7.1–7.6) не заводит четвёртого механизма:
`security.yaml` не содержит отдельного правила для него, поэтому роуты попадают под
catch-all `^/api → IS_AUTHENTICATED_FULLY` (только аутентификация), а роль проверяет
`#[IsGranted('ROLE_ADMIN')]` на каждом экшене — это тот же ADM-путь с атрибутом
`IS_GRANTED` (role voter). Инвариант «каждый админский роут защищён» держит
`AdminGuardTest`: он читает `RouterInterface::getRouteCollection()`, берёт все пути `/api/admin` и требует
`IsGranted ROLE_ADMIN` на методе или классе — новый админский экшен без атрибута
краснит тест на коммите, любым HTTP-методом.

**Все мутации коллекций и айтимов — owner-or-admin через один предикат**
(`OwnerAccess::isOwnerOrAdmin()`, fwd-5; до него был `User::isOwnerOrAdminOf()`,
fwd-14). Предикат живёт в Infrastructure, а не в `Domain\User`, потому что
сравнивает залогиненного пользователя с сырым `OwnerId`, а сущности больше не
носят загруженного владельца — перенести его в домен значило бы снова
инвертировать зависимость. **Исключений нет** (fwd-33 закрыл последнее):
`PATCH /api/collections/{id}` был owner-only инлайном, хотя
`artifacts/prd-taskflow-ru.md:114` уже требовал «Администратор может
модифицировать коллекцию любого пользователя», и после fwd-32 админ мог удалить
чужую коллекцию, но не переименовать её. Новый код не должен писать
owner-сравнение инлайн — путь через `denyUnlessCanManage()`.

**Три механизма — три разных вопроса, а не три способа сделать одно и то же.**
Voter отвечает «как этот атрибут правится для этой сущности», `denyUnlessCanManage` —
«владелец ли ты (или админ)», `access_control` — «кому вообще открыт этот URL».
Поэтому стратегия ADM на owner-or-admin не влияет: тот идёт мимо неё, и смешивать
пути значило бы вернуть `OwnerId` в `Domain\User` — инверсию, которую убрал fwd-5.
Эндпоинты «свой-при-создании» (`POST` коллекции, лайка, комментарий) отдельной
проверки не требуют: владелец там тождественен вызывающему по построению.

**Гостевые чтения (fwd-7 + этап 6).** Восемь чтений открыты анониму через
`PUBLIC_ACCESS` в `security.yaml`: `GET /api/items/{id}`, `GET /api/items/{id}/likes`,
`GET /api/items/{id}/comments`, `GET /api/collections/{id}/items`,
`GET /api/collections` и `GET /api/collections/{id}` — шесть из них открыл fwd-7
(story 37), а `GET /api/search/items` и `GET /api/search/collections` стали
публичными вместе с поиском на этапе 6 (story 38). `HEAD` перечислен рядом с `GET`
в каждом правиле: роутер отдаёт HEAD с GET-роута, а matcher сравнивает сырой метод
без свёртки. Остальные ресурсные пути `/api` требуют токена: «свои» списки
(`GET /api/items`, `/api/likes`, `/api/comments`, `/api/tags`) и все мутации айтемов,
коллекций и соцконтента падают в catch-all `^/api → IS_AUTHENTICATED_FULLY`,
`/api/logout` закрыт собственной строкой. Вне этого — публичные по замыслу
`POST /api/register`, `POST /api/login` и документация `/api/doc*`. Гость и «свой»
список — разные вещи: список по id открыт, список «моё» нет.

Гостевой доступ **не** симметричен по query-параметрам: `GET /api/collections?owner={uuid}`
гостю отвечает 200, а без `owner` — 400 (список «своих» ему недоступен); `GET /api/items?owner={uuid}`
гостю отвечает 401, потому что этот маршрут вообще не публичный. `liked_by_me` у
гостя — `false`, а не 401: деталь айтема читается без идентичности.


**Стратегия `access_decision_manager` — `unanimous`, задана явно (fwd-15).**
Без явной строки бандл молча берёт `AffirmativeStrategy`
(`AccessDecisionManager.php:49`), а при affirmative первый же GRANT другого
вотера перебивает DENY — то есть будущий вотер молча открыл бы редактирование
лайка. `unanimous` возвращает `false` на первом DENY
(`UnanimousStrategy.php:37`), поэтому такой DENY переживает чужой GRANT.
Отвергнутый abstain при этом **не** блокирует (блокирует только DENY), так
что вотер для другого домена может спокойно abstain'ить на социальных
атрибутах. `allow_if_all_abstain` намеренно не задан: дефолт `false` означает,
что «все воздержались» = «запрещено».

Стратегия **не** покрывает owner-or-admin проверки
(`OwnerAccess::isOwnerOrAdmin()`) — они идут мимо ADM. На фоне fwd-33 это больше
не расхождение, а разные механизмы: ADM отвечает за решения вида «атрибут/роль», а
владелец-или-админ — сравнение сырых id, и смешивать их в одном пути значило бы
тащить `OwnerId` в `Domain\User` обратно.

## Infrastructure

| Компонент | Путь | Описание |
|-----------|------|----------|
| `LoginController` | `src/Infrastructure/Api/Controller/LoginController.php` | POST /api/login |
| `AbstractApiController` | `src/Infrastructure/Api/Controller/AbstractApiController.php` | Базовый класс API-контроллеров: `deserializeAndValidate`, `createValidationErrorResponse` (тонкий делегат `unprocessable('Validation failed', …)` — литерал централизован в нём, форма байт-в-байт равна прямому вызову), `toArrayPayload`, `findItemOrNull`, `parsePagination`, хелперы конвертов ошибок (`errorResponse`, `unauthorized`, `notFound`, `forbidden`, `badRequest`, `unprocessable`, `conflict`), `canManage` + `denyUnlessCanManage` (бросает `AccessDeniedException`; owner-or-admin для айтемов **и коллекций**; соцконтент — через Voter + `denyAccessUnlessGranted`), `getUserOrThrow` (10.12: сужает залогиненного до `User`, иначе `UnauthorizedHttpException` → голый 401-конверт; 17 прежних инлайн-`if`-веток убраны, `unauthorized()` остаётся для двух других случаев: логин (401 с `message`) и поисковые отказы `?owner=me` без токена (гостевой фильтр, не identity guard) — оба не про отсутствие сессии в защищённом экшене) |
| `LogoutController` | `src/Infrastructure/Api/Controller/LogoutController.php` | POST /api/logout |
| `RegistrationController` | `src/Infrastructure/Api/Controller/RegistrationController.php` | POST /api/register |
| `CollectionController` | `src/Infrastructure/Api/Controller/CollectionController.php` | CRUD коллекций; **все мутации — owner-or-admin через `denyUnlessCanManage`** (fwd-33 закрыл последнее исключение, `PATCH` больше не owner-only); `GET /api/collections` и `GET /api/collections/{id}` — гостевые чтения (fwd-7; матрица — в разделе «Авторизация»); `?owner={uuid}` (чужие коллекции, двоичный UUID через `IDENTITY`) доступен гостю, без `owner` гость получает 400; non-scalar `?owner` (`?owner[]=x`) returns 400 with the API envelope (fwd-25); `ApiExceptionSubscriber` мини-этапа 5A не перемапливает 400 на query-параметрах. Доменный `\InvalidArgumentException` из `create`/`update` (построение `CollectionName`/`Theme`) ловится узким `try` вокруг вызова сервиса → **422** `Invalid content` (review-18); `OwnerId::fromBytes` (с 10.12 — через `OwnerAccess::ownerIdOf`) вынесен **до** `try`, потому что битые байты пользователя — это 500, а не клиентская ошибка |
| `ItemController` | `src/Infrastructure/Api/Controller/ItemController.php` | CRUD айтемов + списки: `POST /api/collections/{id}/items`, `GET /api/collections/{id}/items` и `GET /api/items` (свои, либо чужие при `?owner={uuid}`, 7.5) с фильтрами `?name` (LIKE, ci) и `?tags[]` (AND), `GET/PATCH/DELETE /api/items/{id}`. `GET /api/items/{id}` и `GET /api/collections/{id}/items` — гостевые чтения (fwd-7; матрица — в разделе «Авторизация»); `GET /api/items` и `?owner` на нём — только аутентифицированные, гость 401 (в отличие от публичного `collections?owner`); запись — владелец+админ; слоты/теги `\InvalidArgumentException` из домена → **422** (`create`/`update` ловят его и отвечают `unprocessable('Invalid content')`, `ItemController:249,321`; до review-14 этот же путь уже давал 422, но без DTO-границ). `GET /api/items/{id}` отдаёт `ItemDetailDTO` (+`likes_count`/`comments_count`/`liked_by_me`; у гостя `liked_by_me` = `false`). Карта ошибок (5.9, единая через хелперы): **нет токена → 401 на «своих» списках и мутациях**, гостевые чтения отвечают 200; id/не найдено → 404, не автор/не админ → 403, битый JSON или `limit`/`offset` → 400, семантически невалидный контент (слот/дубль пары `(type, slot)`/пустой PATCH) → 422. Не-скалярный query-параметр (`?name[]=x`, `?tags=x`, `?limit[]=1`) отдаёт 400 нашим конвертом — чтение идёт через сырой массив `$request->query->all()`, потому что `InputBag::get()` бросает фреймворковый `BadRequestException` (fwd-25); `ApiExceptionSubscriber` мини-этапа 5A не перемапливает 400 на query-параметрах |
| `LikeController` | `src/Infrastructure/Api/Controller/LikeController.php` | Лайки: `POST`/`DELETE /api/items/{id}/likes` (идемпотентно, `{likes_count}`), `GET /api/items/{id}/likes` (пагинация), `GET /api/likes` (свои, пагинация), `DELETE /api/likes/{id}` — автор или админ (PRD 118) |
| `CommentController` | `src/Infrastructure/Api/Controller/CommentController.php` | Комментарии: `POST`/`GET /api/items/{id}/comments`, `GET /api/comments` (свои), `PATCH`/`DELETE /api/comments/{id}` и вложенный `DELETE /api/items/{itemId}/comments/{id}` — автор или админ (PRD 117). Карта ошибок: id → 404, контент → 422, тело → 400 (`CommentRequestDTO` в Application) |
| `Admin\UserController` | `src/Infrastructure/Api/Controller/Admin/UserController.php` | Админка пользователей (7.1–7.4): `GET /api/admin/users` (список, пагинация), `POST /api/admin/users` (создание, опц. `role`), `PATCH /api/admin/users/{id}` (`{is_active}`/`{role}`, идемпотентно), `DELETE /api/admin/users/{id}` (каскад + очистка индекса). Каждый экшен — `#[IsGranted('ROLE_ADMIN')]`; инварианты last-admin/self-action |
| `Admin\CommentController` | `src/Infrastructure/Api/Controller/Admin/CommentController.php` | `GET /api/admin/comments` (7.6) — сквозной аудит-список комментариев, новейшие первыми, `IsGranted ROLE_ADMIN` |
| `Admin\LikeController` | `src/Infrastructure/Api/Controller/Admin/LikeController.php` | `GET /api/admin/likes` (7.6) — сквозной аудит-список лайков, новейшие первыми, `IsGranted ROLE_ADMIN` |
| `DoctrineUserRepository` | `src/Infrastructure/User/Repository/DoctrineUserRepository.php` | Реализация репозитория User; `findNamesByIds()` — батч-выборка отображаемых имён по списку id (fwd-5), один запрос на страницу лайков/комментариев вместо одного на строку |
| `OwnerAccess` | `src/Infrastructure/Security/OwnerAccess.php` | Единственный предикат owner-or-admin (fwd-5, заменил `User::isOwnerOrAdminOf()`). Сравнивает id побайтно, admin-шорткат — здесь; пользуются `AbstractApiController` и `SocialContentVoter`. С 10.12 здесь же `ownerIdOf(User)` — единственная точка конверсии «залогиненный → `OwnerId`» (5 прежних копий в контроллерах убраны; `User::ownerId()` отклонён — сущность не должна носить словарь владения, инверсия fwd-5) |
| `AuthThrottle` | `src/Infrastructure/Security/AuthThrottle.php` | Троттлинг `login`/`register` (review-13): три лимитера, нормализация email, fail-open, `Retry-After`; бросает `TooManyRequestsHttpException` |
| `BcryptPasswordHasher` | `src/Infrastructure/Security/BcryptPasswordHasher.php` | Native-адаптер порта `PasswordHasherInterface` (10.27): `hash`/`verify`/`needsRehash`; cost — параметр `password.bcrypt_cost`; `hash()` применяет правила plain (min 8/NUL/≤72 байт), `verify()` — сырой `password_verify` без капов (legacy >72 байт); ADR-0005 |
| `DoctrineCollectionFieldRepository` | `src/Infrastructure/Collection/Repository/DoctrineCollectionFieldRepository.php` | Реализация репозитория CollectionField |
| `DoctrineTagRepository` | `src/Infrastructure/Tag/Repository/DoctrineTagRepository.php` | Реализация репозитория Tag; `getOrCreateMany` — bulk: ordinal-map по коллации `utf8mb4_0900_ai_ci`, multi-row ODKU, locking re-read и гидратация (2 statements существующие, 4 с новыми); `search` — подстрока `LIKE` (ci, wildcards-escaped), `ORDER BY name` |
| `TagController` | `src/Infrastructure/Api/Controller/TagController.php` | `GET /api/tags` — список/поиск тегов (?search ci-подстрока, ?limit, ?offset); auth-only, bare `TagDTO[]`; non-scalar `?search` returns 400 with the API envelope (fwd-25); `ApiExceptionSubscriber` мини-этапа 5A не перемапливает 400 на query-параметрах |
| `DoctrineItemRepository` | `src/Infrastructure/Item/Repository/DoctrineItemRepository.php` | Реализация репозитория Item; все read-методы JOIN FETCH `i.collection` (final-сущности не проксируются ORM 3) — owner с fwd-5 не джойнится, это колонка; фильтр по владельцу — `collection.ownerId` с бинарным биндингом; теги (to-many LAZY) **не** джойнятся — `leftJoin` раздувает строки и ломает пагинацию, вместо этого `initializeTags()` делает второй запрос по id страницы (fwd-6): чтение стоит не более двух запросов вместо одного на айтем |
| `UserProvider` | `src/Infrastructure/Security/UserProvider.php` | Symfony Security user provider |
| `SocialContentVoter` | `src/Infrastructure/Security/Voter/SocialContentVoter.php` | Модерация соц. контента: `SOCIAL_EDIT`/`SOCIAL_DELETE` для `Comment`/`Like`, автор или админ; `Like`+`SOCIAL_EDIT` запрещён всем. Регистрируется autoconfigure (тег `security.voter`). Требует лишь `getOwnerId()` на субъекте — гидрировать владельца не нужно (до fwd-5 репозитории JOIN FETCH'или `owner`). Отказ конвертируется `ApiExceptionSubscriber` в 403-конверт (ручных JSON-403 в контроллерах нет; `LoginController:125` «аккаунт деактивирован» — бизнес-факт, остаётся ручным) |
| `JwtAuthenticationFailureSubscriber` | `src/Infrastructure/Api/EventSubscriber/JwtAuthenticationFailureSubscriber.php` | Единый 401-конверт для трёх путей отказа Lexik (`JWT_NOT_FOUND`/`JWT_INVALID`/`JWT_EXPIRED`): `{error: 'Unauthorized', message: <текст Lexik>}`, заголовок `WWW-Authenticate: Bearer` сохраняется. Два пути из трёх не доходят до `kernel.exception` (аутентификатор возвращает готовый `Response`), поэтому это единственная точка покрытия всех трёх |
| `ApiExceptionSubscriber` | `src/Infrastructure/Api/EventSubscriber/ApiExceptionSubscriber.php` | Единый конверт для `/api`-ошибок на `kernel.exception`, приоритет **-10** (после security-`ExceptionListener` (1) и `logKernelException` (0), до рендера страницы ошибки (-128); ответ останавливает распространение через `setResponse()`). `AccessDeniedHttpException` → 403-конверт (generic, без `getMessage()`); `UnauthorizedHttpException` → голый 401-конверт без `message` (10.12, путь `getUserOrThrow`; challenge-заголовок не переносится); `TooManyRequestsHttpException` → 429-конверт с `Retry-After`; прочий `HttpExceptionInterface` и уже отвеченные события — no-op; остальное → голый 500-конверт без `message` и без своего лога (логирует фреймворк). Только пути `^/api`, кроме `/api/doc*` (документация сохраняет фреймворковое поведение) |
| `ClockInjectListener` | `src/Infrastructure/Doctrine/Listener/ClockInjectListener.php` | Автоинъекция Clock в сущности |
| `MonologBundle` | `config/packages/monolog.yaml` | Логирование (5.32): каналы `app`/`deprecation`/`request`, обработчики по окружениям (dev — файл + stderr, prod — JSON в stderr, test — null); необработанные исключения приходят в `request` |

**Контракт ошибок API (мини-этап 5A):**
- Канонический конверт — `{error, message?, details?}`. `401` от файрвола/Lexik и от логина идёт с `message`; `401` identity-guard'а (10.12, `getUserOrThrow`) — голый `{error: 'Unauthorized'}` без `message`, как и прежние 17 инлайн-ответов, которые он заменил. `403` — generic `{error: 'Forbidden', message: 'Forbidden'}` без деталей исключения, `429` — `{error: 'Too Many Requests', message: <текст guard'а>}` плюс заголовок `Retry-After`, `500` — голый `{error: 'Internal Server Error'}` без `message`.
- **`error` — всегда HTTP reason phrase статуса** (D10, PR-3): `400 Bad Request`, `401 Unauthorized`, `403 Forbidden`, `404 Not Found`, `409 Conflict`, `422 Unprocessable Entity`, `429 Too Many Requests`. Единственный исторический выброс (`'Validation failed'` в `error`) закрыт: 422 всегда `{error: 'Unprocessable Entity', message: <string>, details?: string[]}`, а `'Validation failed'` живёт в `message` DTO-валидационного пути (`createValidationErrorResponse()` — тонкий делегат `unprocessable('Validation failed', $errors)`, литерал централизован в нём, форма байт-в-байт равна прямому вызову).
- **`details` — человекочитаемый диагноз, не машинный enum** (D11, PR-3): формат `string[]`, стабильны структура и триггер (422/400), содержимое — английские авторские фразы. Запрещено в `details`: debug-лексика (`get_debug_type()`), неограниченное эхо пользовательского ввода (закрыты 8 + 1 мест в `Item`/`ItemSlotMapper`), дефолтные формулировки Symfony Validator (все `Assert\Length` в Application DTO несут `maxMessage`; доменные `Assert\*`-атрибуты инертны — валидатор вызывается только на DTO в `deserializeAndValidate`, поэтому их дефолты никогда не попадают в ответы). Разрешены как ограниченная диагностика: счётчики (`got %d chars`) и отклонённое enum-значение (`Invalid theme: {{ value }}` в `CreateCollectionDTO:23` — осознанное исключение: значение короткое и говорит клиенту, что именно отвергнуто).
- Приоритеты на `kernel.exception`: security-`ExceptionListener` (1) → `logKernelException` (0) → `ApiExceptionSubscriber` (-10) → `ErrorListener::onKernelException` (-128). Свой listener ставить только в интервал (-128, 1): раньше security — увидит исходный `AccessDeniedException`, позже — уже переписанный `AccessDeniedHttpException`.
- `setResponse()` останавливает распространение (`RequestEvent`), `setThrowable()` — нет. Поэтому уже отвеченные события (`getResponse() !== null`) и `HttpExceptionInterface` — no-op, иначе 500-конверт перекроет легитимный 401/403. Исключения из no-op перечислены явно и стоят **перед** ним: `AccessDeniedHttpException` → 403-конверт, `UnauthorizedHttpException` → голый 401-конверт (10.12, путь `getUserOrThrow`; challenge-заголовок не переносится — subscriber строит свежий ответ), `TooManyRequestsHttpException` → 429-конверт с `Retry-After`.
- `500` логирует только фреймворк (`logKernelException`, `['exception' => $throwable]`) — в канал `request`, не `app`. Свой лог в subscriber запрещён (двойная запись). Локальные `catch (\Throwable)` с ручным 500 запрещены — исключение обязано дойти до `kernel.exception`.
- **`400` и `422` различаются по стадии, а не по «плохости» тела** (10.4): `400` — тело не прочитано (`NotEncodableValueException` на `{`) или не совпало по типу (`NotNormalizableValueException`); `422` — тело прочитано, но не проходит правила, включая отсутствие обязательных аргументов конструктора DTO. `MissingConstructorArgumentsException` (сериализаторный `RuntimeException`, а не `UnexpectedValueException`) перехватывается в `deserializeAndValidate()` и превращается в `ValidationException` с `Missing required field: <name>` в `details` — поэтому `{}` на `POST /api/register`, `/api/login`, `/api/collections`, `/api/collections/{id}/items`, `/api/admin/users` даёт 422, а `PATCH` с `{}` — тот же 422 по `hasChanges()`. Широкий `catch (ExceptionInterface)` в контроллерах сознательно не используется: он затянул бы `MappingException`/`LogicException`/`CircularReferenceException` (баги сервера) в 400.

**Rate limiting (review-13).** Два неаутентифицированных write-эндпоинта защищены
`symfony/rate-limiter` (`config/packages/rate_limiter.yaml`): `login_account` (5/15 мин по
нормализованному email), `login_ip` (20/мин), `register_ip` (5/час). Логин имеет две оси,
потому что угрозы разные — подбор пароля ограничивается по аккаунту, сжигание CPU на
bcrypt-13 — по IP.

Списание идёт **после валидации DTO** (`AuthThrottle::checkLogin/checkRegistration` из
контроллеров), поэтому битый JSON остаётся 400/422, а ключ аккаунта берётся из валидированного
DTO. Отказ бросает `TooManyRequestsHttpException`, конверт строит
`ApiExceptionSubscriber` — отдельной веткой **перед** общим `HttpExceptionInterface`, иначе
429 ушёл бы фреймворковым рендером без конверта. `Retry-After` считается из
`RateLimit::getRetryAfter()`.

Хранилище: дефолтный `cache.rate_limiter` → `cache.app` → Redis. В `when@test` лимитеры
переключаются на `InMemoryStorage` (`storage_service`): пул не годится, потому что у каждого
пула есть тег `kernel.reset`, и счётчики вычищаются между запросами даже при
`disableReboot()`, то есть enforcement нечем доказать. Выключать лимитер в тестах
отвергнуто — тогда не проверяется реальный путь.

**Fail-open:** недоступное хранилище → запрос пропускается, пишется `warning`. Обратный выбор
превратил бы аварию Redis в аварию логина. Принятое ограничение: пока хранилище лежит,
защиты от подбора нет.

**IP-ключ.** `trusted_proxies` содержит `REMOTE_ADDR` (`config/packages/framework.yaml`), а
Symfony подставляет вместо него адрес каждого клиента — то есть доверены все. Поэтому nginx
**перезаписывает** `X-Forwarded-For` реальным `$remote_addr`
(`docker/nginx/default.conf`, пин — `NginxForwardedForConfigTest`); `$proxy_add_x_forwarded_for`
запрещён гардом, потому что приклеивает клиентское значение. За LB/CDN `$remote_addr` — адрес
балансировщика: для прода нужен `real_ip`, это записано как принятое ограничение.

**Логирование (5.32).** `symfony/monolog-bundle` ^3.11, `logger` → `monolog.logger` (канал `app`). Объявлены каналы `app`, `deprecation` и `request`; **необработанные исключения фреймворк пишет в `request`** (его `ErrorListener` получает логгер этого канала, а не `app`), поэтому ассерты на 500-лог в тестах вешаются на `monolog.logger.request`, а сервиса `monolog.logger.app` не существует. Обработчики по окружениям: `dev` — `main` в `var/log/dev.log` (debug) плюс оперативное зеркало в `php://stderr` (info, без каналов `event`/`deprecation`/`console`), `prod` — буферизованный handler с JSON-форматтером в stderr, `test` — `type: null`: suite не пишет логи, тесты прикрепляют `TestHandler`. Логи не коммитятся (`.gitignore` перекрывает `var/log` правилом ниже), а сам `var/log` — анонимный volume (`docker-compose.yml:11`), поэтому читать логи нужно из контейнера. 4xx-конверты наших контроллеров (`400`/`404`) строятся напрямую и до `kernel.exception` не доходят; `403` доходит и логируется. Свой `LoggerInterface` в контроллеры не инжектится — решение fwd-21 остаётся в силе (monolog дал autowiring, но потребности нет).

**Doctrine Types:**
- `RoleEnumType` — маппинг RoleEnum
- `ThemeEnumType` — маппинг ThemeEnum
- `FieldTypeEnumType` — маппинг FieldTypeEnum

**Принятое исключение из правила слоёв (periodic review этапа 8, 2026-10-18).**
`Role`, `Theme` и `FieldType` (все — `Domain/*/ValueObject`) импортируют эти типы из
`Infrastructure\Doctrine\Type`, то есть домен зависит от инфраструктуры — против правила
«зависимости идут только внутрь» выше. Это осознанно принято, а не забыто: исключение
существует с ранних этапов, поведением не управляет (только маппинг enum ↔ колонка),
и перенос типов в домен потянул бы за собой три VO плюс три Doctrine-типа ради нулевой
функциональной выгоды. Триггер пересмотра: если типы начнут нести доменную логику
(валидацию, преобразование значений) или появится четвёртый такой тип — тогда переносить.

**Сериализатор/OpenAPI:**
- `PhpDocExtractor` добавлен в цепочку `property_info.type_extractor` (`config/services.yaml`) — вложенные DTO-массивы (`CreateItemDTO::slots` как `ItemSlotDTO[]`) денормализуются из `@param`-докблоков.
- Схема `Item` для OpenAPI определена в `config/packages/dev/api_doc.yaml` (nelmio перезаписывает `components` из конфига — swagger-php-компоненты теряются; поэтому не в `#[OA\Schema]`).

## CI/CD Pipeline

```
GitHub Actions
├── PHP CS Fixer (lint)
├── PHPStan (static analysis)
├── Rector (dry-run)
├── PHPUnit (tests + coverage gate ≥ 80%, каждая ветка и main)
├── E2E (Bruno) — сквозные пользовательские пути против **собранного стека** (8.1, blocking): коллекция `.bru` в `tests/E2E/`, job поднимает `docker compose`, ждёт `/health`, применяет миграции, загружает демо-набор (9.5: `app:seed:demo --batch-size 500` + HTTP-проверка login → коллекций ≥1 → айтемов ≥1) и гоняет `bru run --env ci` (nginx → php-fpm → MySQL/Meilisearch — слой, который in-kernel `WebTestCase` не пересекает; Redis в стеке есть, но сценарии его не задействуют). Стек в CI идёт с `APP_ENV=test` (`.env` — копия `.env.test`), то есть это честный HTTP-путь, но не прод-конфиг. Выбор инструмента — `ADR/0002-e2e-client.md`, контракт коллекции — `PRD/8.1-e2e-bruno.md`. Рядом лежит локальный smoke-сабсет `tests/E2E/smoke/` (8.2: register → login → свои айтемы → гостевой поиск → admin-403; `bru run smoke --env local`). Голый `bru run` рекурсивен, поэтому smoke-запросы несут meta-тег `smoke`, а прогоны journeys идут с `--exclude-tags=smoke` — иначе CI-job гонял бы smoke вопреки решению (решение — `PRD/8.2-smoke-bruno.md`)
├── Composer Audit (security, hard gate)
├── Symfony Diagnostics (`symfony-lsp check`) — blocking gate (5.14): один runtime-прогон с `--environment=test` (source-only снят в 5.17 — parity-зонд показал, что он не даёт диагностик; повторные зонды на бампах 0.23.0 в 5.26 и 0.24.1 в 5.37 дали тот же результат, дрейфа ни в наборе кодов (31 ≡ 31), ни в диагностиках на идентичных фикстурах нет), вердикт из JSON-артефакта выносит `scripts/symfony-lsp-gate.php` (`complete` + `projects[].complete` + `runtime.state` + `blocking`, не exit-код и не второй прогон), в `needs:` у `ci-summary`, GitHub-аннотации (задачи 5.13/5.17/5.26/5.37). Дрейф версии бинарника (Dependabot скачиваемый бинарник не видит) отслеживает отдельный advisory-workflow `dependency-drift` (еженедельно + вручную): `scripts/check-tool-version-drift.sh` сверяет оба якоря пина с новым релизом апстрима, только `::warning::`, в гейт не входит (5.14 PR-B)
├── Required status checks on `main` (5.18, перенесено на ruleset в 5.27): ruleset `main-protection` (id 18929859) — `OpenRabbit Review` + `CI Summary` (summary агрегирует пять блокирующих job'ов — `symfony-diagnostics` в нём с 5.14, `e2e` с 8.1), bypass владельцем только на PR (`pull_request`; прямой push в `main` невозможен) — мерж без зелёного ревью технически невозможен; новый job надо вручную добавить в `needs:` (таблицу `ci-summary` строит сам из `toJSON(needs)`, второй правки больше нет)
├── Deprecations (`--display-deprecations` в composer-скрипте `phpunit`, то есть в том же прогоне, что и coverage-гейт): депрекейшен **роняет** прогон через `failOnDeprecation="true"` в `phpunit.xml.dist` (с 5.25), а не только печатается — bridge-обработчик не регистрируется начиная с PHPUnit 10 (`bootstrap.php:16-18`), поэтому никакая bridge-переменная в проекте ничего не переключает. Дополнительно шаг грепает `triggered N deprecation` → `::warning::` в summary: аннотация advisory, блокировку обеспечивает атрибут. Переменная `SYMFONY_DEPRECATIONS_HELPER` не используется (удалена в fwd-29, `PRD/fwd-29-remove-bridge-env-var.md`); охраняется гардом `DeprecationConfigTest::testPhpunitConfigDoesNotCarryTheInertBridgeEnvVar` от повторного появления. Второй, coverage-less прогон suite удалён в 5.30: он стоил те же 269 с, что и прогон с покрытием (272 с), и сигнала не давал. Формат строки зондирует отдельный шаг 5.31 (`scripts/deprecation-format-probe.sh`: паттерн извлекается из grep'а шага, две фикстуры `tests/Fixtures/Deprecation/` — триггер/чистая; в suite не кладём: дочерний прогон 5.8 с; детали — `PRD/5.31-deprecation-format-probe.md`)
└── AI Code Review — OpenRabbit, summary + inline comments (PR only, non-draft; таймаут 35 мин: худший путь 12 + 15 + 2 + 3 = 32, запас ~2.5 мин; пошаговые границы есть и у обоих API-шагов — 5.29; `cancel-in-progress: true` — ревьюится только последний head, `cancelled` = вердикта нет):
    OpenRouter free pool (`openrouter/free`, секрет `LLM_API_KEY`) — основной, фолбэк — NVIDIA NIM (`nvidia/nemotron-3-ultra-550b-a55b`, https://integrate.api.nvidia.com/v1, секрет `NVIDIA_API_KEY`; модель пинится в `code-review.yml` и выбирается замером `scripts/probe-nim-models.sh` — 10.19; прошлые `openai/gpt-oss-20b` и `z-ai/glm-5.3-flash` выбыли по EOL и headers-timeout). Оба провайдера — **один и тот же экшен** `aryanbrite/openrabbit@v0.8.7`, меняются только ключ, эндпоинт и модель, поэтому режим отказа «экшен молча ничего не публикует» наследуется фолбэком; спасает не другой код, а другой провайдер и ключ.
    Шаг `Check whether the primary provider published a verdict` (5.28) — probe-режим того же скрипта: пишет `published|missing|unverified` в `$GITHUB_OUTPUT` и комментариев не пишет; фолбэк запускается по `!= 'published'` (fail-open: `missing`, `unverified`, незаписанный output), потому что экшен умеет выйти с кодом 0, ничего не опубликовав (PR #84, #87) — до 5.28 условие смотрело на код выхода, и NIM не запускался ни разу
    **Probe идёт с `if: always()`, и это не косметика.** Изначально он был загейчен на `steps.openrouter.outcome == 'success'` — «упавший основной публиковать нечего, проба лишь сожжёт ретраи», — и на этом допущении держалась вся схема фолбэка. На PR #132 замерено: основной провайдер **успешен** за 8 мин и публикует вердикт, а проба всё равно `skipped` (нулевая длительность). Раз `$GITHUB_OUTPUT` не записан, fail-open условие истинно по пустому значению → фолбэк NIM запускается без причины, висит 15 мин и роняет required-чек `OpenRabbit Review`. Воспроизведено на двух прогонах подряд, то есть не флук. Теперь условие фолбэка — только вывод пробы (`steps.primary_verdict.outputs.verdict != 'published'`), первый дизъюнкт по `outcome` удалён: источник истины один, и два источника снова могут разойтись. Гард `CodeReviewConfigTest` пинит `always()` с записанным наблюдением, чтобы правка не вернулась под видом «оптимизации»
    Финальный шаг `Verify a verdict was published for this head` (5.19A) — advisory: проверяет, что review бота существует на текущем head SHA, иначе sticky-комментарий + `::warning::`; job не роняет, потому что `### Verdict` не контракт с третьей стороной, а required-чек, упавший на дрейфе формулировки, не позеленеет никогда (детекция `cancelled`/`timed_out` изнутри job'а невозможна, и не нужна: такие прогоны роняют required-чек `OpenRabbit Review` — 5.19B закрыта как устаревшая 2026-09-25)
    **Пилот Greptile (10.31, с 2026-12-31).** Владелец установил Greptile GitHub App; `greptile.json` в корне (`effort: base`, `strictness: 2`, `autoReview: open/push/rebase`, `triggerOnDrafts: false`, `statusCheck: true`, `statusCommentsEnabled: true`, `excludeAuthors: []`, инструкции проекта). Greptile пока **не required**: required checks по-прежнему `OpenRabbit Review` + `CI Summary`; 2-недельное наблюдение (покрытие/латентность/валидность/кредиты) — `AssumptionLog.md`; cutover — отдельная задача после решения владельца.
    Наблюдаемая структура затрат — только в PRD/5.20-review-timing-measurement.md (канон, 30 прогонов 2026-09-25…27): обычный job — десятки секунд, хвост даёт фолбэк NIM, run-level максимум — очередь раннера. Повторный замер: `bash scripts/review-timing-report.sh <run-id>`
```

**Локально:** `docker compose exec app composer ci:all`

**Переводы строк (5.21).** `.gitattributes` объявляет `* text=auto eol=lf`: атрибут сильнее локального `core.autocrlf`, поэтому индекс, рабочая копия на любой ОС и CI видят одни и те же LF-байты — иначе php-cs-fixer помечал whole-file диффы, регекс-тесты на `\n` падали только на Windows, а `*.sh` ломался на `set -euo pipefail\r`. `.editorconfig` дублирует это как подсказку редакторам, `line_ending` в php-cs-fixer — второй эшелон для файлов, попавших мимо git. Ручная нормализация перед `ci:all` больше не требуется.

## Инфраструктура (Docker)

| Сервис | Порт | Описание |
|--------|------|----------|
| nginx | 8000 (host) | Веб-сервер, проксирует в app |
| app | — (внутренний) | Symfony приложение (PHP) |
| db | 3306 | MySQL |
| redis | 6379 | Redis (кэш, очереди) |
| meilisearch | 7700 | Поиск |

## Поиск (Meilisearch)

Движок, клиент и отвергнутые кандидаты зафиксированы в `ADR/0001-search-engine.md`; ниже —
только то, что реально есть в коде на 6.6: клиент, модель документов, порты записи и чтения,
адаптер, синхронизация айтемов и коллекций, команда `search:reindex`, два поисковых эндпоинта.

**Синхронизация айтемов (6.4).** `ItemService` вызывает `SearchIndexerInterface` строго после
коммита: `create`/`update` — после возврата `transactional()`, `delete` — после `flush()`.
Вызов внутри замыкания оставил бы документ-призрак при откате. Fail-open живёт в адаптере, не в
сервисе. Порт привязан к адаптеру в `config/services.yaml` **после** блока
`App\Infrastructure\` — прототип ресурса перезаписывает раньше объявленные определения, и
аргументы адаптера, вынесенные в `config/packages/`, молча терялись бы (адаптер писал бы в
продовые индексы из тестов). Имена индексов — `%env(default:search.items_index:MEILISEARCH_ITEMS_INDEX)%`:
прод берёт параметр `items`/`collections`, phpunit форсирует `*_test`.

**Reindex.** `search:reindex` (тонкая команда) — `ensureIndexes()`, затем `ItemReindexer` и
`CollectionReindexer` постранично обходят свои репозитории (стабильный порядок
`createdAt, id`) и очищают unit of work между страницами (`UnitOfWorkInterface::clear()` —
EntityManager остаётся внутри Doctrine-реализации). Идемпотентен; это путь починки для
fail-open. Документы удалённых строк не вычищает.

**Синхронизация коллекций (6.5).** `CollectionService` тоже пишет после `flush()` (транзакций
у него нет нигде — как у `ItemService::delete`). Имя коллекции денормализовано в документ
каждого айтема, поэтому rename запускает fan-out: `ItemReindexer::reindexCollection()`
обходит `findByCollectionId` страницами, а не всю таблицу. С 10.29 `walk()` собирает документы
страницы до `clear()` и отправляет их одним `indexItems()` — адаптер делает один
`addDocuments()` в одном `write()` (fail-open/breaker — на страницу: ≤100 stale на упавший
enqueue; при outage breaker пропускает остальные страницы до TTL, как и старый per-item
цикл, — операция может потерять все оставшиеся документы; чинится `search:reindex`;
1000 айтемов = 10 HTTP вместо 1000). Delete собирает id айтемов
скалярным `findIdsByCollectionId` **до** `remove()`: постраничный обход с `clear()` отсоединил
бы саму коллекцию, и `remove()` бросил бы на detached-сущности, а каскад БД удалил бы строки,
не дав приложению их перечислить.

**Латентное следствие fan-out (10.15).** Тот же `clear()` внутри `reindexCollection` отсоединяет
всё, что держит вызывающий, — включая саму коллекцию, которую `CollectionService::update()`
возвращает. Сегодня это безвредно: контроллер берёт из неё только поля и VO для DTO, без
обращений к БД. Первый же DB-доступ к возвращённой коллекции после `update()` упрётся в
detached state; поэтому «вернуть перечитанную сущность» — не рефакторинг, а изменение
контракта, и делать его нужно вместе с этим потребителем.

**Bulk-удаление (10.9).** Оба места, где каскад БД удаляет много документов, зовут
bulk-методы порта: `CollectionService::delete` — `removeItems($itemIds)` (плюс
`removeCollection` для самой коллекции), `UserService::deleteUser` — `removeItems` +
`removeCollections` после `transactional()`. Адаптер выполняет это одним
`deleteDocuments($ids)` (delete-batch) внутри `write()`, поэтому fail-open и breaker
считают один сбой на вызов, а не на документ. Ids маппятся `toString()`: vendor не
валидирует элементы batch-запроса, и VO ушёл бы как `{}` — движок принял бы 202 и
уронил таск асинхронно, то есть удаление молча не произошло бы. Пустой список — no-op
на уровне порта и ранний `return` в адаптере. Singular-методы оставлены для одиночных
путей (`ItemService::delete`).

**Эндпоинты (6.6).** `GET /api/search/items` + `GET /api/search/collections` через
`Application\Search\SearchService` и read-порт (`SearchReaderInterface` — тот же адаптер,
другой контракт: чтение не fail-open, мёртвый движок = 500). `q` обязателен, blank → 400;
фильтры `owner` (uuid|`me`), `collection_id`, `tags[]` (AND) / `theme`; `owner=me` без
аутентификации → 401. Ответы — engine-документы как есть (без слотов и timestamps),
гидратации из БД нет. Хиты (`ItemSearchHit`/`CollectionSearchHit`) проверяют контракт
документа: обязательные поля должны быть непустыми строками (исключение — `description`,
пустая допустима; отсутствующие `tags` ≡ `[]`), нарушение → `InvalidSearchDocumentException`
→ голый 500 — чтение не fail-open, и битый индекс не должен выглядеть как пустые данные.
`security.yaml` уже держал строку `^/api/search` (PUBLIC_ACCESS);
6.6 дописала туда HEAD — роутер отдаёт HEAD с GET-роута, а MethodRequestMatcher сравнивает
сырой метод без свёртки, и без явного HEAD гостевой HEAD получал бы 401.

**Клиент** (`config/packages/meilisearch.yaml`) — сервис `Meilisearch\Client` с PSR-18
(`Symfony\Component\HttpClient\Psr18Client`) и PSR-17 (`Nyholm\Psr7\Factory\Psr17Factory`),
переданными **явно**. При `null` конструктор клиента выполняет discovery
(`Psr18ClientDiscovery::find()`), а он может бросить при построении сервиса — то есть сломался
бы контейнер, а не первый поиск. `MeilisearchClientConfigTest` фиксирует и явные аргументы, и
отсутствие любого boot-вызова: гейт `symfony-diagnostics` собирает контейнер в test-окружении
без внешних сервисов, и `isHealthy()` в конструкторе его бы уронил.

Сервис остаётся приватным во всех окружениях. С 6.4 его потребляет адаптер, поэтому он не
вырезается из контейнера, и тесты достают его из приватного локатора тестового контейнера
(`self::getContainer()->get(Client::class)`). Публичный алиас `test.meilisearch_client`, мостивший
6.1–6.3, удалён.

Возвращать его переопределением того же id в `when@test` нельзя: это заменяет определение, а не
сливает его, и аргументы конструктора молча теряются (проверено в 6.1 — `ArgumentCountError`,
`0 passed`).

`Symfony\Component\HttpClient\Psr18Client` получает `$responseFactory` явно: файлы в
`config/packages/` не наследуют `_defaults` из `services.yaml`, поэтому сервис без аргументов не
автоварится и его конструктор подбирает PSR-17 фабрики сам. Фолбэк работает и сегодня
(`nyholm/psr7` — прямая зависимость), но опираться на порядок этой цепочки нельзя: она не
контракт.

`config/packages/http_discovery.yaml` — **не наша проводка**: это Symfony Flex-рецепт для
`php-http/discovery` (тянется клиентом), записанный в `symfony.lock`. Он регистрирует алиасы
для `Psr\Http\Message\*Interface`, и наш клиент их не использует: factories переданы явно.
Файл коммитится ради одинакового состояния локально и в CI. Стоит учесть: `php-http/discovery`
объявлен в lock как `composer-plugin` с `plugin-optional: true` и **не** входит в
`allow-plugins` проекта, поэтому на чистой установке Flex может его и не применить — фактически
паритет держится именно на закоммиченном файле, а не на повторной генерации.

**Адрес в тестах — один файл на два сетевых пространства.** Внутри Docker движок адресуется по
имени сервиса (`http://meilisearch:7700`, приходит из `.env` через `env_file`), а на раннере
(CI или PHPUnit с хостовым PHP) — `127.0.0.1:7700`. Поэтому в `phpunit.xml.dist` лежит
`<env>` **без** `force`: PHPUnit подставляет значение только когда оно не задано, так что
докеровское выигрывает локально, а хостовое подставляется в CI. `force="true"` здесь сломал бы
CI — имя сервиса на раннере не резолвится. `tests/bootstrap.php` и `ci.yml` не трогаются:
механизм `DATABASE_URL` не нужен, потому что в отличие от базы адрес из `env_file` в тестах
корректен.

**Ловушка локальной разработки:** после добавления нового `config/packages/*.yaml` мало
`cache:clear --env=test` — он пересобирает debug-контейнер, а PHPUnit поднимает контейнер с
`APP_DEBUG=0`, и устаревший non-debug контейнер продолжает использоваться, не отслеживая
появившийся файл. Лечится `rm -rf var/cache/test` **внутри контейнера**: `var/cache` на хосте
не тот (анонимный volume на `/var/www/html/var`), так что проверять его на хосте бессмысленно —
файлы там недельной давности.

## Seed tooling (демо-данные для фронтенда)

Весь код сида — фабрики (`tests/Factory/`), каталог и Story (`tests/Story/`) и команда
`app:seed:demo` (`tests/Story/SeedDemoCommand.php`) — живёт в `App\Tests\`, а не в `src/`.
Причина — autoload-dev: неймспейс `App\Tests\` отсутствует в прод-установке, поэтому
команда в `src/` заставила бы прод-контейнер резолвить класс, которого там нет.
Руководство для фронтенд-команды (quickstart, Vite proxy, auth, codegen, слоты, поиск, ошибки) — `docs/FRONTEND.md`.

Регистрация — ресурсом `App\Tests\Story\` в `config/packages/fixtures.yaml`, ограниченным
`when@dev`/`when@test` (безусловная регистрация уронила бы прод-контейнер). `autowire` даёт
Story зависимости конструктора, `autoconfigure` — тег `foundry.story`, через который
`Story::load()` резолвит Story из контейнера. Атрибут `#[AsFixture]` в этой схеме не
участвует: он только вешает тег через autoconfiguration, но сканирования классов в бандле
нет, так что без явной регистрации `StoryRegistry` падает в `new $class()`.

Две ловушки, за которые уже заплачено отладкой:
- `StoryRegistry` мемоизирует собранную Story на процесс — второй `Story::load()` в том же
  процессе пропускает `build()`. Поэтому в `DemoStoryTest` один метод на Story, а тест
  команды сбрасывает реестр между прогонами.
- Параметр `search.items_index` — это fallback: в тестах его перекрывает переменная
  `MEILISEARCH_ITEMS_INDEX`. Тест, читающий параметр, смотрит в чужой индекс; код, как и
  адаптер, обязан читать env.

Триггер пересмотра D3: если `grep -rni 'no[-_]dev' . --exclude-dir=vendor --exclude='*.md'`
когда-нибудь совпадёт (сегодня — пусто), применения одного `class_exists` на dev-записях
`bundles.php` недостаточно. Полный набор: `class_exists` на обеих dev-записях,
`when@`-скоупинг `zenstruck_foundry.yaml`, `dev/api_doc.yaml` и ресурса в `fixtures.yaml`.

## Текущий статус

| Этап | Описание | Статус |
|------|----------|--------|
| 1 | Инфраструктура | ✅ завершён |
| 2 | Пользователь | ✅ завершён |
| 3 | Коллекция | ✅ завершён |
| 4 | Айтем | ✅ завершён (4.1–4.7) |
| 5 | Социальное | ✅ завершён (весь бэклог и мини-этап 5A закрыты; гейт messenger снят в 6.0) |
| 6 | Поиск | ✅ завершён — 6.0–6.7 (движок, клиент, документы/порты, CI, sync, эндпоинты, breaker, закрытие); fail-open на записи, голый 500 на чтении; свежий движок требует `search:reindex` |
| 7 | Админ | ✅ завершён — 7.1–7.7 (список/создание/блок/удаление/роль пользователей, айтемы чужого владельца, аудит-список лайков/комментариев, юнит-тесты); `/api/admin/*` — `IsGranted ROLE_ADMIN` |
| 8 | Тестирование | ✅ завершён — 8.1–8.8 (E2E Bruno + job `e2e`, smoke-сабсет, послойный гейт покрытия, Infection, guard полноты OpenAPI, guard'ы безопасности + единый источник ограничений, TCP-healthcheck БД, закрытие этапа; smoke 12/12 journeys + 5/5 smoke) |
| 9 | Демо-данные | ✅ завершён — 9.1–9.5 (Foundry-стек в `require-dev`, фабрики шести сущностей, `DemoStory` 50/200/1000/40/1500/800 с золотым отпечатком БД, команда `app:seed:demo` со сбросом индексов и сверкой счётчиков, доки + CI-smoke login → коллекций ≥1 → айтемов ≥1) |
| 10 | Подготовка к проду | ✅ завершён — 34/34 (10.1–10.33: аудит-исправления, гонки/уникальность, PATCH/валидация, bulk тегов и переименования, порты password/JWT, last-admin, миграционный baseline, security-бюмпы и Dependabot, пилот Greptile, OpenAPI contract alignment, frontend handoff pack + stranger-test PASS; `fwd-38` остаётся `triggered` до PHP 8.4; периодический review этапа — `AssumptionLog.md`) |

---

*Обновлять при архитектурных изменениях.*
