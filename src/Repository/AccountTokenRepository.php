<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AccountToken;
use App\Entity\User;
use App\Enum\AccountTokenType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AccountToken> */
final class AccountTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccountToken::class);
    }

    public function findUsable(string $plainToken, AccountTokenType $type): ?AccountToken
    {
        $token = $this->findOneBy([
            'tokenHash' => hash('sha256', $plainToken),
            'type' => $type,
        ]);

        return $token?->isUsable() ? $token : null;
    }
    public function invalidateFor(User $user, AccountTokenType $type): void
    {
        foreach ($this->findBy(['user' => $user, 'type' => $type, 'consumedAt' => null]) as $token) {
            $token->consume();
        }
    }

    public function invalidateAllFor(User $user): void
    {
        foreach ($this->findBy(['user' => $user, 'consumedAt' => null]) as $token) {
            $token->consume();
        }
    }

    /** Atomically claim a capability so two simultaneous requests cannot both use it. */
    public function consumeIfUsable(AccountToken $token): bool
    {
        if (!$token->isUsable() || $token->getId() === null) return false;
        $now = new \DateTimeImmutable();
        $updated = $this->getEntityManager()->createQueryBuilder()
            ->update(AccountToken::class, 't')
            ->set('t.consumedAt', ':now')
            ->andWhere('t.id = :id')
            ->andWhere('t.consumedAt IS NULL')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('id', $token->getId())
            ->setParameter('now', $now)
            ->getQuery()->execute();
        if ($updated !== 1) return false;
        $token->consume();
        return true;
    }

}
