# ADR-0005 — Порт хеширования пароля: native bcrypt-адаптер

- **Дата:** 2026-12-17
- **Статус:** принято
- **Контекст:** `PRD/10.27-password-hasher-port.md`, задача 10.27 (поднята из fwd-36 санкцией владельца 2026-12-10)

## Контекст

До 10.27 `PasswordHash` (Domain VO) сам вызывал `password_hash`/`password_verify`/`password_needs_rehash` с константой `BCRYPT_COST = 13`; фреймворковый hasher из `security.yaml` был мёртвым зеркалом под гардом. Политика (алгоритм, стоимость, рехеш) принадлежала домену, а не инфраструктуре. Прод-путей было два: создание хеша в `RegistrationService` и проверка в `AuthenticationService` (через `User::verifyPassword`).

Владелец 2026-12-17 выбрал: native-адаптер (не Symfony `UserPasswordHasher`), полный порт (`hash`/`verify`/`needsRehash`), удаление `createFromPlain`/`verify`/`needsRehash` из VO, миграцию всех тестовых фикстур на низкостоимостный адаптер, перенос правил plain-пароля в адаптер.

## Решение

1. **Порт** `App\Application\User\Service\PasswordHasherInterface`:
   - `hash(string $plainPassword): PasswordHash` — применяет правила создания (min `PasswordHash::MIN_PLAIN_LENGTH` = 8, NUL, max `PasswordHash::BCRYPT_MAX_BYTES` = 72 байта) с прежними `\InvalidArgumentException`;
   - `verify(PasswordHash $hash, string $plainPassword): bool` — сырой `password_verify`, **без** правил создания и байтового капа: legacy-пароли >72 байт продолжают логиниться полным вводом и 72-байтным префиксом; NUL на логине отсекает DTO-валидация (422);
   - `needsRehash(PasswordHash $hash): bool` — сравнение с cost адаптера.
2. **Адаптер** `App\Infrastructure\Security\BcryptPasswordHasher` (native `password_*`) с `int $cost`; алиас порта и скалярный аргумент объявлены после Security-прототипа в `config/services.yaml` (ловушка 6.4/10.11).
3. **Cost — один параметр:** `password.bcrypt_cost: 13` в `config/services.yaml`; адаптер получает `%password.bcrypt_cost%`; guarded зеркало `security.password_hashers` в `security.yaml` ссылается на `%password.bcrypt_cost%` (boot-проба: фреймворковый `PasswordHasherFactory` собирается и резолвит cost 13; `PasswordHasherWiringTest` резолвит порт и framework factory из контейнера).
4. **VO `PasswordHash`** хранит формат (`fromHash`/regex), `value`/`equals`/`__toString` и API-константы длин; `createFromPlain`, `verify`, `needsRehash`, `BCRYPT_COST` удалены. `User::verifyPassword` удалён; `changePassword` и `PasswordAuthenticatedUserInterface`/`getPassword` остаются (вне скоупа).
5. **Framework hasher** `security.password_hashers` остаётся guarded fallback (User первым, `PasswordAuthenticatedUserInterface: 'auto'` после); `SecurityConfigTest` пинит параметр 13, ссылку/равенство cost, порядок и запрет `when@*`-override. `PasswordHasherWiringTest` доказывает проводку контейнера.
6. **Login-rehash не вводится:** `needsRehash` есть в контракте, но прод-вызовов нет; первый вызов появится с argon2id/per-env миграцией и должен читать cost адаптера.
7. **Тестовые фикстуры** используют `TestPasswordHasher` (реальный `BcryptPasswordHasher(4)`) — 61 исполняемый вызов `createFromPlain` в 31 файле мигрирован; `UserFactory` мемоизирует cost-4 хеш, `DemoFingerprint` хеши паролей не включает. `PasswordByteLimitTest:94` намеренно вызывает `password_hash()` напрямую для legacy-хеша 100-байтного пароля — документированное исключение.

## Последствия

- Домен больше не исполняет `password_*`: cost-политика, хеширование, верификация и рехеш — адаптер и параметр; смена только стоимости — параметр `password.bcrypt_cost` без правки кода. Формат хешей (`$2y$`) и колонка БД не менялись — rollback только `git revert` + `cache:clear`/warmup. Однако VO `PasswordHash` всё ещё хранит bcrypt-специфичный формат `$2[aby]$` и 72-байтовый лимит, а контракт `PasswordHasherInterface` описывает legacy >72-байтную семантику: переход на argon2id — не только замена адаптера, а правка формата VO/контракта и миграция (см. «Что заставит пересмотреть»).
- Крипта адаптера вне mutation/coverage source (`src/Domain`+`src/Application`, infection.json) — компенсируется полными юнит-тестами адаптера и red-proof (NUL, рассинхрон cost).
- `needsRehash` остаётся мёртвым в проде осознанно; это контракт под будущую миграцию.
- `security.yaml` хранит `%password.bcrypt_cost%` — при смене параметра адаптер и фреймворковый fallback меняются вместе; гард ловит литеральный рассинхрон и запрет `when@*` override.
- Триггер пересмотра: argon2id/смена алгоритма, per-env cost, появление реального login-rehash, либо третий потребитель хеша; тогда пересмотреть native-адаптер vs Symfony `UserPasswordHasher` и владение cost.

## Что заставит пересмотреть

1. Появление требования к per-env стоимости или argon2id — пересмотреть формат и миграцию хешей, возможно, перейти на `UserPasswordHasher`.
2. Требование рехешировать при логине — `AuthenticationService` начнёт вызывать `needsRehash` и `changePassword`, нужен явный контракт границы транзакции.
3. Третье место, которому нужен хеш, или не-bcrypt алгоритм — пересмотреть порт/адаптер.
