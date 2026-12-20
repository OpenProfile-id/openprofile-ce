<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Profile;
use App\Entity\ProfileAffiliation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ProfileAffiliation> */
final class ProfileAffiliationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, ProfileAffiliation::class); }
    /** @return list<ProfileAffiliation> */
    public function forProfile(Profile $profile): array
    {
        return $this->createQueryBuilder('a')->where('a.person = :profile OR a.organization = :profile')->setParameter('profile', $profile)->orderBy('a.requestedAt', 'DESC')->getQuery()->getResult();
    }
}
