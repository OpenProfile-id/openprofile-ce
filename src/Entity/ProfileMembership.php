<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\MembershipRole;
use App\Repository\ProfileMembershipRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ProfileMembershipRepository::class)]
#[ORM\Table(name: 'profile_membership')]
#[ORM\UniqueConstraint(name: 'uniq_membership_user_profile', columns: ['user_id', 'profile_id'])]
class ProfileMembership
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'memberships')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne(inversedBy: 'memberships')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Profile $profile = null;

    #[ORM\Column(enumType: MembershipRole::class)]
    private MembershipRole $role = MembershipRole::Owner;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(?User $user = null, ?Profile $profile = null, MembershipRole $role = MembershipRole::Owner)
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->role = $role;
        if ($user !== null) $this->setUser($user);
        if ($profile !== null) $this->setProfile($profile);
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): ?User { return $this->user; }

    public function setUser(?User $user): self
    {
        $this->user = $user;
        if ($user !== null && !$user->getMemberships()->contains($this)) $user->addMembership($this);
        return $this;
    }

    public function getProfile(): ?Profile { return $this->profile; }

    public function setProfile(?Profile $profile): self
    {
        $this->profile = $profile;
        if ($profile !== null && !$profile->getMemberships()->contains($this)) $profile->addMembership($this);
        return $this;
    }

    public function getRole(): MembershipRole { return $this->role; }
    public function setRole(MembershipRole $role): self { $this->role = $role; return $this; }
}
