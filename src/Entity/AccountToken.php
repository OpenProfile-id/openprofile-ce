<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AccountTokenType;
use App\Repository\AccountTokenRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AccountTokenRepository::class)]
#[ORM\Table(name: 'account_token')]
class AccountToken
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'tokens')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(enumType: AccountTokenType::class)]
    private AccountTokenType $type;

    #[ORM\Column(length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $consumedAt = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $payload = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, mixed>|null $payload */
    public function __construct(User $user, AccountTokenType $type, string $tokenHash, \DateTimeImmutable $expiresAt, ?array $payload = null)
    {
        $this->user = $user;
        $this->type = $type;
        $this->tokenHash = $tokenHash;
        $this->expiresAt = $expiresAt;
        // Capabilities must stop working after either login credential changes.
        // The fingerprint also makes tokens issued before this safeguard invalid.
        $this->payload = array_merge($payload ?? [], ['credentialFingerprint' => $this->credentialFingerprint()]);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getType(): AccountTokenType { return $this->type; }
    public function getTokenHash(): string { return $this->tokenHash; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function getConsumedAt(): ?\DateTimeImmutable { return $this->consumedAt; }
    /** @return array<string, mixed>|null */
    public function getPayload(): ?array { return $this->payload; }
    public function isUsable(): bool
    {
        $fingerprint = $this->payload['credentialFingerprint'] ?? null;
        return !$this->user->isSuspended()
            && $this->consumedAt === null
            && $this->expiresAt > new \DateTimeImmutable()
            && is_string($fingerprint)
            && hash_equals($this->credentialFingerprint(), $fingerprint);
    }
    public function consume(): void { $this->consumedAt = new \DateTimeImmutable(); }

    private function credentialFingerprint(): string
    {
        return hash('sha256', $this->user->getEmail()."\0".$this->user->getPassword());
    }
}
