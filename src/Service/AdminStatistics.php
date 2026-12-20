<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\ProfileVerification;
use App\Entity\User;
use App\Enum\ProfileType;
use Doctrine\ORM\EntityManagerInterface;

/** Counts stored data; no new tracking or external analytics. */
final class AdminStatistics
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function snapshot(): array
    {
        $now = new \DateTimeImmutable();
        $start = $now->setTime(0, 0)->modify('-29 days');
        $end = $now->setTime(0, 0)->modify('+1 day');
        $users = $this->em->getRepository(User::class);
        $profiles = $this->em->getRepository(Profile::class);
        $published = (int) $this->em->createQuery('SELECT COUNT(p.id) FROM '.Profile::class.' p WHERE p.deletedAt IS NULL AND p.publishedData IS NOT NULL')->getSingleScalarResult();
        $days = [];
        for ($day = $start; $day < $end; $day = $day->modify('+1 day')) $days[$day->format('Y-m-d')] = 0;
        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT DATE(created_at) AS day, COUNT(*) AS n FROM app_user WHERE created_at >= :start AND created_at < :end GROUP BY DATE(created_at)', ['start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s')]);
        foreach ($rows as $row) if (array_key_exists($row['day'], $days)) $days[$row['day']] = (int) $row['n'];
        $verifications = $this->em->createQuery('SELECT v.kind AS kind, COUNT(v.id) AS total FROM '.ProfileVerification::class.' v JOIN v.profile p WHERE p.deletedAt IS NULL AND v.status = :status AND v.expiresAt > :now AND v.kind IN (:kinds) GROUP BY v.kind')
            ->setParameter('status', 'verified')->setParameter('now', $now)->setParameter('kinds', ['github','linkedin','orcid','website'])->getArrayResult();
        $proofs = array_fill_keys(['github','linkedin','orcid','website'], 0);
        foreach ($verifications as $row) $proofs[$row['kind']] = (int) $row['total'];
        $people = $profiles->count(['deletedAt' => null, 'type' => ProfileType::Person]);
        $organizations = $profiles->count(['deletedAt' => null, 'type' => ProfileType::Organization]);
        return [
            'users' => $users->count([]),
            'verifiedUsers' => $users->count(['verified' => true]),
            'suspendedUsers' => $users->count(['suspended' => true]),
            'people' => $people, 'organizations' => $organizations,
            'published' => $published, 'unpublished' => $people + $organizations - $published,
            'deleted' => $profiles->count([]) - $people - $organizations,
            'newUsers' => array_sum($days), 'days' => $days, 'peak' => max(1, max($days)), 'proofs' => $proofs,
        ];
    }
}
