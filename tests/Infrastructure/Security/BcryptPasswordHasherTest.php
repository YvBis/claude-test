<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Security;

use App\Domain\User\ValueObject\PasswordHash;
use App\Infrastructure\Security\BcryptPasswordHasher;
use PHPUnit\Framework\TestCase;

final class BcryptPasswordHasherTest extends TestCase
{
    public function testHashCreatesBcryptHashAtConfiguredCost(): void
    {
        $hash = (new BcryptPasswordHasher(4))->hash('password123');

        self::assertInstanceOf(PasswordHash::class, $hash);
        self::assertMatchesRegularExpression('/^\$2[aby]\$04\$/', $hash->value());
        self::assertSame(60, \strlen($hash->value()));
    }

    public function testHashThrowsOnShortPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('8 characters');

        (new BcryptPasswordHasher(4))->hash('short');
    }

    public function testHashThrowsOnEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new BcryptPasswordHasher(4))->hash('');
    }

    public function testHashThrowsWhenPasswordExceedsBcryptInputBytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(PasswordHash::BCRYPT_MAX_BYTES.' bytes');

        (new BcryptPasswordHasher(4))->hash(\str_repeat('a', PasswordHash::BCRYPT_MAX_BYTES + 1));
    }

    public function testHashAcceptsExactlyBcryptInputBytes(): void
    {
        $plain = \str_repeat('a', PasswordHash::BCRYPT_MAX_BYTES);
        $hasher = new BcryptPasswordHasher(4);

        $hash = $hasher->hash($plain);

        self::assertTrue($hasher->verify($hash, $plain));
    }

    public function testHashThrowsOnNullByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('null bytes');

        (new BcryptPasswordHasher(4))->hash("password\0tail");
    }

    public function testVerifyReturnsTrueForCorrectPassword(): void
    {
        $hasher = new BcryptPasswordHasher(4);
        $hash = $hasher->hash('mySecurePassword123');

        self::assertTrue($hasher->verify($hash, 'mySecurePassword123'));
    }

    public function testVerifyReturnsFalseForWrongPassword(): void
    {
        $hasher = new BcryptPasswordHasher(4);
        $hash = $hasher->hash('correctPassword123');

        self::assertFalse($hasher->verify($hash, 'wrongPassword123'));
    }

    public function testVerifyIgnoresCostDifferenceBetweenAdapterAndStoredHash(): void
    {
        $lowCostHash = (new BcryptPasswordHasher(4))->hash('password123');

        self::assertTrue((new BcryptPasswordHasher(13))->verify($lowCostHash, 'password123'));
    }

    public function testVerifyDoesNotApplyCreationRules(): void
    {
        $hasher = new BcryptPasswordHasher(4);
        $plain = \str_repeat('b', 100);
        $legacyHash = $hasher->hash(\substr($plain, 0, PasswordHash::BCRYPT_MAX_BYTES));

        self::assertFalse($hasher->verify($legacyHash, 'short'));
        self::assertFalse($hasher->verify($legacyHash, "short\0tail"));
        self::assertTrue($hasher->verify($legacyHash, $plain));
        self::assertTrue($hasher->verify($legacyHash, \substr($plain, 0, PasswordHash::BCRYPT_MAX_BYTES)));
    }

    public function testNeedsRehashReturnsFalseForCurrentCost(): void
    {
        $hasher = new BcryptPasswordHasher(4);
        $hash = $hasher->hash('password123');

        self::assertFalse($hasher->needsRehash($hash));
    }

    public function testNeedsRehashReturnsTrueWhenCostDiffersFromHasherCost(): void
    {
        $hash = (new BcryptPasswordHasher(4))->hash('password123');

        self::assertTrue((new BcryptPasswordHasher(5))->needsRehash($hash));
    }
}
