<?php

declare(strict_types=1);

namespace App\Tests\Domain\User\ValueObject;

use App\Domain\User\ValueObject\PasswordHash;
use App\Tests\Support\TestPasswordHasher;
use PHPUnit\Framework\TestCase;

final class PasswordHashTest extends TestCase
{
    public function testFromHashAcceptsValidBcryptHash(): void
    {
        $hash = TestPasswordHasher::fixtureHash('password123');
        $restored = PasswordHash::fromHash($hash->value());

        $this->assertEquals($hash->value(), $restored->value());
    }

    public function testFromHashThrowsOnInvalidFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid password hash format');

        PasswordHash::fromHash('invalid-hash');
    }

    public function testFromHashThrowsOnMd5(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PasswordHash::fromHash(\md5('password'));
    }

    public function testValueReturnsHash(): void
    {
        $hash = TestPasswordHasher::fixtureHash('password123');

        self::assertMatchesRegularExpression('/^\$2[aby]\$\d{2}\$/', $hash->value());
    }

    public function testEqualsReturnsTrueForSameHash(): void
    {
        $hash1 = TestPasswordHasher::fixtureHash('samePassword123');
        $restored = PasswordHash::fromHash($hash1->value());

        self::assertTrue($hash1->equals($restored));
    }

    public function testEqualsReturnsFalseForDifferentHashes(): void
    {
        $hash1 = TestPasswordHasher::fixtureHash('password123');
        $hash2 = TestPasswordHasher::fixtureHash('differentPassword123');

        self::assertFalse($hash1->equals($hash2));
    }

    public function testCastToStringHidesHash(): void
    {
        $hash = TestPasswordHasher::fixtureHash('password123');

        self::assertEquals('***', (string) $hash);
    }
}
