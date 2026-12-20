<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Storage only. World ID records are excluded from verification and public output. */
#[ORM\Entity]
#[ORM\Table(name: 'world_id_verification')]
#[ORM\Index(name: 'idx_world_id_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_world_id_profile', columns: ['profile_id'])]
#[ORM\UniqueConstraint(name: 'uniq_world_id_nullifier_scope', columns: ['environment', 'rp_id', 'action', 'nullifier'])]
#[ORM\UniqueConstraint(name: 'uniq_world_id_profile_scope', columns: ['environment', 'rp_id', 'action', 'profile_id'])]
#[ORM\UniqueConstraint(name: 'uniq_world_id_user_scope', columns: ['environment', 'rp_id', 'action', 'user_id'])]
class WorldIdVerification
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Profile $profile;

    #[ORM\Column(length: 64)]
    private string $appId;

    #[ORM\Column(length: 32)]
    private string $rpId;

    #[ORM\Column(length: 100)]
    private string $action;

    #[ORM\Column(length: 12)]
    private string $environment;

    // Canonical 256-bit integer encoding. MySQL DECIMAL cannot hold 78 digits.
    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $nullifier;

    #[ORM\Column(length: 3)]
    private string $protocolVersion = '4.0';

    #[ORM\Column(options: ['default' => false])]
    private bool $showPublicBadge = false;

    #[ORM\Column]
    private \DateTimeImmutable $verifiedAt;

    public function __construct(User $user, Profile $profile, string $appId, string $rpId, string $action, string $environment, string $nullifier)
    {
        if (!$profile->isPerson() || !in_array($environment, ['production', 'staging'], true)) {
            throw new \InvalidArgumentException('World ID verification is only available for personal profiles.');
        }
        if (!preg_match('/^[0-9a-f]{64}$/D', $nullifier)) {
            throw new \InvalidArgumentException('World ID nullifiers must use their canonical integer encoding.');
        }
        $this->user = $user;
        $this->profile = $profile;
        $this->appId = $appId;
        $this->rpId = $rpId;
        $this->action = $action;
        $this->environment = $environment;
        $this->nullifier = $nullifier;
        $this->verifiedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getProfile(): Profile { return $this->profile; }
    public function getAppId(): string { return $this->appId; }
    public function getRpId(): string { return $this->rpId; }
    public function getAction(): string { return $this->action; }
    public function getEnvironment(): string { return $this->environment; }
    public function getNullifier(): string { return $this->nullifier; }
    public function getProtocolVersion(): string { return $this->protocolVersion; }
    public function getVerifiedAt(): \DateTimeImmutable { return $this->verifiedAt; }
    public function isPublicBadgeVisible(): bool { return $this->showPublicBadge && $this->environment === 'production'; }

    public function setShowPublicBadge(bool $visible): void
    {
        if ($visible && $this->environment !== 'production') {
            throw new \InvalidArgumentException('Test verification cannot be displayed as a public humanity badge.');
        }
        $this->showPublicBadge = $visible;
    }
}
