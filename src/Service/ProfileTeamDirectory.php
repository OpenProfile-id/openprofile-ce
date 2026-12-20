<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Repository\ProfileRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** A public-person directory; employment entries never grant account access. */
final class ProfileTeamDirectory
{
    public function __construct(
        private readonly ProfileRepository $profiles,
        private readonly ProfileSharing $sharing,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    /** @return list<array{profileId:string,name:string,handle:string,url:string}> */
    public function search(string $query): array
    {
        return array_map($this->summary(...), $this->profiles->searchPublishedPeople($query, 8));
    }

    /** @param list<string> $ids @return array<string,array{profileId:string,name:string,handle:string,url:string}> */
    public function resolve(array $ids): array
    {
        $out = [];
        foreach ($this->profiles->findPublishedPeopleByPublicIds($ids) as $profile) {
            $out[$profile->getPublicId()] = $this->summary($profile);
        }
        return $out;
    }

    /**
     * Resolve photos only when rendering a team page. Never copy a person's
     * photo into the organization's saved data or public formats.
     * @return array<string, ?string> Public ID to current photo URL, or null if checked and unavailable.
     */
    public function photoUrls(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items)) return [];
        $photos = [];
        foreach (array_slice($items, 0, 50) as $entry) {
            if (!is_array($entry) || (array_key_exists('public', $entry) && $entry['public'] !== true)) continue;
            $id = $entry['profileId'] ?? null;
            if (!is_string($id) || !preg_match('/^'.ProfileSharing::ID_PATTERN.'$/D', $id)) continue;
            $photos[$id] = null;
        }
        foreach ($this->profiles->findPublishedPeopleByPublicIds(array_keys($photos)) as $person) {
            if ($this->sharing->publishedPhoto($person) === null) continue;
            $id = $person->getPublicId();
            $photos[$id] = $this->urls->generate('public_profile_embed_photo', ['publicId' => $id]);
        }
        return $photos;
    }

    /** @return array{profileId:string,name:string,handle:string,url:string} */
    private function summary(Profile $profile): array
    {
        return [
            'profileId' => $profile->getPublicId(),
            'name' => $profile->getPublicDisplayName(),
            'handle' => $profile->getHandle(),
            'url' => $this->sharing->profileUrl($profile),
        ];
    }
}
