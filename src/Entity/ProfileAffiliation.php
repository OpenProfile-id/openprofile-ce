<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProfileAffiliationRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ProfileAffiliationRepository::class)]
#[ORM\Table(name: 'profile_affiliation')]
#[ORM\UniqueConstraint(name: 'uniq_profile_affiliation_pair', columns: ['person_id', 'organization_id'])]
class ProfileAffiliation
{
    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $id;

    #[ORM\Version]
    #[ORM\Column(type: 'integer')]
    private int $version = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Profile $person;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Profile $organization;

    #[ORM\Column(length: 40)]
    private string $requestedBy;

    #[ORM\Column(length: 16)]
    private string $status = 'pending';

    #[ORM\Column(options: ['default' => false])]
    private bool $personPublic = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $organizationPublic = false;

    #[ORM\Column]
    private \DateTimeImmutable $requestedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    public function __construct(Profile $person, Profile $organization, Profile $requestedBy)
    {
        $this->id = bin2hex(random_bytes(16));
        $this->person = $person;
        $this->organization = $organization;
        $this->request($requestedBy);
    }

    public function getId(): string { return $this->id; }
    public function getPerson(): Profile { return $this->person; }
    public function getOrganization(): Profile { return $this->organization; }
    public function getRequestedBy(): string { return $this->requestedBy; }
    public function getStatus(): string { return in_array($this->status, ['pending', 'confirmed'], true) && $this->expiresAt <= new \DateTimeImmutable() ? 'expired' : $this->status; }
    public function getRequestedAt(): \DateTimeImmutable { return $this->requestedAt; }
    public function getConfirmedAt(): ?\DateTimeImmutable { return $this->confirmedAt; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function includes(Profile $profile): bool { return in_array($profile->getPublicId(), [$this->person->getPublicId(), $this->organization->getPublicId()], true); }
    public function isPublicFor(Profile $profile): bool { return $profile->getPublicId() === $this->person->getPublicId() ? $this->personPublic : ($profile->getPublicId() === $this->organization->getPublicId() && $this->organizationPublic); }
    public function isPublicTogether(): bool { return $this->personPublic && $this->organizationPublic; }
    public function isCurrent(): bool { return $this->getStatus() === 'confirmed' && $this->person->isPublished() && $this->organization->isPublished(); }
    public function request(Profile $requester): void
    {
        if (!$this->includes($requester)) throw new \InvalidArgumentException('This profile is not part of the affiliation.');
        $this->requestedBy = $requester->getPublicId();
        $this->status = 'pending';
        $this->personPublic = $this->organizationPublic = false;
        $this->requestedAt = new \DateTimeImmutable();
        $this->confirmedAt = null;
        $this->expiresAt = $this->requestedAt->modify('+14 days');
    }
    public function confirm(\DateTimeImmutable $expiresAt): void { $this->status = 'confirmed'; $this->confirmedAt = new \DateTimeImmutable(); $this->expiresAt = $expiresAt; }
    public function stop(string $status): void { $this->status = $status; $this->personPublic = $this->organizationPublic = false; }
    public function setPublicFor(Profile $profile, bool $public): void
    {
        if (!$this->includes($profile)) throw new \InvalidArgumentException('This profile is not part of the affiliation.');
        if ($profile->getPublicId() === $this->person->getPublicId()) $this->personPublic = $public;
        else $this->organizationPublic = $public;
    }
}
