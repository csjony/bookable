<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Only a SHA-256 hash of each token is stored, so a database leak gives away no working tokens. */
#[ORM\Entity]
#[ORM\Table(name: 'api_tokens')]
class ApiToken
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(length: 64, unique: true)]
        private string $tokenHash,
        #[ORM\Column(length: 180)]
        private string $email,
        #[ORM\Column]
        private bool $admin = false,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
