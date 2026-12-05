<?php

declare(strict_types=1);

namespace App\Application\User\Service;

use App\Domain\User\Entity\User;

/**
 * Issues signed access tokens for authenticated users.
 *
 * The port knows nothing about JWT: the token format and lifetime belong to
 * the adapter, which reads both from the same bundle configuration.
 */
interface TokenIssuerInterface
{
    public function issue(User $user): IssuedToken;
}
