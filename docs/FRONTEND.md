# TaskFlow — руководство для фронтенд-команды (React)

Этот документ — единственная точка входа для интеграции React-приложения с TaskFlow API. Здесь собрано всё, что нужно знать помимо OpenAPI: как поднять стенд с нуля, как подключиться из Vite, контракт авторизации, особенности пагинации, слотов, поиска, ошибок и известные ограничения.

**Канонический контракт API:** `public/api/openapi.json` (OpenAPI 3.0). Все поля, пути и статус-коды сверяйте с ним; текст ниже описывает поведение, которое не всегда очевидно из схемы. Swagger/Stoplight UI доступен только в dev: `http://localhost:8000/api/doc`.

Язык документа — русский; имена полей, путей, статусов и команд — как в коде.

---

## 1. Предусловия и quickstart с нуля

### 1.1. Предусловия

- Установлены Docker и Docker Compose v2 (`docker compose version`).
- Свободны порты хоста: **8000** (nginx/app), **3306** (MySQL), **6379** (Redis), **7700** (Meilisearch). Локальный MySQL на 3306 — классический конфликт при первом запуске.
- Для раздела 8 (Vite): Node 20.19+ или 22.12+ и npm; **Vite-приложение запускается на хосте** (proxy target `http://localhost:8000` резолвится с хоста; если фронт запущен внутри контейнера, цель прокси — `http://host.docker.internal:8000`).
- Все команды выполняются из корня репозитория TaskFlow. В bash/Git Bash/WSL; в PowerShell используйте `curl.exe` вместо `curl` (встроенный `curl` — алиас `Invoke-WebRequest`), `ConvertFrom-Json` вместо `jq`, PowerShell 7.3+ или передавайте JSON в `curl.exe` через pipe (`-d '@-'`). PowerShell-варианты обязательных шагов приведены в §1.3.

### 1.2. Последовательность команд

Каждый шаг — копируемая команда. **Порядок важен.**

```bash
git clone <repository-url>
cd taskflow

# 1) конфигурация dev-окружения; значения по умолчанию рабочие
cp .env.example .env
```

**MEILISEARCH_KEY — задавайте ключ только в `.env`.** Compose подставляет shell-переменную раньше значения из `.env`, а app-контейнер получает `MEILISEARCH_KEY` через `env_file: .env`. Если экспортировать в shell другое значение, движок и приложение разойдутся (401 движка → 500 поиска / тихие fail-open дропы индексации). Проверьте совпадение:

```bash
docker compose exec app printenv MEILISEARCH_KEY
docker compose exec meilisearch printenv MEILI_MASTER_KEY
```

Оба значения должны **совпадать** (по умолчанию dev-ключ `masterKey123`). Для shared/staging/prod-хоста задайте уникальный ключ в `.env` (не в shell) и пересоздайте `app`/`meilisearch`: `docker compose up -d --force-recreate app meilisearch`. Если в существующем `.env` ещё стоит `CHANGE_ME`, замените на `masterKey123` и пересоздайте контейнеры; при расхождении volume — удалить volume движка и переиндексировать `search:reindex --reset`.

**JWT_PASSPHRASE — до первого `docker compose up -d`.** В `.env` по умолчанию стоит `JWT_PASSPHRASE=CHANGE_ME_THEN_GENERATE_KEYPAIR` — это валидная dev-фраза, с ней всё работает как есть. Если хотите свою фразу:

- отредактируйте `JWT_PASSPHRASE=...` в `.env` **сейчас**, до запуска контейнеров;
- либо после правки `.env` пересоздайте app-контейнер: `docker compose up -d --force-recreate app` (env_file читается при создании контейнера).

Смена `JWT_PASSPHRASE` **после** генерации ключей ломает пару: удалите `config/jwt/*.pem` и сгенерируйте заново (шаг 5).

```bash
# 2) поднять стек (db/redis/meilisearch/app/nginx)
docker compose up -d

# 3) дождаться Meilisearch (у сервиса нет healthcheck в compose — ждём сами)
for i in $(seq 1 60); do curl -fsS http://localhost:7700/health >/dev/null && break; sleep 1; done
curl -fsS http://localhost:7700/health

# 4) поставить зависимости (обязательно: vendor/ в .gitignore; нужны dev-зависимости — app:seed:demo живёт в tests/Story)
docker compose exec app composer install

# 5) JWT-ключи и права (root создаёт 0600 — php-fpm работает под www-data; отдаём ключи www-data, приватный 600)
docker compose exec app php bin/console lexik:jwt:generate-keypair --skip-if-exists
docker compose exec app chown www-data:www-data config/jwt/private.pem config/jwt/public.pem
docker compose exec app chmod 600 config/jwt/private.pem
docker compose exec app chmod 644 config/jwt/public.pem

# 6) права на var (на свежем стеке анонимный volume принадлежит root)
docker compose exec app chown -R www-data:www-data var

# 7) миграции и демо-данные (на первом запуске БЕЗ --skip-search)
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec app php bin/console app:seed:demo

# 8) проверка, что приложение отвечает
curl -fsS http://localhost:8000/health
```

