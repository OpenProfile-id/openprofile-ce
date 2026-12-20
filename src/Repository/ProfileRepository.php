<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Profile;
use App\Entity\ProfileHandle;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Profile> */
final class ProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Profile::class);
    }

    private function sitemapQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->where('p.sitemapOptIn = true')
            ->andWhere('p.publishedData IS NOT NULL')
            ->andWhere('p.deletedAt IS NULL');
    }

    public function countSitemapProfiles(): int
    {
        return (int) $this->sitemapQuery()->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
    }

    /** Read small batches of public snapshots without hydrating drafts or memberships. */
    public function sitemapProfiles(int $offset, int $limit): iterable
    {
        $lastId = 0;
        while ($limit > 0) {
            $size = min(100, $limit);
            $rows = $this->sitemapQuery()
                ->select('p.id, p.handle, p.type, p.publishedData, p.publishedAt')
                ->andWhere('p.id > :last')->setParameter('last', $lastId)
                ->orderBy('p.id', 'ASC')
                ->setFirstResult($offset)->setMaxResults($size)
                ->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $lastId = $row['id'];
                yield $row;
            }
            if (count($rows) < $size) break;
            $offset = 0;
            $limit -= $size;
        }
    }

    /**
     * Resolve the live publication and presence of public evidence in one query.
     * Profiles without proofs need no second round trip to the verification table.
     *
     * @return array{Profile, bool}|null
     */
    public function forPublicOutput(string $address, bool $byId): ?array
    {
        $query = $this->createQueryBuilder('p')
            ->addSelect('CASE WHEN EXISTS (SELECT v.id FROM App\Entity\ProfileVerification v
                WHERE v.profile = p AND v.public = true AND v.status = :verified) THEN 1 ELSE 0 END AS evidence')
            ->andWhere('p.publishedData IS NOT NULL AND p.deletedAt IS NULL')
            ->setParameter('verified', 'verified')
            ->setParameter('address', $address);
        if ($byId) {
            $query->andWhere('p.publicId = :address');
        } else {
            $query->innerJoin('p.handles', 'h')->andWhere('h.handle = :address');
        }
        $result = $query->getQuery()->getOneOrNullResult();
        return $result === null ? null : [$result[0], (bool) $result['evidence']];
    }

    public function findPublishedByHandle(string $handle): ?Profile
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.handle = :handle')
            ->andWhere('p.publishedData IS NOT NULL')
            ->andWhere('p.deletedAt IS NULL')
            ->setParameter('handle', mb_strtolower($handle))
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findPublishedByPublicId(string $publicId): ?Profile
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.publicId = :publicId')
            ->andWhere('p.publishedData IS NOT NULL')
            ->andWhere('p.deletedAt IS NULL')
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findPublishedByCurrentOrPreviousHandle(string $handle): ?Profile
    {
        return $this->createQueryBuilder('p')
            ->innerJoin('p.handles', 'h')
            ->andWhere('h.handle = :handle')
            ->andWhere('p.publishedData IS NOT NULL')
            ->andWhere('p.deletedAt IS NULL')
            ->setParameter('handle', mb_strtolower(trim($handle)))
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return list<Profile> */
    public function findForUser(User $user): array
    {
        return $this->createQueryBuilder('p')
            ->innerJoin('p.memberships', 'm')
            ->andWhere('m.user = :user')
            ->andWhere('p.deletedAt IS NULL')
            ->setParameter('user', $user)
            ->addOrderBy('p.type', 'DESC')
            ->addOrderBy('p.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function isHandleAvailable(string $handle, ?Profile $except = null): bool
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(h.handle)')
            ->from(ProfileHandle::class, 'h')
            ->andWhere('h.handle = :handle')
            ->setParameter('handle', mb_strtolower(trim($handle)));

        if ($except?->getId() !== null) {
            $qb->andWhere('IDENTITY(h.profile) != :id')->setParameter('id', $except->getId());
        }

        return (int) $qb->getQuery()->getSingleScalarResult() === 0;
    }

    public function countOwnedByUserIncludingDeleted(User $user): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(DISTINCT p.id)')
            ->innerJoin('p.memberships', 'm')
            ->andWhere('m.user = :user')
            ->andWhere('m.role = :role')
            ->setParameter('user', $user)
            ->setParameter('role', MembershipRole::Owner->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @param list<string> $ids @return list<Profile> */
    public function findPublishedPeopleByPublicIds(array $ids): array
    {
        return $this->findPublishedByPublicIds($ids, ProfileType::Person);
    }

    /** @param list<string> $ids @return list<Profile> */
    public function findPublishedOrganizationsByPublicIds(array $ids): array
    {
        return $this->findPublishedByPublicIds($ids, ProfileType::Organization);
    }

    /** @param list<string> $ids @return list<Profile> */
    private function findPublishedByPublicIds(array $ids, ProfileType $type): array
    {
        if ($ids === []) return [];
        return $this->createQueryBuilder('p')
            ->andWhere('p.publicId IN (:ids)')->setParameter('ids', array_values(array_unique($ids)))
            ->andWhere('p.type = :type')->setParameter('type', $type->value)
            ->andWhere('p.publishedData IS NOT NULL')->andWhere('p.deletedAt IS NULL')
            ->getQuery()->getResult();
    }

    /**
     * Filter and limit in the database, using only the published name and
     * current handle. In particular, an explicit empty structured name must
     * suppress an old displayName, exactly as getPublicDisplayName() does.
     *
     * @return list<Profile> Detached public-only projections, never account/draft data.
     */
    public function searchPublishedPeople(string $query, int $limit = 8): array
    {
        return $this->searchPublishedProfiles($query, ProfileType::Person, $limit);
    }

    /** @return list<Profile> Detached public-only organization projections. */
    public function searchPublishedOrganizations(string $query, int $limit = 8): array
    {
        return $this->searchPublishedProfiles($query, ProfileType::Organization, $limit);
    }

    /** @return list<Profile> */
    private function searchPublishedProfiles(string $query, ProfileType $type, int $limit): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $sqlite = $connection->getDatabasePlatform() instanceof SQLitePlatform;
        if ($sqlite) {
            // SQLite's built-in LOWER only folds ASCII; the production MySQL
            // Unicode collation already supports these names. Keep tests and
            // SQLite installations consistent without adding a schema/index.
            $native = $connection->getNativeConnection();
            if ($native instanceof \Pdo\Sqlite) {
                $native->createFunction('openprofile_casefold', static fn (mixed $value): string => mb_strtolower((string) $value), 1);
            } elseif ($native instanceof \PDO) {
                // DBAL may still provide base PDO rather than Pdo\Sqlite.
                // That connection exposes only the legacy registration method.
                $native->sqliteCreateFunction('openprofile_casefold', static fn (mixed $value): string => mb_strtolower((string) $value), 1);
            } elseif ($native instanceof \SQLite3) {
                $native->createFunction('openprofile_casefold', static fn (mixed $value): string => mb_strtolower((string) $value), 1);
            } else {
                throw new \RuntimeException('The SQLite driver does not support Unicode profile search.');
            }
        }

        $string = static function (string $key) use ($sqlite): string {
            $extract = "JSON_EXTRACT(p.published_data, '$.".$key."')";
            $type = $sqlite ? "JSON_TYPE(p.published_data, '$.".$key."') = 'text'" : "JSON_TYPE(".$extract.") = 'STRING'";
            return "CASE WHEN ".$type." THEN TRIM(".($sqlite ? $extract : 'JSON_UNQUOTE('.$extract.')').") ELSE '' END";
        };
        $structured = $sqlite
            ? "(JSON_TYPE(p.published_data, '$.firstName') IS NOT NULL OR JSON_TYPE(p.published_data, '$.lastName') IS NOT NULL)"
            : "JSON_CONTAINS_PATH(p.published_data, 'one', '$.firstName', '$.lastName')";
        $parts = $sqlite ? '('.$string('firstName')." || ' ' || ".$string('lastName').')'
            : 'CONCAT('.$string('firstName').", ' ', ".$string('lastName').')';
        $name = $type === ProfileType::Organization
            ? "COALESCE(NULLIF(".$string('displayName').", ''), NULLIF(".$string('name').", ''), p.handle)"
            : "COALESCE(NULLIF(CASE WHEN ".$structured.' THEN TRIM('.$parts.') ELSE '.$string('displayName')." END, ''), p.handle)";
        // MySQL's default collation may ignore accents. Literal matching after
        // Unicode lowercasing must agree with PHP before the SQL result limit.
        $fold = static fn (string $expression): string => $sqlite
            ? 'openprofile_casefold('.$expression.')'
            : 'CONVERT(LOWER('.$expression.') USING utf8mb4) COLLATE utf8mb4_bin';
        $needle = mb_strtolower($query);
        $escaped = strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $qb = $connection->createQueryBuilder()
            ->select('p.public_id', 'p.handle', 'p.published_data')->from('profile', 'p')
            ->where('p.type = :type')->andWhere('p.published_data IS NOT NULL')->andWhere('p.deleted_at IS NULL')
            ->andWhere('('.$fold('p.handle')." LIKE :pattern ESCAPE '!' OR ".$fold($name)." LIKE :pattern ESCAPE '!')")
            ->orderBy('CASE WHEN '.$fold('p.handle').' = :exact OR '.$fold($name).' = :exact THEN 0 ELSE 1 END')
            ->addOrderBy('p.handle', 'ASC')->setMaxResults(max(1, min(8, $limit)))
            ->setParameters(['type' => $type->value, 'pattern' => '%'.$escaped.'%', 'exact' => $needle]);
        $matches = [];
        foreach ($qb->executeQuery()->iterateAssociative() as $row) {
            $published = json_decode($row['published_data'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($published)) continue;
            $profile = (new Profile($row['public_id'], $type, $row['handle']))->setPublishedData($published);
            if (mb_stripos($profile->getPublicDisplayName(), $query) === false && mb_stripos($profile->getHandle(), $query) === false) continue;
            $matches[] = $profile;
        }
        return $matches;
    }
}
