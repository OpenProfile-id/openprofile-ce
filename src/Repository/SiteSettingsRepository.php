<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SiteSettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SiteSettings> */
final class SiteSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SiteSettings::class);
    }

    public function sitemapRevision(): ?string
    {
        $version = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT sitemap_revision FROM site_settings WHERE id = ?', [SiteSettings::ID],
        );
        return is_string($version) && $version !== '' ? $version : null;
    }
}
