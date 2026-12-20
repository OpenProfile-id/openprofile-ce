<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Private account credential. Never add it to the profile or session user. */
#[ORM\Entity]
#[ORM\Table(name: 'account_passkey')]
#[ORM\Index(name: 'idx_passkey_user', columns: ['user_id'])]
class Passkey
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 60)]
    private string $label;

    #[ORM\Column(type: Types::TEXT)]
    private string $credential;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    public function __construct(User $user, string $label, string $rawId, string $credential)
    {
        $this->id = self::idFor($rawId);
        $this->user = $user;
        $this->label = $label;
        $this->credential = $credential;
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function idFor(string $rawId): string { return hash('sha256', $rawId); }
    public function getId(): string { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getLabel(): string { return $this->label; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getLastUsedAt(): ?\DateTimeImmutable { return $this->lastUsedAt; }
    public function credential(): string { return $this->credential; }

    public function markUsed(string $credential): void
    {
        $this->credential = $credential;
        $this->lastUsedAt = new \DateTimeImmutable();
    }
}