При первом запуске `app:seed:demo` может упасть на проверке счётчиков документов, если Meilisearch поднялся поздно. Дождитесь `/health` движка и повторите `docker compose exec app php bin/console app:seed:demo` (или `docker compose exec app php bin/console search:reindex --reset`). Не используйте `--skip-search` на первом запуске: индекс останется пустым, а настройки фильтров не запушены (фильтрованный поиск → 500 `invalid_search_filter`). Обычный `app:seed:demo` **пересоздаёт оба индекса с очисткой** (`SearchIndexRebuilder::rebuild(..., true)`), поэтому ghost-документы удалённых строк остаются только после `--skip-search` (см. §9).

Если позже возник 500 из-за прав на cache/log (команды миграций/seed снова выполнялись от root), повторите:

```bash
docker compose exec app chown -R www-data:www-data var
```

### 1.3. PowerShell: ожидание, curl и разбор JSON

В PowerShell `curl` — алиас; используйте `curl.exe`. Ожидание Meilisearch и логин с разбором токена:

```powershell
1..60 | ForEach-Object { if (curl.exe -fsS http://localhost:7700/health) { break }; Start-Sleep -Seconds 1 }
curl.exe -fsS http://localhost:7700/health

$body = @{ email = 'admin@example.com'; password = 'password123' } | ConvertTo-Json -Compress
$login = $body | curl.exe -sS -X POST http://localhost:8000/api/login -H "Content-Type: application/json" -d '@-' | ConvertFrom-Json
$token = $login.access_token
curl.exe -sS http://localhost:8000/api/collections -H "Authorization: Bearer $token"
```

В bash/Git Bash то же с `jq`:

```bash
TOKEN=$(curl -fsS -X POST http://localhost:8000/api/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"password123"}' | jq -r .access_token)
```

---

## 2. Base URL, codegen и generated client

### 2.1. Откуда брать спецификацию

- **Канонический файл:** `public/api/openapi.json` в репозитории. Он же доступен по HTTP как `http://localhost:8000/api/openapi.json` (nginx отдаёт статический файл из `public/`).
- `/api/doc` и `/api/doc.json` существуют **только в dev** (маршруты `config/routes/dev/attributes.yaml`), UI — Stoplight. В prod/staging этих маршрутов нет — для codegen всегда берите `public/api/openapi.json` (или URL статического файла).

### 2.2. Правило base URL (важно)

`servers[0].url` в спецификации — `http://localhost:8000`, а все пути уже начинаются с `/api/...`. **Никогда не используйте `http://localhost:8000/api` как base URL вместе с codegen-путями** — получится `/api/api/login`.

| Режим | Base URL клиента |
|---|---|
| Браузер + Vite proxy (дефолт) | `''` (относительный; запросы идут на origin Vite, proxy направляет `/api` → `http://localhost:8000`) |
| curl / Postman / non-browser | `http://localhost:8000` |
| Staging/prod | тот же origin, где обслуживается API (same-origin или reverse-proxy); задаётся через env клиента, не правкой generated-кода |

**Браузер без proxy на `http://localhost:8000` не работает:** CORS в проекте не настроен (ни бандла, ни заголовков, preflight `OPTIONS` → 405). Для React dev используйте Vite proxy (§8).

### 2.3. Codegen и env

- Только `VITE_`-переменные попадают в `import.meta.env` Vite. Имя для base URL — `VITE_API_BASE_URL` (для proxy-режима пустая строка / не задана).
- Типы: `openapi-typescript@7.13.0` (проверено в 10.32):

```bash
npx openapi-typescript@7.13.0 public/api/openapi.json -o src/api/schema.ts
```

- Альтернатива Orval (generated fetch-client): **обязательно** переопределите base URL на `import.meta.env.VITE_API_BASE_URL ?? ''` — иначе Orval возьмёт `servers[0] = http://localhost:8000` и обойдёт Vite proxy/CORS. Для Orval/axios настройте сериализацию массива `tags[]` вручную (см. §2.4).
- Pinned-скелет React+TS для старта (и stranger-test):

```bash
npm create vite@9.4.2 frontend -- --template react-ts
cd frontend
npm install
npm install -D typescript@5.9.3 openapi-typescript@7.13.0
npx openapi-typescript ../public/api/openapi.json -o src/api/schema.ts
```

> Скаффолд `create-vite@9.4.2` ставит TypeScript 7.x; `openapi-typescript@7.13.0` требует peer `typescript ^5.x`, поэтому пин `typescript@5.9.3` обязателен (иначе npm error peer dependency).

Затем добавьте `server.proxy`/`preview.proxy` из §8 и `VITE_API_BASE_URL=` (пусто для proxy). Зафиксируйте версии в `package.json`.
- `openapi-typescript` генерирует только типы; fetch-обёртку пишите сами (или используйте `openapi-fetch`), с обязанностями: base URL из env, инъекция `Authorization`, `204` до `.json()`, парсинг ошибок по §7.

