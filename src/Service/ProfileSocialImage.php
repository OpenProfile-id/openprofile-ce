<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Enum\ProfileTheme;
use Psr\Log\LoggerInterface;

/** One public image per profile, shared by its pages and keyed only by what it displays. */
final class ProfileSocialImage
{
    public const FALLBACK = '/assets/openprofile-og.webp';
    private const LAYOUT_VERSION = 3;

    public function __construct(
        private readonly ProfileSharing $sharing,
        private readonly ProfileSocialImageRenderer $renderer,
        private readonly PublicOutputCache $cache,
        private readonly LoggerInterface $logger,
        private readonly string $baseUrl,
    ) {}

    /** @return array{url:string, type:string, width:int, height:int, alt:string} */
    public function metadata(Profile $profile): array
    {
        if (!$profile->isPublished() || !$this->renderer->available()) {
            return [
                'url' => rtrim($this->baseUrl, '/').self::FALLBACK, 'type' => 'image/webp',
                'width' => 1731, 'height' => 909, 'alt' => 'OpenProfile',
            ];
        }

        $data = $this->inputs($profile);
        return [
            'url' => $this->sharing->profileUrl($profile).'/social.png?v='.$data['version'],
            'type' => 'image/png',
            'width' => ProfileSocialImageRenderer::WIDTH,
            'height' => ProfileSocialImageRenderer::HEIGHT,
            'alt' => $data['name'].' · '.$data['address'],
        ];
    }

    public function warm(Profile $profile): void
    {
        if ($this->cache->isEnabled()) $this->png($profile);
    }

    public function png(Profile $profile): ?string
    {
        if (!$profile->isPublished() || !$this->renderer->available()) return null;

        try {
            $data = $this->inputs($profile);
            $photo = $this->sharing->publishedPhoto($profile);
            // A stale or arbitrary ?v= must neither retrieve an old photo nor create cache keys.
            return $this->cache->remember('social', [$data['version'], $photo !== null], function () use ($data, $photo) {
                $portrait = $photo === null ? null : (ProfileThumbnail::decode($photo)[0] ?? null);
                return $this->renderer->render(
                    $data['theme'], $data['name'], $data['address'], $portrait, $data['organization'],
                );
            }, 86400);
        } catch (\Throwable $error) {
            // A failed preview must never prevent publication or affect the HTML page.
            $this->logger->warning('Profile social image unavailable.', ['type' => $error::class]);
            return null;
        }
    }

    /** @return array{name:string, address:string, organization:bool, theme:ProfileTheme, version:string} */
    private function inputs(Profile $profile): array
    {
        $name = trim(preg_replace('/[\p{Cc}\s]+/u', ' ', mb_substr($profile->getPublicDisplayName(), 0, 256)) ?? '');
        $data = [
            'name' => $name === '' ? $profile->getHandle() : $name,
            'address' => preg_replace('~^https?://~i', '', $this->sharing->profileUrl($profile)),
            'organization' => $profile->isOrganization(),
            'theme' => ProfileTheme::from($profile->getPublishedTheme()),
        ];
        $photo = $profile->getPublishedData()['photo'] ?? '';
        $data['version'] = substr(hash('sha256', serialize([
            self::LAYOUT_VERSION, $profile->getPublicId(), $data, hash('sha256', is_string($photo) ? $photo : ''),
        ])), 0, 20);
        return $data;
    }
}
