<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Asset\VersionStrategy\VersionStrategyInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AssetVersion implements VersionStrategyInterface
{
    /** @param array<string,string> $versions */
    public function __construct(#[Autowire('%app.asset_versions%')] private array $versions) {}

    public function getVersion(string $path): string
    {
        return $this->versions[ltrim($path, '/')] ?? '';
    }

    public function applyVersion(string $path): string
    {
        $version = $this->getVersion($path);
        return $version === '' ? $path : $path.'?v='.$version;
    }
}