Скелет обёртки:

```ts
import type { paths, components } from './schema';

const BASE = import.meta.env.VITE_API_BASE_URL ?? '';

export async function apiFetch<T>(path: string, init: RequestInit = {}): Promise<T> {
  const token = getStoredToken(); // §3: null при истёкшем expiresAt — не шлём протухший токен
  const headers = new Headers(init.headers);
  if (token) headers.set('Authorization', `Bearer ${token}`);
  const res = await fetch(`${BASE}${path}`, { ...init, headers });

  if (res.status === 204) return undefined as T;
  const text = await res.text();
  let body: unknown = null;
  try { body = text ? JSON.parse(text) : null; } catch { /* не-JSON: framework 404/405 и т.п. */ }

  if (!res.ok) throw makeApiError(res.status, body, text);
  return body as T;
}
```

### 2.4. Особенности сгенерированных типов

- **Collection** не вынесен в `components.schemas` (inline-объекты по операциям). Возьмите тип из ответа списка:

```ts
type ApiPaths = paths;
type Collection = ApiPaths['/api/collections']['get']['responses']['200']['content']['application/json'][number];
```

Либо опишите `Collection` вручную по §6.
- **Слоты** в spec — union `string | number | boolean` без связи с `type`. Для форм/UI постройте discriminated union:

```ts
type Slot =
  | { type: 'text'; slot: 1 | 2 | 3; value: string | null }
  | { type: 'number'; slot: 1 | 2 | 3; value: number | null }
  | { type: 'bool'; slot: 1 | 2 | 3; value: boolean | null }
  | { type: 'date'; slot: 1 | 2 | 3; value: string | null };
```

- **`tags[]`** — буквальное имя query-параметра. Одиночный `?tags=a` или `tags[][]=a` сервер отклоняет 400; нужен повтор `tags[]=a&tags[]=b`:

```ts
const qs = new URLSearchParams({ q: 'dune' });
qs.append('tags[]', 'scifi');
qs.append('tags[]', 'classic');
const res = await apiFetch(`/api/search/items?${qs.toString()}`, { method: 'GET' });
```

Для Orval/axios задайте `paramsSerializer`, который не добавляет второй `[]` и сериализует массив как `tags[]=a&tags[]=b`.

---

## 3. Авторизация и жизненный цикл сессии

### 3.1. Регистрация и логин

- `POST /api/register` → **201** `User` (без токена!). Клиент после успешной регистрации явно переводит пользователя на экран логина; сессия не создаётся.
  - Валидация: `name` 2..100 символов; email — strict-email ≤255; `password` 8..255 **символов** и **≤72 байт** (bcrypt), NUL-байт запрещён. Нарушения → 400/422 с конвертом.
  - Дубликат email → **409** `{error: "Conflict", ...}`.
- `POST /api/login` → **200**:

```json
{
  "access_token": "<JWT>",
  "token_type": "Bearer",
  "expires_in": 3600,
  "user": { "id": "...", "name": "...", "email": "...", "role": "user|admin", "is_active": true, "created_at": "...", "updated_at": "..." }
}
```

  - JWT TTL — **3600 секунд** (`lexik_jwt_authentication.token_ttl`), refresh-токена нет.
  - Неверные credentials → **401** `{error: "Unauthorized", message: "Invalid credentials"}` (у login свой 401 — не путать с истёкшей сессией).
  - Короткий пароль (<8 символов) отклоняется DTO-валидацией → **422**, не 401.
- `POST /api/logout` → **204**, требует валидный Bearer. JWT stateless и сервером не отзывается: клиент вызывает logout с текущим токеном, а при 401 (протух/отсутствует) **всё равно очищает локальное состояние** и не считает это «остался залогинен».

### 3.2. Что хранить и как жить без `/me`

- Эндпоинта `/api/me` (или любого «профиль текущего пользователя») **нет**. `user` (включая `role`) приходит только в ответе login. После перезагрузки страницы восстановить его с сервера нечем.
- Храните **одним блоком**: `access_token`, `token_type`, `user`, `expiresAt = Date.now() + expires_in * 1000`. При reload читайте блок; если `expiresAt` в прошлом — очищайте и показывайте login.
- `role` — снимок на момент login; админ может изменить роль/заблокировать аккаунт на сервере в пределах TTL. UI может показывать admin-разделы по сохранённой роли, но авторитетен сервер (403/401 переведёт клиент в правильное состояние).
- Хранение: `memory` — safest, но теряется на reload; `sessionStorage`/`localStorage` — читаемы любым XSS (компромисс ради переживания reload, не «безопасное» хранилище). Очищайте при logout и любом 401.

### 3.3. Политика обработки 401/403

