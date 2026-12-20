<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;

/** Sharing uses assigned addresses and the published snapshot, never the draft. */
final class ProfileSharing
{
    public const ID_PATTERN = '(?:per|org)_[a-z0-9_]{1,36}';
    public const WIDTH = 360;
    public const HEIGHT = 340;

    public function __construct(
        private readonly string $baseUrl,
        private readonly ProfilePhotoStorage $photos,
        private readonly PublicOutputCache $cache,
        private readonly AssetVersion $assets,
    ) {}

    public function profileUrl(Profile $profile): string
    {
        return rtrim($this->baseUrl, '/').'/'.rawurlencode($profile->getHandle());
    }

    public function embedUrl(Profile $profile, string $theme): string
    {
        return rtrim($this->baseUrl, '/').'/id/'.rawurlencode($profile->getPublicId()).'/embed?theme='.self::theme($theme);
    }

    public static function theme(string $theme): string { return $theme === 'dark' ? 'dark' : 'light'; }

    /** @return array{url:string,html:string} */
    public function badge(Profile $profile, string $theme): array
    {
        $url = rtrim($this->baseUrl, '/').'/assets/sharing-badge-'.self::theme($theme).'.svg';
        $html = '<a href="'.self::escape($this->profileUrl($profile)).'" rel="me"><img src="'.self::escape($url).'" alt="View on OpenProfile" width="224" height="42" style="max-width:100%;height:auto" referrerpolicy="no-referrer"></a>';
        return ['url' => $url, 'html' => $html];
    }

    public function widgetScriptUrl(): string
    {
        return rtrim($this->baseUrl, '/').$this->assets->applyVersion('/assets/profile-card.js');
    }

    public function embedCode(Profile $profile, string $theme): string
    {
        return '<openprofile-card profile-id="'.self::escape($profile->getPublicId()).'" theme="'.self::theme($theme).'">'
            ."\n".'  <a href="'.self::escape($this->profileUrl($profile)).'" rel="me">View on OpenProfile</a>'
            ."\n</openprofile-card>\n".'<script src="'.self::escape($this->widgetScriptUrl()).'" defer referrerpolicy="no-referrer"></script>';
    }

    /** Published, locally owned files and bounded raster data URLs only.
     * Never dereference a remote URL or look up a photo from the private draft.
     * @return array{mime:string,path?:string,bytes?:string}|null
     */
    public function publishedPhoto(Profile $profile): ?array
    {
        if (!$profile->isPublished()) return null;
        $photo = $profile->getPublishedData()['photo'] ?? null;
        if (!is_string($photo)) return null;
        $prefix = rtrim($this->baseUrl, '/').'/media/profiles/'.$profile->getPublicId().'/';
        if (str_starts_with($photo, $prefix)) {
            $filename = substr($photo, strlen($prefix));
            $path = $this->photos->resolve($profile, $filename);
            return $path === null ? null : ['mime' => $this->photos->mimeType($filename), 'path' => $path];
        }
        // Pre-file-storage profiles can still have an inline data:image value.
        // Check the actual raster bytes, not just the data URL's declared type.
        if (strlen($photo) > 4 * (int) ceil(ProfilePhotoStorage::MAX_UPLOAD_BYTES / 3) + 32) return null;
        foreach (['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP] as $mime => $type) {
            $header = 'data:'.$mime.';base64,';
            if (!str_starts_with($photo, $header)) continue;
            $bytes = base64_decode(substr($photo, strlen($header)), true);
            if ($bytes === false || $bytes === '' || strlen($bytes) > ProfilePhotoStorage::MAX_UPLOAD_BYTES) return null;
            $image = @getimagesizefromstring($bytes);
            if (!is_array($image) || ($image[2] ?? null) !== $type || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) return null;
            [$width, $height] = $image;
            if ($width < 1 || $height < 1 || $width > ProfilePhotoStorage::MAX_DIMENSION || $height > ProfilePhotoStorage::MAX_DIMENSION || $width * $height > ProfilePhotoStorage::MAX_PIXELS) return null;
            return ['mime' => $mime, 'bytes' => $bytes];
        }
        return null;
    }

    /** Deliberately small allowlist: no contact details, street, wallet or private fields. */
    public function card(Profile $profile): ?array
    {
        if (!$profile->isPublished()) return null;
        $payload = $profile->getPublicPayload() ?? [];
        $hasPhoto = $this->publishedPhoto($profile) !== null;
        return $this->cache->remember('card', [
            $profile->getPublicId(), $profile->getHandle(), $profile->isOrganization(), $payload, $hasPhoto,
        ], fn () => $this->buildCard($profile, $payload, $hasPhoto), minimumBytes: PublicOutputCache::MIN_FORMAT_BYTES);
    }

    /** @param array<string,mixed> $payload
     *  @return array<string,mixed>
     */
    private function buildCard(Profile $profile, array $payload, bool $hasPhoto): array
    {
        $name = self::short($profile->getPublicDisplayName(), 100);
        $initials = '';
        foreach (array_slice(preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        $descriptor = $profile->isOrganization()
            ? self::short($payload['tagline'] ?? '', 120)
            : implode(', ', array_filter([self::short($payload['jobTitle'] ?? '', 80), self::short($payload['organization'] ?? '', 80)], static fn ($value) => $value !== ''));
        $location = is_array($payload['location'] ?? null) ? $payload['location'] : [];
        return [
            'name' => $name, 'initials' => $initials ?: 'OP',
            'descriptor' => $descriptor,
            'location' => implode(', ', array_filter([self::short($location['city'] ?? '', 60), self::short($location['country'] ?? '', 60)], static fn ($value) => $value !== '')),
            'bio' => self::short($payload['bio'] ?? '', 220),
            'photo' => $hasPhoto,
            'organization' => $profile->isOrganization(),
            'handle' => $profile->getHandle(), 'url' => $this->profileUrl($profile),
        ];
    }

    private static function short(mixed $value, int $max): string
    {
        if (!is_string($value)) return '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1).'…' : $value;
    }

    private static function escape(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
