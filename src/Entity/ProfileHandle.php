<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One namespace for current and historical profile addresses. Keeping both in
 * the same table makes the unique constraint protect against concurrent claims.
 */
#[ORM\Entity]
#[ORM\Table(name: 'profile_handle')]
class ProfileHandle
{
    #[ORM\Id]
    #[ORM\Column(length: 30)]
    private string $handle;

    #[ORM\ManyToOne(targetEntity: Profile::class, inversedBy: 'handles')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Profile $profile;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Profile $profile, string $handle)
    {
        $this->profile = $profile;
        $this->handle = mb_strtolower(trim($handle));
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getHandle(): string { return $this->handle; }
    public function getProfile(): Profile { return $this->profile; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