- **401 от `POST /api/login` — исключение:** не очищайте токен, не редиректьте, дайте форме показать ошибку.
- На защищённых операциях 401: очистить сохранённый блок, один раз перевести на login, сохранив `returnTo` для возврата после входа. Дедуплицируйте параллельные 401 (один редирект, не N).
- На **публичных чтениях** протухший/битый `Authorization` «отравляет» гостевой запрос (вместо 200/404 приходит 401). Правило: не отправляйте токен после `expiresAt`; при 401 на публичном чтении очистите токен и повторите запрос **один раз без заголовка**. Либо вообще не шлите токен на публичные GET.
- **403** (кроме login деактивированного) — это отказ в правах для залогиненного: покажите «недостаточно прав», сессию **не** чистите.
- Деактивированный аккаунт: `POST /api/login` → **403** `{error: "Forbidden", message: "User account is deactivated"}` (это бизнес-ответ login, не сессионная 401). Уже выданный токен такого аккаунта → **401** `Unauthorized`-конверт, **неотличимый** от битого/протухшего токена (причина не раскрывается — anti-enumeration, закреплено `BlockedTokenTest`). Клиент ветвится по статусу, а не по тексту `message`.

### 3.4. Rate limit (login/register)

Лимитеры (Redis, `config/packages/rate_limiter.yaml`):

| Лимитер | Лимит |
|---|---|
| `login_account` | 5 попыток / 15 минут на нормализованный email |
| `login_ip` | 20 попыток / минута на IP |
| `register_ip` | 5 попыток / час на IP |

- Превышение → **429** `{error: "Too Many Requests", message: "..."}` + заголовок `Retry-After` (целые секунды). Показывайте его пользователю и не ретрайте автоматически.
- Лимитер login считает **все** попытки (и успешные, и неуспешные: `checkLogin()` вызывается до проверки пароля, успех счётчик не сбрасывает). Поэтому 429 на **корректном** пароле демо-юзера означает исчерпанный лимит попыток (в т.ч. успешными логинами), а не только предыдущие неудачные — подождите или сбросьте счётчики локально:

```bash
docker compose exec redis redis-cli FLUSHALL
```

`docker compose restart redis` счётчики **не** сбрасывает (Redis хранит их в volume `redis_data`). На staging/prod сброс — не клиентская операция.

**Ретраи и мутации.** `POST /api/collections`, `POST /api/collections/{collectionId}/items`, `POST /api/items/{itemId}/comments`, `POST /api/admin/users` и `POST /api/register` **не идемпотентны**: авто-ретрай query-библиотеки (react-query/SWR/axios-retry) на таймауте может создать дубль. Исключите эти мутации из retry-политики (`useMutation({ retry: false })`); ретраить можно только GET и идемпотентный `POST /api/items/{itemId}/likes` (401/429 не ретраить; refresh-эндпоинта нет). **React 19 StrictMode** в dev дважды запускает эффекты: никогда не вызывайте создающие мутации из `useEffect` — только из обработчиков событий/`useMutation`.

---

## 4. Матрица доступа

### 4.1. Публичные чтения (без токена, GET и HEAD)

`POST /api/register`, `POST /api/login`, `/api/doc*`, `/health` — публичные по замыслу.

Восемь гостевых чтений:

- `GET /api/items/{id}` (деталка; `liked_by_me=false` у гостя)
- `GET /api/items/{itemId}/likes`
- `GET /api/items/{itemId}/comments`
- `GET /api/collections/{collectionId}/items`
- `GET /api/collections` (с `owner={uuid}`; без `owner` гость получает **400**)
- `GET /api/collections/{id}`
- `GET /api/search/items`
- `GET /api/search/collections`

### 4.2. Требуют Bearer

- «Свои» списки: `GET /api/items`, `GET /api/likes`, `GET /api/comments`, `GET /api/tags` (?search).
- Все мутации коллекций/айтемов/лайков/комментариев; `POST /api/logout`.
- `GET /api/items?owner={uuid}` — **не** публичный (гость 401), в отличие от `GET /api/collections?owner=`.
- Админка `/api/admin/*` — `ROLE_ADMIN` (non-admin → 403); короткая сводка в §6.7.

### 4.3. `owner` в query

- В списках (`GET /api/collections`, `GET /api/items`) `owner` — **только UUID**; `?owner=me` → **400** (например `details: ["Invalid UUID: me"]`).
- В поиске (`/api/search/*`) `owner` — UUID **или** точное lowercase `me` (без auth → 401; `Me` → 400).

---

## 5. Пагинация, фильтры, поиск

### 5.1. Пагинация

- Параметры: `limit` 1..100 (default **50**), `offset` ≥0 (default **0**).
- Ответы списков — **голые JSON-массивы без `total`**. Количество страниц/результатов неизвестно.
- Конец: страница **короче `limit`** → данных больше нет. Если `length === limit`, запросите следующий offset; пустая страница доказывает конец.
- Offset-пагинация при параллельных созданиях/удалениях может пропускать/дублировать строки — для infinite scroll дедуплицируйте по `id`. Курсорной пагинации нет.
- Порядок по умолчанию (важно для UI): items — `created ASC`; collections — `created DESC`; tags — `name ASC`; comments by-item — `created ASC`, админ-аудит комментариев — DESC; likes by-item и «свои» лайки — `created ASC` (oldest first), админ-аудит лайков — DESC; поиск — релевантность движка.

