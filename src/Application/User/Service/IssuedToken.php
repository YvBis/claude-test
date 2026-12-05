<?php

declare(strict_types=1);

namespace App\Application\User\Service;

/**
 * A signed access token together with its advertised lifetime.
 *
 * Composed by the adapter, which reads both halves from the same bundle
 * configuration — so expiresIn cannot drift from the real token lifetime.
 */
final readonly class IssuedToken
{
    public function __construct(
        public string $token,
        public int $expiresIn,
    ) {
    }
}
