<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Mcp\ProfileReference;
use App\Repository\ProfileRepository;
use Twig\Attribute\AsTwigFunction;

/** Anonymous discovery of a single published profile on this installation. */
final class WebFinger
{
    private const PROFILE_PAGE = 'http://webfinger.net/rel/profile-page';
    private const AVATAR = 'http://webfinger.net/rel/avatar';
    private const FORMATS = [
        'json' => 'application/json',
        'jsonld' => 'application/ld+json',
        'vcf' => 'text/vcard',
        'jscontact.json' => 'application/jscontact+json',
        'md' => 'text/markdown',
    ];

    private readonly string $domain;

    public function __construct(
        private readonly string $baseUrl,
        private readonly ProfileRepository $profiles,
        private readonly ProfileSharing $sharing,
        private readonly ProfileThumbnail $thumbnails,
    ) {
        $this->domain = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
    }

    #[AsTwigFunction('webfinger_address')]
    public function address(string $handle): string
    {
        return $handle.'@'.$this->domain;
    }

    /** @param list<string> $relations */
    public function describe(string $resource, array $relations): ?array
    {
        $profile = $this->resolve($resource);
        if ($profile === null || !$profile->isPublished()) return null;

        $page = $this->sharing->profileUrl($profile);
        $id = rtrim($this->baseUrl, '/').'/id/'.rawurlencode($profile->getPublicId());
        $links = [];
        $include = static fn (string $rel): bool => $relations === [] || in_array($rel, $relations, true);
        if ($include(self::PROFILE_PAGE)) {
            $links[] = ['rel' => self::PROFILE_PAGE, 'type' => 'text/html', 'href' => $page];
        }
        foreach (self::FORMATS as $extension => $type) {
            $rel = $extension === 'json' ? 'self' : 'alternate';
            if ($include($rel)) {
                $links[] = ['rel' => $rel, 'type' => $type, 'href' => $id.'.'.$extension];
            }
        }
        if ($include(self::AVATAR) && ($photo = $this->sharing->publishedPhoto($profile)) !== null) {
            // The public avatar endpoint can serve a smaller WebP derivative.
            $photo = $this->thumbnails->forDisplay($photo, false);
            $links[] = ['rel' => self::AVATAR, 'type' => $photo['mime'], 'href' => $id.'/embed/photo'];
        }

        return [
            'subject' => 'acct:'.$this->address($profile->getHandle()),
            'aliases' => [$page, $id],
            'links' => $links,
        ];
    }

    private function resolve(string $resource): ?Profile
    {
        // Never look up account emails or fetch a resource over the network.
        if (preg_match('/\Aacct:([a-z0-9][a-z0-9-]{1,28}[a-z0-9])@([^@]+)\z/i', $resource, $match)) {
            if (strtolower($match[2]) !== $this->domain) return null;
            return $this->profiles->findPublishedByCurrentOrPreviousHandle(strtolower($match[1]));
        }

        if (!str_starts_with(strtolower($resource), 'https://')) return null;
        $reference = ProfileReference::parse($resource, $this->baseUrl);
        if ($reference === null) return null;
        return $reference['kind'] === 'id'
            ? $this->profiles->findPublishedByPublicId($reference['value'])
            : $this->profiles->findPublishedByCurrentOrPreviousHandle($reference['value']);
    }
}