### 5.2. Фильтры списков

Фильтры `?name=` и `?tags[]=` поддерживаются **только у списков айтемов** (`GET /api/items`, `GET /api/collections/{collectionId}/items`). `GET /api/collections` принимает только `limit`, `offset`, `owner` (остальные query-параметры игнорируются).

- `?name=...` — подстрока, case-insensitive.
- `?tags[]=a&tags[]=b` — айтем должен иметь **все** перечисленные теги (AND). Канонический параметр — повторяющийся `tags[]`; одиночный `?tags=a` или вложенное значение `?tags[a][b]=scifi` → 400 (именованные ключи `?tags[a]=scifi` рантайм принимает, но используйте канонический `tags[]`). Используйте `URLSearchParams.append('tags[]', name)` (§2.4).

### 5.3. Поиск

- `GET /api/search/items`: обязательный `q` (непустой), фильтры `owner` (uuid|`me`), `collection_id`, `tags[]` (AND), `limit`/`offset`.
- `GET /api/search/collections`: обязательный `q`, фильтры `owner` (uuid|`me`), `theme` (`books|games|movies|drinks`; ввод case-insensitive), `limit`/`offset`. Фильтров `tags[]`/`collection_id` здесь нет.
- Хиты — **engine-документы**, не DTO:
  - `ItemSearchHit`: `{id, name, tags: string[], collection_id, collection_name, owner_id}` (нет слотов и timestamps; теги — именами, не объектами).
  - `CollectionSearchHit`: `{id, name, theme, description, owner_id}` (нет `image` и timestamps; `description` здесь всегда строка, пустая `''` при отсутствии — в обычном `Collection` DTO это `null`).
- Для полного объекта/редактирования сходите обычным `GET /api/items/{id}` или `GET /api/collections/{id}`. Хит может быть «призраком» после fail-open индексации/удаления — обрабатывайте 404 на деталке.
- **Чтение не fail-open:** если движок недоступен, поиск отвечает голым 500 `{error: "Internal Server Error"}` (не путать с записью индекса: запись fail-open после коммита). После аварии индекса/`--skip-search`/удалений — `search:reindex --reset`.
- Fresh engine (без `app:seed:demo`/`search:reindex`): настройки фильтруемых атрибутов не запушены, и любой фильтрованный поиск (`owner`, `collection_id`, `theme`, `tags[]`) отвечает **500** `invalid_search_filter` от движка. Лечится `docker compose exec app php bin/console search:reindex`.

---

## 6. Модель данных и мутации

### 6.1. Collection

- `name`: 3..100 символов; `theme`: `books|games|movies|drinks`; `description`/`image`: nullable строки ≤500; `image` — обычная строка (загрузки файлов/URL-валидации нет).
- Ответы `GET/list/POST/PATCH` всегда содержат `id, name, theme, description, image, owner_id, created_at, updated_at`; `description`/`image` могут быть `null`.
- `PATCH /api/collections/{id}` — **presence-семантика**: отсутствующий ключ = не менять; явный `null` очищает `description`/`image` (пустая строка тоже очищает); `null` или whitespace-only в `name`/`theme` → 422; `{}` или объект только с неизвестными ключами → 422; неизвестные ключи рядом с валидными молча игнорируются.
- Owner или admin.

### 6.2. Item и слоты

- `name`: 1..100; слоты — фиксированные 12 пар `(type, slot)`: `text|number|date|bool × 1..3`. `slots` в ответе — **только заполненные** (sparse), каждая: `{type, slot, value}`.
- Типы значений **строго** по типу слота:
  - `text` — строка (≤1000 символов);
  - `number` — JSON number (не строка!);
  - `bool` — JSON boolean;
  - `date` — строка ISO-8601 (в ответе нормализуется к UTC ATOM; date-only тоже принимается).
- `POST /api/collections/{collectionId}/items`: `{name, slots?: [{type, slot, value}], tags?: string[]}`. <input> в React всегда даёт строку — конвертируйте number/bool перед отправкой, иначе 422. Дубликат пары `(type, slot)` → 422.
- `name`: 1..100 символов; нормализация как у тегов — control-символы вырезаются, trim, внутренние пробелы схлопываются; допустимый паттерн `[\p{L}\p{N} _\-\.\/]+` (буквы, цифры, пробел, `_ - . /`), иначе 422 `Invalid content`.
- `PATCH /api/items/{id}`:
  - `slots` — merge: `{type, slot, value: null}` очищает слот; **всегда передавайте `value` явно** (сгенерированный контракт требует поле; отсутствие в рантайме тоже трактуется как null, но это вне контракта);
  - `tags` — заменяется целиком: `tags: []` очищает; `tags: null` в смеси с другими изменениями — no-op; **PATCH, где все поля `null`**, отклоняется 422 (`hasChanges()`), а не молча succeed; `name: null` аналогично no-op;
  - owner или admin.
