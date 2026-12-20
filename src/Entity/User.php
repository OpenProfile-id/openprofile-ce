<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[UniqueEntity(fields: ['email'], message: 'An account already exists for this email address.')]
#[ORM\HasLifecycleCallbacks]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 254, unique: true)]
    private string $email = '';

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $roles = [];

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $verified = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $suspended = false;

    #[ORM\Column(options: ['default' => 0])]
    private int $authVersion = 0;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $twoFactorSecret = null;

    /** @var list<string>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $twoFactorRecoveryHashes = null;

    #[ORM\Column(nullable: true)]
    private ?int $twoFactorLastStep = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, ProfileMembership> */
    #[ORM\OneToMany(mappedBy: 'user', targetEntity: ProfileMembership::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $memberships;

    /** @var Collection<int, AccountToken> */
    #[ORM\OneToMany(mappedBy: 'user', targetEntity: AccountToken::class, cascade: ['remove'], orphanRemoval: true)]
    private Collection $tokens;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->memberships = new ArrayCollection();
        $this->tokens = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): string { return $this->email; }

    public function setEmail(string $email): self
    {
        $this->email = mb_strtolower(trim($email));
        $this->touch();
        return $this;
    }

    public function getUserIdentifier(): string { return $this->email; }

    /** @return list<string> */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';
        return array_values(array_unique($roles));
    }

    /** @param list<string> $roles */
    public function setRoles(array $roles): self
    {
        $this->roles = $roles;
        $this->touch();
        return $this;
    }

    public function getPassword(): string { return $this->password; }

    public function setPassword(string $password): self
    {
        $this->password = $password;
        $this->touch();
        return $this;
    }

    public function eraseCredentials(): void {}

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        $data = (array) $this;
        // Avoid storing the full password hash in the session while still
        // allowing Symfony to invalidate sessions after a password change.
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);
        // The freshly loaded user is authoritative; never serialize MFA credentials.
        $data["\0".self::class."\0twoFactorSecret"] = $this->isTwoFactorEnabled() ? 'configured' : null;
        $data["\0".self::class."\0twoFactorRecoveryHashes"] = null;
        $data["\0".self::class."\0twoFactorLastStep"] = null;
        return $data;
    }

    public function isVerified(): bool { return $this->verified; }

    public function setVerified(bool $verified): self
    {
        $this->verified = $verified;
        $this->touch();
        return $this;
    }

    public function isTwoFactorEnabled(): bool { return $this->twoFactorSecret !== null; }
    public function getTwoFactorSecret(): ?string { return $this->twoFactorSecret; }
    /** @return list<string> */
    public function getTwoFactorRecoveryHashes(): array { return $this->twoFactorRecoveryHashes ?? []; }
    public function getTwoFactorLastStep(): ?int { return $this->twoFactorLastStep; }
    public function setTwoFactorLastStep(int $step): void { $this->twoFactorLastStep = $step; }
    /** @param list<string> $hashes */
    public function replaceTwoFactorRecoveryHashes(array $hashes): void { $this->twoFactorRecoveryHashes = array_values($hashes); }
    /** @param list<string> $hashes */
    public function enableTwoFactor(string $encryptedSecret, array $hashes, int $step): void
    {
        $this->twoFactorSecret = $encryptedSecret;
        $this->twoFactorRecoveryHashes = array_values($hashes);
        $this->twoFactorLastStep = $step;
        $this->invalidateSessions();
    }
    public function disableTwoFactor(): void
    {
        $this->twoFactorSecret = null;
        $this->twoFactorRecoveryHashes = null;
        $this->twoFactorLastStep = null;
        $this->invalidateSessions();
    }

    public function isSuspended(): bool { return $this->suspended; }
    public function getAuthVersion(): int { return $this->authVersion; }

    public function setSuspended(bool $suspended): self
    {
        if ($this->suspended !== $suspended) {
            $this->suspended = $suspended;
            $this->invalidateSessions();
        }
        return $this;
    }

    public function invalidateSessions(): void
    {
        ++$this->authVersion;
        $this->touch();
    }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** @return Collection<int, ProfileMembership> */
    public function getMemberships(): Collection { return $this->memberships; }

    public function addMembership(ProfileMembership $membership): self
    {
        if (!$this->memberships->contains($membership)) {
            $this->memberships->add($membership);
            $membership->setUser($this);
        }
        return $this;
    }

    public function removeMembership(ProfileMembership $membership): self
    {
        if ($this->memberships->removeElement($membership) && $membership->getUser() === $this) {
            $membership->setUser(null);
        }
        return $this;
    }

    #[ORM\PreUpdate]
    public function updateTimestamp(): void { $this->updatedAt = new \DateTimeImmutable(); }

    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }
}
