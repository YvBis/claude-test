<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\User\Service\IssuedToken;
use App\Application\User\Service\TokenIssuerInterface;
use App\Domain\User\Entity\User;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;

/**
 * Signs access tokens with the Lexik JWT bundle.
 *
 * The TTL comes from the same container parameter the bundle uses for the
 * token's exp claim, so the advertised lifetime matches the real one.
 */
final readonly class LexikTokenIssuer implements TokenIssuerInterface
{
    public function __construct(
        private JWTTokenManagerInterface $jwtManager,
        private int $tokenTtl,
    ) {
    }

    public function issue(User $user): IssuedToken
    {
        return new IssuedToken($this->jwtManager->create($user), $this->tokenTtl);
    }
}
