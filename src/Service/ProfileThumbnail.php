<?php

declare(strict_types=1);

namespace App\Service;

/** Derivatives for small public avatars only. Originals and private photos keep their own routes. */
final class ProfileThumbnail
{
    public function __construct(private readonly PublicOutputCache $cache) {}

    /**
     * @param array{mime:string,path?:string,bytes?:string} $photo Resolved by ProfileSharing::publishedPhoto().
     * @return array{mime:string,path?:string,bytes?:string}
     */
    public function forDisplay(array $photo, bool $large): array
    {
        if (!function_exists('imagecreatefromstring') || (!function_exists('imagewebp') && !function_exists('imagepng'))) return $photo;
        $edge = $large ? 320 : 160;
        $file = $photo['path'] ?? null;
        $digest = $file ? pathinfo($file, PATHINFO_FILENAME) : hash('sha256', $photo['bytes']);
        $variant = $this->cache->remember('thumb', [$digest, $edge], function () use ($photo, $edge) {
            $decoded = self::decode($photo, $edge);
            if (!$decoded) return $decoded;
            [$source, $originalBytes] = $decoded;
            $width = imagesx($source);
            $height = imagesy($source);
            $scale = $edge / max($width, $height);
            $w = max(1, (int) round($width * $scale));
            $h = max(1, (int) round($height * $scale));
            $thumb = imagecreatetruecolor($w, $h);
            if (!$thumb) return null;
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            if (!imagecopyresampled($thumb, $source, 0, 0, 0, 0, $w, $h, $width, $height)) return null;
            $webp = function_exists('imagewebp');
            ob_start();
            try {
                $ok = $webp ? @imagewebp($thumb, null, 85) : @imagepng($thumb);
                $output = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            if (!$ok || !$output) return null;
            if (strlen($output) >= $originalBytes) return false;
            return ['mime' => $webp ? 'image/webp' : 'image/png', 'bytes' => $output];
        }, 86400);

        return $variant ?: $photo;
    }

    /**
     * Both thumbnails and share images decode only bounded local publication bytes.
     * @param array{mime:string,path?:string,bytes?:string} $photo From ProfileSharing::publishedPhoto().
     * @return array{\GdImage, int}|false|null Raster and original byte count, false to skip, null for invalid data.
     */
    public static function decode(array $photo, int $skipAtOrBelow = 0): array|false|null
    {
        $file = $photo['path'] ?? null;
        $bytes = $file ? @file_get_contents($file, false, null, 0, ProfilePhotoStorage::MAX_UPLOAD_BYTES + 1) : $photo['bytes'];
        if (!$bytes || strlen($bytes) > ProfilePhotoStorage::MAX_UPLOAD_BYTES) return null;
        if ($file && !hash_equals(pathinfo($file, PATHINFO_FILENAME), hash('sha256', $bytes))) return null;
        $info = @getimagesizefromstring($bytes);
        if (!$info || ($info['mime'] ?? '') !== $photo['mime']) return null;
        [$width, $height] = $info;
        if (max($width, $height) <= $skipAtOrBelow) return false;

        // Bound memory before GD decodes compressed images. Never
        // allocate a huge bitmap to display a smaller derivative.
        $pixels = $width * $height;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($width < 1 || $height < 1 || $pixels > 16_000_000 ||
            ($limit > 0 && memory_get_usage(true) + 8 * $pixels + 16_777_216 > $limit)) return false;

        $source = @imagecreatefromstring($bytes);
        return $source ? [$source, strlen($bytes)] : null;
    }
}
