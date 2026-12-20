<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Profile;
use App\Entity\WorkEmailChallenge;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WorkEmailChallenge> */
final class WorkEmailChallengeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, WorkEmailChallenge::class); }
    public function consumeIfUsable(WorkEmailChallenge $challenge): bool
    {
        if (!$challenge->isUsable()) return false;
        $now = new \DateTimeImmutable();
        $count = $this->getEntityManager()->createQueryBuilder()->update(WorkEmailChallenge::class, 'c')->set('c.consumedAt', ':now')
            ->where('c.id = :id AND c.consumedAt IS NULL AND c.expiresAt > :now')->setParameter('id', $challenge->getId())->setParameter('now', $now)->getQuery()->execute();
        if ($count !== 1) return false;
        $challenge->consume();
        return true;
    }
    /** @return list<WorkEmailChallenge> */
    public function forProfile(Profile $profile): array
    {
        return $this->createQueryBuilder('c')->where('c.profile = :profile OR c.organization = :profile')->setParameter('profile', $profile)->getQuery()->getResult();
    }
}
