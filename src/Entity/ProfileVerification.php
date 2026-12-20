<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProfileVerificationRepository;
use Doctrine\ORM\Mapping as ORM;

/** Server-owned evidence. Neither draft JSON nor a provider's display name is trusted here. */
#[ORM\Entity(repositoryClass: ProfileVerificationRepository::class)]
#[ORM\Table(name: 'profile_verification')]
#[ORM\UniqueConstraint(name: 'uniq_profile_verification_subject', columns: ['profile_id', 'kind', 'subject_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_profile_verification_external', columns: ['external_key'])]
class ProfileVerification
{
    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Profile $profile;

    #[ORM\Column(length: 24)]
    private string $kind;

    #[ORM\Column(length: 2048)]
    private string $subject;

    #[ORM\Column(length: 64)]
    private string $subjectHash;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $externalKey = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $details = [];

    #[ORM\Column(length: 16)]
    private string $status = 'pending';

    #[ORM\Column(name: 'is_public', options: ['default' => false])]
    private bool $public = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verifiedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Profile $profile, string $kind, string $subject)
    {
        $this->id = bin2hex(random_bytes(16));
        $this->profile = $profile;
        $this->kind = $kind;
        $this->subject = $subject;
        $this->subjectHash = hash('sha256', $subject);
        $this->createdAt = $this->updatedAt = $this->expiresAt = new \DateTimeImmutable();
    }

    public function getId(): string { return $this->id; }
    public function getProfile(): Profile { return $this->profile; }
    public function getKind(): string { return $this->kind; }
    public function getSubject(): string { return $this->subject; }
    public function getExternalKey(): ?string { return $this->externalKey; }
    /** @return array<string, mixed> */
    public function getDetails(): array { return $this->details; }
    public function getStatus(): string { return $this->status !== 'revoked' && $this->expiresAt <= new \DateTimeImmutable() ? 'expired' : $this->status; }
    public function getStoredStatus(): string { return $this->status; }
    public function isPublic(): bool { return $this->public; }
    public function getVerifiedAt(): ?\DateTimeImmutable { return $this->verifiedAt; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function isCurrent(): bool { return !$this->profile->isDeleted() && $this->status === 'verified' && $this->expiresAt > new \DateTimeImmutable(); }

    /** @param array<string, mixed> $details */
    public function pending(array $details, \DateTimeImmutable $expiresAt): void
    {
        $this->details = $details;
        $this->status = 'pending';
        $this->verifiedAt = null;
        $this->externalKey = null;
        $this->expiresAt = $expiresAt;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** @param array<string, mixed> $details */
    public function verify(array $details, \DateTimeImmutable $expiresAt, ?string $externalKey): void
    {
        $this->details = $details;
        $this->status = 'verified';
        $this->verifiedAt = $this->updatedAt = new \DateTimeImmutable();
        $this->expiresAt = $expiresAt;
        $this->externalKey = $externalKey;
    }

    public function markWebsiteRenewalFailed(): void
    {
        // A failed attempt affects the retry queue, never the last successful check or its expiry.
        $this->details['renewal'] = 'failed';
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function setPublic(bool $public): void { $this->public = $public; $this->updatedAt = new \DateTimeImmutable(); }
    public function revoke(): void
    {
        $this->status = 'revoked';
        $this->public = false;
        $this->externalKey = null;
        $this->details = [];
        $this->updatedAt = new \DateTimeImmutable();
    }
}