- `GET /api/items/{id}` — `ItemDetail`: поля `Item` + `likes_count`, `comments_count`, `liked_by_me` (`false` у гостя).
- Обычный `GET /api/items`/`GET /api/collections/{id}/items` — голые массивы `ItemDTO` (слоты sparse, теги — объекты `{id, name}`).

### 6.3. Теги

- Теги создаются **не отдельным POST**, а именами в `tags` при создании/обновлении айтема: find-or-create. Можно создавать новые валидные имена; «whitelist» из демо-набора — только seed, не ограничение API. `GET /api/tags?search=` — auth-only.
- Имя: 2..30 символов, паттерн `[\p{L}\p{N} _\-\.\/]+` (trim, контрольные символы вырезаются, внутренние пробелы схлопываются); максимум 20 тегов на айтем.
- В ответах `ItemDTO.tags` — массив `{id, name}`; в `ItemSearchHit.tags` — массив строк-имён; на входе — `string[]`. Нормализуйте на клиенте.

### 6.4. Лайки

- `POST /api/items/{itemId}/likes` — идемпотентно; ответ **200** `{likes_count: N}` (не Like DTO). `DELETE /api/items/{itemId}/likes` — 204 (снять свой лайк).
- Списки: `GET /api/items/{itemId}/likes` (пагинация, oldest first), `GET /api/likes` — свои (auth-only, oldest first); админ-аудит `/api/admin/likes` — newest first.
- `LikeDTO`: `id, owner_id, owner_name (nullable в схеме, фактически всегда есть), item_id, item_name, created_at`. Owner-admin модерация: `DELETE /api/likes/{id}` (автор или админ).

### 6.5. Комментарии

- Контент 1..3000 символов; хранится **как есть** (Markdown; нормализация `\r\n`→`\n`, контрольные символы кроме `\n`/`\t` вырезаются, края trimmed; серверная санитизация/рендер — нет). Список by-item — oldest-first.
- `POST /api/items/{itemId}/comments` `{content}` → 201 `CommentDTO`; `GET /api/items/{itemId}/comments`; `PATCH /api/comments/{id}` `{content}` (автор или админ); `DELETE /api/items/{itemId}/comments/{id}` — каноничный; плоский `DELETE /api/comments/{id}` помечен deprecated. `GET /api/comments` — свои (auth-only).
- `CommentDTO`: `id, owner_id, owner_name (nullable в схеме), item_id, item_name, content, created_at, updated_at`.

### 6.6. Markdown и XSS

Raw Markdown от пользователей — главная поверхность stored XSS. Рецепт:

- `react-markdown` по умолчанию экранирует raw HTML — безопасный дефолт; для React 19 используйте `react-markdown@9+` (v8 peer-deps на React 19 не рассчитаны), версию пиньте в `package.json`.
- Если включаете `rehype-raw`, обязателен `rehype-sanitize` **после** него (allowlist); никогда не используйте `dangerouslySetInnerHTML` без этой связки. Помните: `urlTransform` из `react-markdown` не применяется к raw-HTML узлам — протоколы `href`/`src` для raw HTML должен ограничивать сам `rehype-sanitize`.
- Решите, разрешать ли Markdown-картинки с внешних URL (трекеры/приватность) — можно отключить `img` в `components`.
- `description`, `image`, имена коллекций/айтемов, имена тегов — тоже untrusted строки: прежде чем подставлять в `src`/`href`, проверяйте схему URL (http/https) или не используйте как URL вовсе.

### 6.7. Админка (кратко)

`/api/admin/*` все требуют `ROLE_ADMIN`; non-admin → 403:

- `GET /api/admin/users` (пагинация), `POST /api/admin/users` (создание, опционально `role`), `PATCH /api/admin/users/{id}` (`{is_active}`/`{role}`, идемпотентно, пустой PATCH → 422, self-action/last-admin guards → 403/422, конкурентные изменения → 409), `DELETE /api/admin/users/{id}` (каскад).
- `GET /api/admin/likes`, `GET /api/admin/comments` — глобальный аудит-список (newest first, пагинация).
- Полные формы и статусы — в `public/api/openapi.json`; UI админки — за рамками этого гайда.

---

## 7. Ошибки: конверт и алгоритм разбора

### 7.1. Канонический конверт

Для ошибок контроллеров:

```json
{ "error": "Unprocessable Entity", "message": "Validation failed", "details": ["Collection name cannot exceed 100 characters"] }
```

- `error` — всегда HTTP reason phrase (`Bad Request`, `Unauthorized`, `Forbidden`, `Not Found`, `Conflict`, `Unprocessable Entity`, `Too Many Requests`, `Internal Server Error`).
- `message` — опционально, произвольная английская фраза.
- `details` — опционально, `string[]` **без привязки к полям** (нет field-path): это человекочитаемые предложения. Рендерите их form-level списком; для field-level ошибок валидируйте на клиенте по §6 и маппите локально.
- 500 — голый `{"error":"Internal Server Error"}` без `message`.
- 403 — generic `{"error":"Forbidden","message":"Forbidden"}`.
- 401 варианты различаются: фреймворк/Lexik (`message`: `JWT Token not found` / `Invalid JWT Token` / `Expired JWT Token`), identity-guard (голый `{error:"Unauthorized"}` без message), login (`Invalid credentials`). **Ветвиться только по статусу**, не по `message`.

