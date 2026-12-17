<?php

declare(strict_types=1);

namespace App\Tests\Application\User\Service;

use App\Application\User\DTO\LoginResult;
use App\Application\User\DTO\LoginUserDTO;
use App\Application\User\Service\AuthenticationService;
use App\Application\User\Service\IssuedToken;
use App\Application\User\Service\TokenIssuerInterface;
use App\Domain\User\Entity\User;
use App\Domain\User\Exception\InvalidCredentialsException;
use App\Domain\User\Exception\UserDeactivatedException;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\ValueObject\Email;
use App\Domain\User\ValueObject\Role;
use App\Domain\User\ValueObject\UserId;
use App\Tests\Support\TestPasswordHasher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class AuthenticationServiceTest extends TestCase
{
    private UserRepositoryInterface $userRepository;
    private TokenIssuerInterface $tokenIssuer;
    private TestPasswordHasher $passwordHasher;
    private AuthenticationService $service;

    protected function setUp(): void
    {
        $this->userRepository = $this->createMock(UserRepositoryInterface::class);
        $this->tokenIssuer = $this->createMock(TokenIssuerInterface::class);
        $this->passwordHasher = new TestPasswordHasher();
        $this->service = new AuthenticationService($this->userRepository, $this->tokenIssuer, $this->passwordHasher);
    }

    public function testAuthenticateReturnsLoginResult(): void
    {
        $dto = new LoginUserDTO('john@example.com', 'securePassword123');

        $user = $this->createUser('John Doe', 'john@example.com', 'securePassword123');

        $this->userRepository
            ->expects($this->once())
            ->method('findByEmail')
            ->with($this->callback(static function (Email $email): bool {
                return 'john@example.com' === $email->value();
            }))
            ->willReturn($user);

        $this->tokenIssuer
            ->expects($this->once())
            ->method('issue')
            ->with($user)
            ->willReturn(new IssuedToken('mocked.jwt.token', 7200));

        $result = $this->service->authenticate($dto);

        $this->assertInstanceOf(LoginResult::class, $result);
        $this->assertSame('mocked.jwt.token', $result->accessToken);
        $this->assertSame('Bearer', $result->tokenType);
        $this->assertSame(7200, $result->expiresIn);
        $this->assertSame($user, $result->user);
        self::assertSame(
            [[$user->getPasswordHash(), 'securePassword123']],
            $this->passwordHasher->verifiedCalls,
            'AuthenticationService must verify the DTO plain password against the stored password hash through the port.',
        );
    }

    public function testAuthenticateThrowsWhenUserNotFound(): void
    {
        $dto = new LoginUserDTO('notfound@example.com', 'securePassword123');

        $this->userRepository
            ->expects($this->once())
            ->method('findByEmail')
            ->willReturn(null);

        $this->expectException(InvalidCredentialsException::class);
        $this->expectExceptionMessage('Invalid credentials for email: notfound@example.com');

        $this->service->authenticate($dto);
    }

    public function testAuthenticateThrowsWhenUserDeactivated(): void
    {
        $dto = new LoginUserDTO('john@example.com', 'securePassword123');

        $user = $this->createUser('John Doe', 'john@example.com', 'securePassword123');
        $user->deactivate();

        $this->userRepository
            ->expects($this->once())
            ->method('findByEmail')
            ->willReturn($user);

        $this->expectException(UserDeactivatedException::class);
        $this->expectExceptionMessageMatches('/User .* is deactivated/');

        $this->service->authenticate($dto);
    }

    public function testAuthenticateThrowsWhenPasswordInvalid(): void
    {
        $dto = new LoginUserDTO('john@example.com', 'wrongPassword123');

        $user = $this->createUser('John Doe', 'john@example.com', 'securePassword123');

        $this->userRepository
            ->expects($this->once())
            ->method('findByEmail')
            ->willReturn($user);

        try {
            $this->service->authenticate($dto);
            self::fail('Expected InvalidCredentialsException');
        } catch (InvalidCredentialsException $exception) {
            self::assertSame('Invalid credentials for email: john@example.com', $exception->getMessage());
            self::assertSame(
                [[$user->getPasswordHash(), 'wrongPassword123']],
                $this->passwordHasher->verifiedCalls,
            );
        }
    }

    public function testAuthenticateTrimsAndLowercasesEmail(): void
    {
        $dto = new LoginUserDTO('  JOHN@EXAMPLE.COM  ', 'securePassword123');

        $user = $this->createUser('John Doe', 'john@example.com', 'securePassword123');

        $this->userRepository
            ->expects($this->once())
            ->method('findByEmail')
            ->with($this->callback(static function (Email $email): bool {
                return 'john@example.com' === $email->value();
            }))
            ->willReturn($user);

        $this->tokenIssuer
            ->method('issue')
            ->willReturn(new IssuedToken('mocked.jwt.token', 7200));

        $this->service->authenticate($dto);
    }

    private function createUser(string $name, string $email, string $password): User
    {
        $emailVo = Email::fromString($email);
        $passwordHash = TestPasswordHasher::fixtureHash($password);
        $role = Role::user();

        return new User(
            id: UserId::generate()->toBytes(),
            name: $name,
            email: $emailVo,
            passwordHash: $passwordHash,
            role: $role,
            isActive: true
        );
    }
}
