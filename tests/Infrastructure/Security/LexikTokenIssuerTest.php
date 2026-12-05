<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Security;

use App\Application\User\Service\IssuedToken;
use App\Application\User\Service\TokenIssuerInterface;
use App\Domain\User\Entity\User;
use App\Domain\User\ValueObject\Email;
use App\Domain\User\ValueObject\PasswordHash;
use App\Domain\User\ValueObject\Role;
use App\Domain\User\ValueObject\UserId;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * 10.11: the adapter is thin, but the risk is in its wiring — the alias and
 * the container parameter — which a stubbed unit test cannot prove. So this
 * test boots the kernel and takes the port from the container.
 */
final class LexikTokenIssuerTest extends KernelTestCase
{
    public function testIssueReturnsTokenWithTheConfiguredLifetime(): void
    {
        self::bootKernel();
        $issuer = self::getContainer()->get(TokenIssuerInterface::class);
        $expectedTtl = (int) self::getContainer()->getParameter('lexik_jwt_authentication.token_ttl');

        $issued = $issuer->issue($this->createUser());

        self::assertInstanceOf(IssuedToken::class, $issued);
        self::assertNotSame('', $issued->token);
        self::assertSame($expectedTtl, $issued->expiresIn);
    }

    public function testIssuedTokenCarriesTheUserEmailAsIdentity(): void
    {
        self::bootKernel();
        $issuer = self::getContainer()->get(TokenIssuerInterface::class);
        $encoder = self::getContainer()->get(JWTEncoderInterface::class);

        $issued = $issuer->issue($this->createUser('jane@example.com'));

        $payload = $encoder->decode($issued->token);
        $identity = $payload['username'] ?? $payload['user_identifier'] ?? null;

        self::assertSame('jane@example.com', $identity);
        $lifetime = ($payload['exp'] ?? 0) - ($payload['iat'] ?? 0);
        self::assertSame($issued->expiresIn, $lifetime);
    }

    private function createUser(string $email = 'john@example.com'): User
    {
        return new User(
            id: UserId::generate()->toBytes(),
            name: 'John Doe',
            email: Email::fromString($email),
            passwordHash: PasswordHash::createFromPlain('securePassword123'),
            role: Role::user(),
            isActive: true,
        );
    }
}
