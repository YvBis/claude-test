<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Api\Controller;

use App\Domain\User\Entity\User;
use App\Domain\User\ValueObject\Email;
use App\Domain\User\ValueObject\PasswordHash;
use App\Domain\User\ValueObject\Role;
use App\Domain\User\ValueObject\UserId;
use App\Infrastructure\Api\Controller\AbstractApiController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * 10.12: the identity guard is unreachable over HTTP — the firewall answers
 * anonymous requests before any controller runs — so the contract is pinned
 * here rather than through a request that would prove only the firewall.
 */
final class ControllerIdentityGuardTest extends TestCase
{
    public function testReturnsTheAuthenticatedUser(): void
    {
        $user = $this->createUser();

        self::assertSame($user, $this->controller($user)->callGetUserOrThrow());
    }

    public function testThrowsForAnAnonymousCaller(): void
    {
        try {
            $this->controller(null)->callGetUserOrThrow();
            self::fail('Expected an UnauthorizedHttpException.');
        } catch (UnauthorizedHttpException $exception) {
            self::assertSame(401, $exception->getStatusCode());
        }
    }

    public function testThrowsForAForeignSecuritySubject(): void
    {
        $foreign = new class () implements UserInterface {
            public function getUserIdentifier(): string
            {
                return 'someone-else';
            }

            public function getRoles(): array
            {
                return ['ROLE_USER'];
            }

            public function eraseCredentials(): void
            {
            }
        };

        $this->expectException(UnauthorizedHttpException::class);

        $this->controller($foreign)->callGetUserOrThrow();
    }

    private function controller(?UserInterface $subject): AbstractApiController
    {
        return new class ($subject) extends AbstractApiController {
            public function __construct(private readonly ?UserInterface $subject)
            {
            }

            public function callGetUserOrThrow(): User
            {
                return $this->getUserOrThrow();
            }

            protected function getUser(): ?UserInterface
            {
                return $this->subject;
            }
        };
    }

    private function createUser(): User
    {
        return new User(
            id: UserId::generate()->toBytes(),
            name: 'John Doe',
            email: Email::fromString('john@example.com'),
            passwordHash: PasswordHash::createFromPlain('securePassword123'),
            role: Role::user(),
            isActive: true,
        );
    }
}
