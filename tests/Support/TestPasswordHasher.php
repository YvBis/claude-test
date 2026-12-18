<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\User\Service\PasswordHasherInterface;
use App\Domain\User\ValueObject\PasswordHash;
use App\Infrastructure\Security\BcryptPasswordHasher;

/**
 * Test double for the hasher port: real bcrypt at cost 4 (fast fixtures) and
 * recordings of calls so service tests can assert the port arguments.
 */
final class TestPasswordHasher implements PasswordHasherInterface
{
    public const int COST = 4;

    /** @var list<string> */
    public array $hashedPlainPasswords = [];

    /** @var list<array{PasswordHash, string}> */
    public array $verifiedCalls = [];

    private BcryptPasswordHasher $hasher;

    public function __construct(int $cost = self::COST)
    {
        $this->hasher = new BcryptPasswordHasher($cost);
    }

    public static function fixtureHash(string $plainPassword): PasswordHash
    {
        return (new BcryptPasswordHasher(self::COST))->hash($plainPassword);
    }

    public function hash(string $plainPassword): PasswordHash
    {
        $this->hashedPlainPasswords[] = $plainPassword;

        return $this->hasher->hash($plainPassword);
    }

    public function verify(PasswordHash $hash, string $plainPassword): bool
    {
        $this->verifiedCalls[] = [$hash, $plainPassword];

        return $this->hasher->verify($hash, $plainPassword);
    }

    public function needsRehash(PasswordHash $hash): bool
    {
        return $this->hasher->needsRehash($hash);
    }
}
