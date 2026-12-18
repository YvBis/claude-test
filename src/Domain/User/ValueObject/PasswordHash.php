<?php

declare(strict_types=1);

namespace App\Domain\User\ValueObject;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Embeddable]
final readonly class PasswordHash implements \Stringable
{
    /**
     * API-policy bounds shared by DTO validation, OpenAPI and the hasher
     * adapter. They live here for the same reason as the existing byte cap —
     * moving them to a dedicated policy class is out of scope for 10.27.
     */
    public const int MIN_PLAIN_LENGTH = 8;

    public const int MAX_PLAIN_LENGTH = 255;

    public const int BCRYPT_MAX_BYTES = 72;

    /**
     * Storage bound for the hash column: bcrypt hashes are 60 chars, 255 is
     * headroom. Not a validation bound — the plain-text limit lives above.
     */
    public const int MAX_HASH_LENGTH = 255;

    #[ORM\Column(name: 'hash', type: 'string', length: self::MAX_HASH_LENGTH)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 60, max: self::MAX_HASH_LENGTH)]
    private string $hash;

    private function __construct(string $hash)
    {
        $this->hash = $hash;
    }

    public static function fromHash(string $hash): self
    {
        if (!self::isValidHash($hash)) {
            throw new \InvalidArgumentException('Invalid password hash format');
        }

        return new self($hash);
    }

    private static function isValidHash(string $hash): bool
    {
        return 1 === \preg_match('/^\$2[aby]\$\d{2}\$[\.\/A-Za-z0-9]{53}$/', $hash);
    }

    public function value(): string
    {
        return $this->hash;
    }

    public function equals(self $other): bool
    {
        return $this->hash === $other->hash;
    }

    #[\Override]
    public function __toString(): string
    {
        return '***';
    }
}
