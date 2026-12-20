<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WorkEmailChallengeRepository;
use Doctrine\ORM\Mapping as ORM;

/** The recipient address and plain capability are deliberately not persisted. */
#[ORM\Entity(repositoryClass: WorkEmailChallengeRepository::class)]
#[ORM\Table(name: 'work_email_challenge')]
#[ORM\UniqueConstraint(name: 'uniq_work_email_token', columns: ['token_hash'])]
class WorkEmailChallenge
{
    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $id;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Profile $profile;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Profile $organization;
    #[ORM\Column(length: 253)]
    private string $domain;
    #[ORM\Column(length: 64)]
    private string $tokenHash;
    #[ORM\Column(length: 64)]
    private string $credentialFingerprint;
    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $consumedAt = null;
    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $user, Profile $profile, Profile $organization, string $domain, string $tokenHash)
    {
        $this->id = bin2hex(random_bytes(16));
        $this->user = $user;
        $this->profile = $profile;
        $this->organization = $organization;
        $this->domain = $domain;
        $this->tokenHash = $tokenHash;
        $this->credentialFingerprint = $this->fingerprint();
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = $this->createdAt->modify('+30 minutes');
    }
    public function getId(): string { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getProfile(): Profile { return $this->profile; }
    public function getOrganization(): Profile { return $this->organization; }
    public function getDomain(): string { return $this->domain; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function getConsumedAt(): ?\DateTimeImmutable { return $this->consumedAt; }
    public function isUsable(): bool { return $this->consumedAt === null && $this->expiresAt > new \DateTimeImmutable() && !$this->profile->isDeleted() && $this->user->isVerified() && hash_equals($this->credentialFingerprint, $this->fingerprint()); }
    public function consume(): void { $this->consumedAt = new \DateTimeImmutable(); }
    private function fingerprint(): string { return hash('sha256', $this->user->getEmail()."\0".$this->user->getPassword()); }
}
