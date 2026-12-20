<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Profile;
use App\Entity\ProfileVerification;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ProfileVerification> */
final class ProfileVerificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, ProfileVerification::class); }
    /** @return list<ProfileVerification> */
    public function forProfile(Profile $profile): array { return $this->findBy(['profile' => $profile], ['createdAt' => 'ASC']); }
    public function forSubject(Profile $profile, string $kind, string $subject): ?ProfileVerification { return $this->findOneBy(['profile' => $profile, 'kind' => $kind, 'subjectHash' => hash('sha256', $subject)]); }
}
