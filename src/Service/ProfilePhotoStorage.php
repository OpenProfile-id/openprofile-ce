<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Stores original raster files outside the public document root. */
final class ProfilePhotoStorage
{
    public const MAX_UPLOAD_BYTES = 4 * 1024 * 1024;
    public const MAX_DIMENSION = 16_384;
    public const MAX_PIXELS = 64_000_000;
    public const MAX_PROFILE_BYTES = 64 * 1024 * 1024;
    public const MAX_PROFILE_FILES = 64;
    public const PROFILE_ID_PATTERN = '[A-Za-z0-9_-]{1,40}';
    public const FILENAME_PATTERN = '[a-f0-9]{64}\.(?:png|jpg|webp)';

    private const MIME_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];

    public function __construct(
        private readonly string $storageDirectory,
        private readonly string $baseUrl,
        private readonly int $maxProfileBytes = self::MAX_PROFILE_BYTES,
        private readonly int $maxProfileFiles = self::MAX_PROFILE_FILES,
    ) {}

    public function store(Profile $profile, UploadedFile $upload): string
    {
        if ($profile->isDeleted()) throw new \InvalidArgumentException('This profile is no longer available.');
        if (!$upload->isValid()) {
            if (in_array($upload->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new HttpException(413, 'Choose a JPG, PNG or WebP image of 4 MiB or smaller.');
            }
            throw new \InvalidArgumentException('The image upload was not completed. Please try again.');
        }

        $size = $upload->getSize();
        if ($size > self::MAX_UPLOAD_BYTES) {
            throw new HttpException(413, 'Choose a JPG, PNG or WebP image of 4 MiB or smaller.');
        }
        $bytes = file_get_contents($upload->getPathname(), false, null, 0, self::MAX_UPLOAD_BYTES + 1);
        if ($bytes === false || $bytes === '') throw new \InvalidArgumentException('This image could not be read.');
        if (strlen($bytes) > self::MAX_UPLOAD_BYTES) {
            throw new HttpException(413, 'Choose a JPG, PNG or WebP image of 4 MiB or smaller.');
        }

        // Inspect the bytes, not the browser-supplied MIME type or filename.
        // Reading the dimensions does not decode, crop or re-encode the image.
        $image = @getimagesizefromstring($bytes);
        $extension = is_array($image) ? match ($image[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        } : null;
        if ($extension === null || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== self::MIME_TYPES[$extension]) {
            throw new \InvalidArgumentException('Choose a valid JPG, PNG or WebP image.');
        }
        [$width, $height] = $image;
        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION || $width * $height > self::MAX_PIXELS) {
            throw new \InvalidArgumentException('Choose an image no larger than 16,384 pixels per side and 64 megapixels.');
        }
        if ($width !== $height) {
            throw new \InvalidArgumentException($profile->isOrganization()
                ? 'Choose a square logo (1:1), with the same width and height.'
                : 'Choose a square profile photo (1:1), with the same width and height.');
        }

        $filename = hash('sha256', $bytes).'.'.$extension;
        $directory = $this->profileDirectory($profile);
        $path = $directory.'/'.$filename;
        if (is_link($directory) || is_link($path)) throw new \RuntimeException('The image storage location is unavailable.');

        // Serialize quota checks and writes, including simultaneous requests from
        // different members of one profile. Never delete originals implicitly.
        $this->withStorageLock(function () use ($directory, $path, $bytes): void {
            $filesystem = new Filesystem();
            $filesystem->mkdir($directory, 0o750);
            if (!is_file($path)) {
                $usedBytes = 0;
                $usedFiles = 0;
                foreach (new \DirectoryIterator($directory) as $file) {
                    if ($file->isDot()) continue;
                    if ($file->isLink()) throw new \RuntimeException('The image storage location is unavailable.');
                    if (!$file->isFile()) continue;
                    $usedBytes += $file->getSize();
                    ++$usedFiles;
                }
                if ($usedFiles >= $this->maxProfileFiles || $usedBytes + strlen($bytes) > $this->maxProfileBytes) {
                    throw new HttpException(413, 'Image storage for this profile is full. Contact the site operator.');
                }
                $filesystem->dumpFile($path, $bytes);
                $filesystem->chmod($path, 0o640);
            }
            clearstatcache(true, $path);
        });

        return $this->url($profile, $filename);
    }

    public function url(Profile $profile, string $filename): string
    {
        if (!preg_match('~\A'.self::FILENAME_PATTERN.'\z~', $filename)) {
            throw new \InvalidArgumentException('Invalid profile image filename.');
        }
        // Validate the identifier before using it in either a path or URL.
        $this->profileDirectory($profile);
        return rtrim($this->baseUrl, '/').'/media/profiles/'.$profile->getPublicId().'/'.$filename;
    }

    /** Only this profile's existing files on this instance may be referenced. */
    public function ownsUrl(Profile $profile, string $url): bool
    {
        $prefix = rtrim($this->baseUrl, '/').'/media/profiles/'.$profile->getPublicId().'/';
        if (!str_starts_with($url, $prefix)) return false;
        return $this->resolve($profile, substr($url, strlen($prefix))) !== null;
    }

    public function resolve(Profile $profile, string $filename): ?string
    {
        if (!preg_match('~\A'.self::FILENAME_PATTERN.'\z~', $filename)) return null;
        $directory = $this->profileDirectory($profile);
        $path = $directory.'/'.$filename;
        if (is_link($directory) || is_link($path) || !is_file($path) || !is_readable($path)) return null;
        return $path;
    }

    public function mimeType(string $filename): string
    {
        if (!preg_match('~\A'.self::FILENAME_PATTERN.'\z~', $filename)) {
            throw new \InvalidArgumentException('Invalid profile image filename.');
        }
        // The extension is assigned by store() from the detected image type.
        return self::MIME_TYPES[pathinfo($filename, PATHINFO_EXTENSION)];
    }

    public function purge(Profile $profile): void
    {
        $directory = $this->profileDirectory($profile);
        $this->withStorageLock(static fn () => (new Filesystem())->remove($directory));
    }

    private function withStorageLock(callable $operation): void
    {
        $root = rtrim($this->storageDirectory, '/\\');
        $path = $root.'/.upload.lock';
        if (is_link($root) || is_link($path)) throw new \RuntimeException('The image storage location is unavailable.');
        $filesystem = new Filesystem();
        $filesystem->mkdir($root, 0o750);
        $lock = fopen($path, 'c');
        if ($lock === false) throw new \RuntimeException('Image storage is temporarily unavailable.');
        try {
            $filesystem->chmod($path, 0o640);
            if (!flock($lock, LOCK_EX)) throw new \RuntimeException('Image storage is temporarily unavailable.');
            $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function profileDirectory(Profile $profile): string
    {
        $id = $profile->getPublicId();
        if (!preg_match('~\A'.self::PROFILE_ID_PATTERN.'\z~', $id)) {
            throw new \InvalidArgumentException('Invalid profile identifier.');
        }
        return rtrim($this->storageDirectory, '/\\').'/'.$id;
    }
}
