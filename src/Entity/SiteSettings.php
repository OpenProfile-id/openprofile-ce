<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SiteSettingsRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SiteSettingsRepository::class)]
class SiteSettings
{
    public const ID = 'site';

    #[ORM\Id]
    #[ORM\Column(length: 16)]
    private string $id = self::ID;

    // Updated independently in the same transaction as the profile change.
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $sitemapRevision = null;
}
