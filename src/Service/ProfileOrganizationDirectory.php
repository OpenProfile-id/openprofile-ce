<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Repository\ProfileRepository;

/** A public-organization directory; company references never grant account access. */
final class ProfileOrganizationDirectory
{
    public function __construct(private readonly ProfileRepository $profiles, private readonly string $baseUrl) {}

    /** @return list<array{profileId:string,name:string,handle:string,url:string}> */
    public function search(string $query): array
    {
        return array_map($this->summary(...), $this->profiles->searchPublishedOrganizations($query, 8));
    }

    /** @param list<string> $ids @return array<string,array{profileId:string,name:string,handle:string,url:string}> */
    public function resolve(array $ids): array
    {
        $out = [];
        foreach ($this->profiles->findPublishedOrganizationsByPublicIds($ids) as $profile) {
            $out[$profile->getPublicId()] = $this->summary($profile);
        }
        return $out;
    }

    /** @return array{profileId:string,name:string,handle:string,url:string} */
    private function summary(Profile $profile): array
    {
        return [
            'profileId' => $profile->getPublicId(),
            'name' => $profile->getPublicDisplayName(),
            'handle' => $profile->getHandle(),
            'url' => rtrim($this->baseUrl, '/').'/'.rawurlencode($profile->getHandle()),
        ];
    }
}
