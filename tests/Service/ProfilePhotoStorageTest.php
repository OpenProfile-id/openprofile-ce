<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Profile;
use App\Enum\ProfileType;
use App\Service\HandlePolicy;
use App\Service\ProfilePhotoStorage;
use App\Service\ProfileStateSanitizer;
use App\Tests\Fixtures\PhotoFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ProfilePhotoStorageTest extends TestCase
{
    private string $directory;
    private ProfilePhotoStorage $photos;
    private Profile $profile;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/openprofile-photo-unit-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0o700);
        $this->photos = new ProfilePhotoStorage($this->directory.'/photos', 'https://profiles.example');
        $this->profile = new Profile('per_photo_one', ProfileType::Person, 'photo-owner');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[DataProvider('rasterFormats')]
    public function testOriginalBytesAndDetectedFormatSurviveUpload(string $bytes, string $extension, string $mime): void
    {
        // The client filename and claimed MIME deliberately disagree with the
        // actual image. The extension and response type must come from bytes.
        $url = $this->photos->store($this->profile, $this->upload($bytes));
        $filename = hash('sha256', $bytes).'.'.$extension;
        self::assertSame('https://profiles.example/media/profiles/per_photo_one/'.$filename, $url);
        $path = $this->photos->resolve($this->profile, $filename);
        self::assertNotNull($path);
        self::assertSame($bytes, file_get_contents($path));
        self::assertSame($mime, $this->photos->mimeType($filename));
        self::assertTrue($this->photos->ownsUrl($this->profile, $url));
        self::assertSame($url, $this->photos->store($this->profile, $this->upload($bytes)));
        self::assertCount(1, glob($this->directory.'/photos/per_photo_one/*'));
    }

    public static function rasterFormats(): iterable
    {
        yield 'PNG with transparency' => [PhotoFixture::squarePng(), 'png', 'image/png'];
        yield 'JPEG' => [PhotoFixture::squareJpeg(), 'jpg', 'image/jpeg'];
        yield 'WebP with transparency' => [PhotoFixture::squareWebp(), 'webp', 'image/webp'];
    }

    public static function rectangularFormats(): iterable
    {
        yield 'PNG with transparency' => [PhotoFixture::png(), 'png', 'image/png'];
        yield 'JPEG' => [PhotoFixture::jpeg(), 'jpg', 'image/jpeg'];
        yield 'WebP with transparency' => [PhotoFixture::webp(), 'webp', 'image/webp'];
    }

    #[DataProvider('rectangularFormats')]
    public function testRectangularUploadsCannotReplaceCurrentPhotosOrLogos(string $bytes, string $extension, string $mime): void
    {
        $organization = new Profile('org_square_logo', ProfileType::Organization, 'square-logo');
        $square = PhotoFixture::squarePng();
        foreach ([$organization, $this->profile] as $profile) {
            $current = $this->photos->store($profile, $this->upload($square));
            try {
                $this->photos->store($profile, $this->upload($bytes));
                self::fail('New profile photos and logos must have equal width and height.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame($profile->isOrganization()
                    ? 'Choose a square logo (1:1), with the same width and height.'
                    : 'Choose a square profile photo (1:1), with the same width and height.', $exception->getMessage());
            }
            self::assertSame($square, file_get_contents($this->photos->resolve($profile, basename($current))));
            self::assertCount(1, glob($this->directory.'/photos/'.$profile->getPublicId().'/*'));
        }
    }

    public function testExistingRectangularPhotosAndLogosRemainReadableAndPublishable(): void
    {
        $organization = new Profile('org_legacy_logo', ProfileType::Organization, 'legacy-logo');
        $bytes = PhotoFixture::png();
        $filename = hash('sha256', $bytes).'.png';
        foreach ([$organization, $this->profile] as $profile) {
            $directory = $this->directory.'/photos/'.$profile->getPublicId();
            mkdir($directory, 0o750, true);
            file_put_contents($directory.'/'.$filename, $bytes);
            $url = $this->photos->url($profile, $filename);
            self::assertTrue($this->photos->ownsUrl($profile, $url));
            self::assertSame($bytes, file_get_contents($this->photos->resolve($profile, $filename)));
            $sanitizer = new ProfileStateSanitizer(new HandlePolicy(), 'https://profiles.example', $this->photos);
            $draft = ['handle' => $profile->getHandle(), 'firstName' => 'Legacy', 'organizationName' => 'Legacy Logo', 'photo' => $url, 'visibility' => ['photo' => true]];
            self::assertSame($url, $sanitizer->sanitizeDraft($profile, $draft)['photo']);
            self::assertSame($url, $sanitizer->publishFromDraft($profile, $draft)['photo']);
        }
    }

    public function testFourMiBOriginalIsAcceptedAndOneExtraByteIsRejected(): void
    {
        $bytes = str_pad(PhotoFixture::squarePng(), ProfilePhotoStorage::MAX_UPLOAD_BYTES, "\0");
        $url = $this->photos->store($this->profile, $this->upload($bytes));
        $path = $this->photos->resolve($this->profile, basename($url));
        self::assertSame($bytes, file_get_contents($path));

        try {
            $this->photos->store($this->profile, $this->upload($bytes."\0"));
            self::fail('An image larger than 4 MiB must be rejected.');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->getStatusCode());
        }
        self::assertCount(1, glob($this->directory.'/photos/per_photo_one/*'));
    }

    #[DataProvider('invalidImages')]
    public function testInvalidImageTypesAndDimensionsAreRejected(string $bytes): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->photos->store($this->profile, $this->upload($bytes));
    }

    public static function invalidImages(): iterable
    {
        yield 'empty upload' => [''];
        yield 'text disguised as PNG' => ['This is not an image.'];
        yield 'SVG is not an accepted raster format' => ['<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>'];
        yield 'side exceeds maximum' => [PhotoFixture::png(ProfilePhotoStorage::MAX_DIMENSION + 1)];
        yield 'pixel count exceeds maximum' => [PhotoFixture::png(9_000, 9_000)];
    }

    public function testSanitizerAcceptsOwnExistingAssetsAndLegacyImagesOnly(): void
    {
        $sanitizer = new ProfileStateSanitizer(new HandlePolicy(), 'https://profiles.example', $this->photos);
        $url = $this->photos->store($this->profile, $this->upload(PhotoFixture::squarePng()));
        $other = new Profile('org_photo_two', ProfileType::Organization, 'other-photo-owner');
        $otherUrl = $this->photos->store($other, $this->upload(PhotoFixture::squarePng()));
        $legacy = 'data:image/png;base64,'.base64_encode(PhotoFixture::png());
        foreach ([$url, $legacy] as $valid) {
            $draft = ['handle' => 'photo-owner', 'firstName' => 'Photo', 'photo' => $valid, 'visibility' => ['photo' => true]];
            self::assertSame($valid, $sanitizer->sanitizeDraft($this->profile, $draft)['photo']);
            self::assertSame($valid, $sanitizer->publishFromDraft($this->profile, $draft)['photo']);
            $draft['visibility']['photo'] = false;
            self::assertArrayNotHasKey('photo', $sanitizer->publishFromDraft($this->profile, $draft));
        }

        foreach ([
            $otherUrl,
            str_replace('profiles.example', 'another.example', $url),
            $url.'?download=1',
            $url.'#fragment',
            'https://profiles.example/media/profiles/per_photo_one/'.str_repeat('0', 64).'.png',
            'https://profiles.example/media/profiles/per_photo_one/../org_photo_two/'.basename($otherUrl),
        ] as $invalid) {
            try {
                $sanitizer->sanitizeDraft($this->profile, ['handle' => 'photo-owner', 'photo' => $invalid]);
                self::fail('Foreign, missing or non-canonical image references must not be saved.');
            } catch (BadRequestHttpException $exception) {
                self::assertSame('Choose an image uploaded to this profile.', $exception->getMessage());
            }
            self::assertArrayNotHasKey('photo', $sanitizer->sanitizePublished($this->profile, ['firstName' => 'Photo', 'photo' => $invalid]));
        }
    }

    public function testPurgeRemovesOnlyTheDeletedProfilesFilesAndTraversalCannotResolve(): void
    {
        $url = $this->photos->store($this->profile, $this->upload(PhotoFixture::squarePng()));
        $other = new Profile('org_photo_two', ProfileType::Organization, 'other-photo-owner');
        $otherUrl = $this->photos->store($other, $this->upload(PhotoFixture::squarePng()));
        self::assertNull($this->photos->resolve($this->profile, '../org_photo_two/'.basename($otherUrl)));
        $this->photos->purge($this->profile);
        self::assertDirectoryDoesNotExist($this->directory.'/photos/per_photo_one');
        self::assertFalse($this->photos->ownsUrl($this->profile, $url));
        self::assertTrue($this->photos->ownsUrl($other, $otherUrl));
    }

    public function testCumulativeUploadQuotaRejectsNewBytesButPreservesExistingOriginals(): void
    {
        $bytes = PhotoFixture::squarePng();
        $photos = new ProfilePhotoStorage($this->directory.'/photos', 'https://profiles.example', strlen($bytes), 64);
        $url = $photos->store($this->profile, $this->upload($bytes));
        self::assertSame($url, $photos->store($this->profile, $this->upload($bytes)), 'Dedupe must remain usable at the quota.');
        try {
            $photos->store($this->profile, $this->upload(PhotoFixture::squarePng(alternate: true)));
            self::fail('Repeated distinct uploads must not consume unbounded storage.');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->getStatusCode());
        }
        self::assertCount(1, glob($this->directory.'/photos/per_photo_one/*'));
        self::assertSame($bytes, file_get_contents($photos->resolve($this->profile, basename($url))));
    }

    public function testFileCountQuotaAlsoBoundsTinyUploads(): void
    {
        $photos = new ProfilePhotoStorage($this->directory.'/photos', 'https://profiles.example', ProfilePhotoStorage::MAX_PROFILE_BYTES, 1);
        $photos->store($this->profile, $this->upload(PhotoFixture::squarePng()));
        try {
            $photos->store($this->profile, $this->upload(PhotoFixture::squareWebp()));
            self::fail('Tiny images must still count toward the file quota.');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->getStatusCode());
        }
        $other = new Profile('org_quota_other', ProfileType::Organization, 'quota-other');
        self::assertTrue($photos->ownsUrl($other, $photos->store($other, $this->upload(PhotoFixture::squarePng()))));
    }

    private function upload(string $bytes): UploadedFile
    {
        $path = tempnam($this->directory, 'source-');
        if ($path === false) throw new \RuntimeException('Could not create an upload fixture.');
        file_put_contents($path, $bytes);
        return new UploadedFile($path, 'untrusted-name.png', 'image/png', null, true);
    }
}