### 7.2. Исключения: не-конверт

- Framework-ошибки вне контроллеров (`HttpExceptionInterface`): неизвестный путь `/api/...` 404, неверный метод 405 и т.п. — **вне** конверта (Symfony HTML или свой JSON, зависит от `Accept`).
- `/api/doc*` — вне конверта.
- Клиент обязан читать тело как text → пробовать JSON → при неудаче синтезировать сообщение по статусу; никогда не падать на не-JSON.

### 7.3. Алгоритм клиента

1. `if (status === 204) return;` **до** `.json()` (logout/deletes — пустое тело).
2. `text = await res.text(); try JSON.parse else null`.
3. `if (!res.ok)` — извлечь `error/message/details` (если объект), иначе синтез по статусу; 401 обрабатывать по политике §3.3 (login exempt).
4. 400 — тело не прочитано/тип не совпал/нескалярный query-параметр (например `?owner[]=x`, `?tags=a`); 422 — тело прочитано, но нарушены правила/семантика, включая `Missing required field: <name>`; 404/403/409/429/500 — как в таблице §7.4.
5. `details` — массив строк; показывать списком.

### 7.4. Таблица статусов

| Статус | Когда |
|---|---|
| 400 | malformed JSON, неправильный тип, нескалярный query-параметр, `?tags=a`, `?owner=me` в списке, гость без `owner` в `collections` |
| 401 | нет/битый/протухший токен на защищённом пути; неверные credentials login; guest search `owner=me`; деактивированный старый токен (generic) |
| 403 | нет прав (admin-only, чужая коллекция/айтем/комментарий), деактивированный login |
| 404 | коллекция/айтем/комментарий/лайк не найдены; неизвестный путь (вне конверта) |
| 409 | дубль email при регистрации; конкурентное изменение в админке (`Concurrent modification, retry`) |
| 422 | DTO-валидация, семантика слотов/слоя, пустой/неизвестный PATCH, `tags:null`-only PATCH, duplicate slot, короткий пароль login |
| 429 | rate limit login/register; `Retry-After` |
| 500 | внутренняя ошибка; поиск при мёртвом движке; filtered search на fresh engine (`invalid_search_filter`) |

---

## 8. Vite proxy (дефолт для React dev)

Браузер ходит только на origin Vite; proxy направляет `/api` и `/health` на `http://localhost:8000`. CORS не нужен.

```ts
// vite.config.ts
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

const apiTarget = 'http://localhost:8000';

export default defineConfig({
  plugins: [react()],
  server: {
    proxy: {
      '/api': apiTarget,
      '/health': apiTarget,
    },
  },
  preview: {
    proxy: {
      '/api': apiTarget,
      '/health': apiTarget,
    },
  },
});
```

- **Без `rewrite`**: бэкенд ждёт пути с префиксом `/api/...`.
- `server.proxy` работает для `vite` dev-сервера; `preview.proxy` — для `vite preview` (собранное приложение). Оба нужны, иначе preview-сборка получает 404/network.
- Клиентский base URL при proxy — `''` (относительный); `VITE_API_BASE_URL` не задавайте или оставьте пустым.
- Vite запускается **на хосте**. Если положите фронт в контейнер, `localhost:8000` будет контейнером, а не хостом — target `http://host.docker.internal:8000`.
- Staging/prod: тот же origin (FRONT получает API за тем же доменом/reverse-proxy); прямой cross-origin браузером без CORS-бандла не работает. CORS — отдельная задача только по решению владельца.

---

## 9. Демо-данные

```bash
docker compose exec app php bin/console app:seed:demo
```

- Состав: ~50 пользователей, ~200 коллекций (по 50 на тему), 1000 айтемов, 40 тегов, лайки и комментарии; точный контракт — золотой отпечаток `DemoStoryTest`.
- Команда **полностью заменяет** содержимое dev/test-БД (каскадное удаление пользователей/тегов → загрузка → пересборка индексов). В `prod` guard по окружению — не запускается.
- Учётки: `admin@example.com` (admin), `user01@example.com`…`user49@example.com` (user), пароль у всех — `password123`.
- UUID эфемерны (генерируются при каждом сиде): не храните их в фикстурах/закладках, ходите через `GET /api/collections`, `GET /api/collections/{id}/items`, поиск.
- `--skip-search` пропускает пересборку индексов: база заменена, индекс содержит документы удалённых строк. Перед использованием поиска обязательно:

```bash
docker compose exec app php bin/console search:reindex --reset
```

