<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ProfileMembership> */
final class ProfileMembershipRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProfileMembership::class);
    }

    public function findMembership(User $user, Profile $profile): ?ProfileMembership
    {
        return $this->findOneBy(['user' => $user, 'profile' => $profile]);
    }
}
