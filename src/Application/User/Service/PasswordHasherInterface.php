<?php

declare(strict_types=1);

namespace App\Application\User\Service;

use App\Domain\User\ValueObject\PasswordHash;

/**
 * Hashes, verifies and upgrades-rehashes passwords.
 *
 * The port knows nothing about bcrypt: the algorithm and cost belong to the
 * adapter, which reads its policy from the container parameter. Verification
 * is deliberately raw — creation rules (min length, NUL, byte cap) apply only
 * to {@see self::hash()}, so legacy passwords longer than 72 bytes keep
 * authenticating through their stored prefix.
 */
interface PasswordHasherInterface
{
    public function hash(string $plainPassword): PasswordHash;

    public function verify(PasswordHash $hash, string $plainPassword): bool;

    public function needsRehash(PasswordHash $hash): bool;
}