- Обычный `search:reindex` (без `--reset`) делает upsert и **не удаляет** ghost-документы; после удалений/`--skip-search` всегда `--reset`. После outage индексации без удалений достаточно обычного `search:reindex`.
- Для старого Docker-volume Meilisearch (до v1.55) контейнер откажется стартовать: одноразово `docker compose run --rm --entrypoint "" meilisearch meilisearch --upgrade-db`, затем `search:reindex`. На свежем volume это не нужно.

---

## 10. Примеры запросов и troubleshooting

### 10.1. Сквозной curl-сценарий (bash/Git Bash)

```bash
BASE=http://localhost:8000

# login
TOKEN=$(curl -fsS -X POST $BASE/api/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"password123"}' | jq -r .access_token)

# создать коллекцию
COLLECTION_ID=$(curl -fsS -X POST $BASE/api/collections \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"name":"Frontend demo","theme":"books","description":"created from docs"}' | jq -r .id)

# создать айтем со всеми типами слотов и тегами
curl -fsS -X POST $BASE/api/collections/$COLLECTION_ID/items \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"name":"Dune","tags":["scifi","classic"],"slots":[
        {"type":"text","slot":1,"value":"Frank Herbert"},
        {"type":"number","slot":1,"value":1965},
        {"type":"bool","slot":1,"value":true},
        {"type":"date","slot":1,"value":"1965-08-01"}
      ]}'

# поиск и logout
curl -fsS "$BASE/api/search/items?q=dune" -H "Authorization: Bearer $TOKEN"
curl -fsS -o /dev/null -w '%{http_code}\n' -X POST $BASE/api/logout -H "Authorization: Bearer $TOKEN"
```

> В PowerShell используйте `curl.exe`, а `jq` замените на `ConvertFrom-Json` (§1.3). Обратите внимание: `1965` и `true` — JSON-число и JSON-булево, не строки. Для `tags[]` в query повторите `tags[]=scifi&tags[]=classic` (§2.4). Индексация асинхронна (движок принимает задачу `addDocuments` и отвечает сразу): сразу после `POST .../items` поиск может ещё не видеть айтем — повторите запрос через секунду/дождитесь завершения задачи движка.

### 10.2. Troubleshooting

| Симптом | Причина и решение |
|---|---|
| `Class "..." not found` / `bin/console` падает на свежем клоне | пропущен `docker compose exec app composer install` |
| login → 500 | JWT-ключи созданы root с 0600 → `docker compose exec app chown www-data:www-data config/jwt/private.pem config/jwt/public.pem` + `chmod 600`/`644`; или сменили `JWT_PASSPHRASE` после генерации → удалить `config/jwt/*.pem` и перегенерировать |
| 500 на cache/log/permission | `docker compose exec app chown -R www-data:www-data var` |
| seed упал на счётчиках / индекс пуст | дождаться `curl http://localhost:7700/health`, повторить `app:seed:demo`; при `--skip-search` — `search:reindex --reset` |
| фильтрованный поиск 500 `invalid_search_filter` | fresh engine без `search:reindex` (настройки фильтров не запушены) |
| поиск пустой/старый после seed | `--skip-search` или outage; `search:reindex --reset` |
| 401 на публичном чтении при наличии токена | протухший токен в `Authorization`; не шлите после `expiresAt` или повторите без заголовка |
| 401/403 на деактивированном | login → 403 `User account is deactivated`; старый токен → generic 401; очистите сессию |
| 429 даже с верным паролем | исчерпан лимит попыток (считаются все: и успешные, и неуспешные); дождитесь `Retry-After` или локально `docker compose exec redis redis-cli FLUSHALL` |
| запросы уходят на `/api/api/...` | base URL содержит `/api`; оставьте origin/`''` |
| 422 на number/bool слотах | `<input>` дал строку — отправляйте JSON number/boolean, date — ISO-строку |
| «поле не сохранилось» | неизвестные ключи в JSON молча игнорируются (тело только из неизвестных ключей → 422 на коллекциях); проверьте имена по OpenAPI |
| filtered search / guest search странно | свежий индекс: `search:reindex --reset`; `owner=me` только в поиске, не в списках |
| preflight `OPTIONS` 405 / CORS | браузер обращается к `localhost:8000` напрямую; используйте Vite proxy |

---

## 11. Известные ограничения

- Нет загрузки файлов/изображений: `Collection.image` — только строковое поле.
- Нет refresh/revocation JWT: TTL 3600с, logout клиентский; нет `/api/me`.
- Нет `total`/result count в списках, нет курсорной пагинации; `details` ошибок не привязаны к полям.
- Нет ETag/optimistic locking — конкурентные правки last-write-wins (кроме админских 409).
- Нет realtime/WebSocket; динамические поля коллекций (`CollectionField`) в API не реализованы (сущность дормантна) — слоты фиксированные.
- Markdown комментариев не рендерится и не санитизируется сервером (забота клиента, §6.6).
- Framework 404/405 вне канонического конверта (§7.2).
- Индексация поиска fail-open (после outage индекс может отставать до `search:reindex`); чтение поиска при мёртвом движке → 500.
- `/api/doc*` существуют только в dev; в prod документированный контракт — `public/api/openapi.json`.
