<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Security;

use App\Application\User\Service\PasswordHasherInterface;
use App\Domain\User\Entity\User;
use App\Domain\User\ValueObject\Email;
use App\Domain\User\ValueObject\PasswordHash;
use App\Domain\User\ValueObject\Role;
use App\Domain\User\ValueObject\UserId;
use App\Infrastructure\Security\BcryptPasswordHasher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * 10.27: the alias, the scalar parameter and the YAML cost mirror are wiring
 * risks a stubbed unit test cannot prove, so boot the kernel and use both
 * hashers from the container.
 */
final class PasswordHasherWiringTest extends KernelTestCase
{
    public function testPortResolvesToBcryptAdapterWithConfiguredCost(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $hasher = $container->get(PasswordHasherInterface::class);
        $configuredCost = (int) $container->getParameter('password.bcrypt_cost');

        self::assertInstanceOf(BcryptPasswordHasher::class, $hasher);
        self::assertSame(13, $configuredCost);
        $hash = $hasher->hash('password123');
        self::assertMatchesRegularExpression('/^\$2[aby]\$13\$/', $hash->value());
    }

    public function testFrameworkHasherMirrorsTheSameCostParameter(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        /** @var PasswordHasherFactoryInterface $factory */
        $factory = $container->get(PasswordHasherFactoryInterface::class);
        $user = $this->createUserWithPlaceholderHash();

        $frameworkHasher = $factory->getPasswordHasher($user);
        $hash = $frameworkHasher->hash('password123');

        self::assertMatchesRegularExpression('/^\$2[aby]\$13\$/', $hash);
    }

    private function createUserWithPlaceholderHash(): User
    {
        return new User(
            id: UserId::generate()->toBytes(),
            name: 'Wiring User',
            email: Email::fromString('wiring@example.com'),
            passwordHash: PasswordHash::fromHash('$2y$13$'.\str_repeat('a', 53)),
            role: Role::user(),
            isActive: true,
        );
    }
}
