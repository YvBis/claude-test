<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\User\Service\PasswordHasherInterface;
use App\Domain\User\ValueObject\PasswordHash;

/**
 * Native bcrypt adapter.
 *
 * `$cost` comes from the `password.bcrypt_cost` parameter so the adapter and
 * the framework hasher mirror in security.yaml read one policy value.
 */
final readonly class BcryptPasswordHasher implements PasswordHasherInterface
{
    public function __construct(
        private int $cost,
    ) {
    }

    public function hash(string $plainPassword): PasswordHash
    {
        if (\strlen($plainPassword) < PasswordHash::MIN_PLAIN_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Password must be at least %d characters', PasswordHash::MIN_PLAIN_LENGTH));
        }

        if (\str_contains($plainPassword, "\0")) {
            throw new \InvalidArgumentException('Password must not contain null bytes');
        }

        if (\strlen($plainPassword) > PasswordHash::BCRYPT_MAX_BYTES) {
            throw new \InvalidArgumentException(\sprintf('Password cannot exceed %d bytes', PasswordHash::BCRYPT_MAX_BYTES));
        }

        return PasswordHash::fromHash(\password_hash($plainPassword, PASSWORD_BCRYPT, ['cost' => $this->cost]));
    }

    public function verify(PasswordHash $hash, string $plainPassword): bool
    {
        return \password_verify($plainPassword, $hash->value());
    }

    public function needsRehash(PasswordHash $hash): bool
    {
        return \password_needs_rehash($hash->value(), PASSWORD_BCRYPT, ['cost' => $this->cost]);
    }
}
