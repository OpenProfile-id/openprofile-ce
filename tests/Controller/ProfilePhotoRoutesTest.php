<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfilePhotoStorage;
use App\Tests\Fixtures\PhotoFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ProfilePhotoRoutesTest extends WebTestCase
{
    private string $directory;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $this->directory = sys_get_temp_dir().'/openprofile-photo-routes-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0o700);
        foreach (['DATABASE_URL' => 'sqlite:///'.$this->directory.'/test.sqlite', 'APP_BASE_URL' => 'https://profiles.example'] as $key => $value) {
            $this->previousEnvironment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->previousEnvironment as $key => [$server, $env, $process]) {
            if ($server === null) unset($_SERVER[$key]); else $_SERVER[$key] = $server;
            if ($env === null) unset($_ENV[$key]); else $_ENV[$key] = $env;
            $process === false ? putenv($key) : putenv($key.'='.$process);
        }
        if (isset($this->directory)) (new Filesystem())->remove($this->directory);
    }

    public function testOriginalUploadVisibilityReplacementAndDeletionThroughHttp(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        // Keep the isolated photo store when the browser makes another request.
        $client->disableReboot();
        self::getContainer()->set(ProfilePhotoStorage::class, new ProfilePhotoStorage($this->directory.'/photos', 'https://profiles.example'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $owner = (new User())->setEmail('photo-owner@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $member = (new User())->setEmail('photo-editor@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $outsider = (new User())->setEmail('photo-outsider@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $profile = new Profile('per_photo_http', ProfileType::Person, 'photo-owner');
        $draft = self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person, 'photo-owner', 'Photo Owner');
        $profile->setDraftData($draft);
        foreach ([$owner, $member, $outsider, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner), new ProfileMembership($member, $profile, MembershipRole::Editor)] as $entity) $em->persist($entity);
        $em->flush();

        $boot = $this->ownerWorkspace($client, $owner);
        self::assertSame('/api/profiles/per_photo_http/photo', $boot['api']['photoUpload']);
        $client->request('POST', $boot['api']['photoUpload'], [], ['photo' => $this->upload(PhotoFixture::squarePng())], ['HTTP_X_CSRF_TOKEN' => 'wrong-token']);
        self::assertResponseStatusCodeSame(403);
        self::assertDirectoryDoesNotExist($this->directory.'/photos');
        $client->request('POST', $boot['api']['photoUpload'], [], [], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', $boot['api']['photoUpload'], [], ['photo' => $this->upload('not a PNG')], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(422);

        $client->request('POST', $boot['api']['photoUpload'], [], ['photo' => $this->upload(PhotoFixture::png())], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Choose a square profile photo (1:1), with the same width and height.', json_decode($client->getResponse()->getContent(), true)['error']);

        $photo = $this->postPhoto($client, $boot, PhotoFixture::squarePng());
        $path = parse_url($photo, PHP_URL_PATH);
        $client->request('GET', $path);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng());
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => '*']);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng());
        $client->loginUser($member);
        $client->request('GET', $path);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng());
        $client->loginUser($outsider);
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $boot['api']['photoUpload'], [], ['photo' => $this->upload(PhotoFixture::squarePng())], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(404);
        $client->getCookieJar()->clear();
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

        $boot = $this->ownerWorkspace($client, $owner);
        $draft['photo'] = $photo;
        $draft['visibility']['photo'] = false;
        $this->save($client, $boot, $draft, 'publish');
        $client->getCookieJar()->clear();
        if (function_exists('imagepng') && function_exists('imagettftext')) {
            $client->request('GET', '/photo-owner/social.png');
            self::assertResponseHeaderSame('Content-Type', 'image/png');
            self::assertGreaterThan(0, $client->getRequest()->attributes->getInt('_op_hits'));
            $privateTag = $client->getResponse()->getEtag();
            self::assertNotNull($privateTag);
        }
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);

        $boot = $this->ownerWorkspace($client, $owner);
        $draft['visibility']['photo'] = true;
        $this->save($client, $boot, $draft, 'publish');
        $client->getCookieJar()->clear();
        if (isset($privateTag)) {
            $client->request('GET', '/photo-owner/social.png', server: ['HTTP_IF_NONE_MATCH' => $privateTag]);
            self::assertResponseStatusCodeSame(200);
            self::assertGreaterThan(0, $client->getRequest()->attributes->getInt('_op_hits'));
            self::assertNotSame($privateTag, $client->getResponse()->getEtag());
        }
        $client->request('GET', $path);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng(), public: true, immutable: true);
        $oldPhotoTag = $client->getResponse()->headers->get('ETag');
        $lastModified = $client->getResponse()->headers->get('Last-Modified');
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $oldPhotoTag]);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', $client->getInternalResponse()->getContent());
        $client->request('GET', $path, [], [], ['HTTP_IF_MODIFIED_SINCE' => $lastModified]);
        self::assertResponseStatusCodeSame(304);
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => '"different"', 'HTTP_IF_MODIFIED_SINCE' => $lastModified]);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng(), public: true, immutable: true);
        $client->request('GET', '/id/per_photo_http/embed/photo', [], [], ['HTTP_ORIGIN' => 'https://external.example']);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng(), public: true);
        $oldEmbedTag = $client->getResponse()->headers->get('ETag');
        $client->request('GET', '/id/per_photo_http/embed/photo', [], [], ['HTTP_IF_NONE_MATCH' => $oldEmbedTag, 'HTTP_ORIGIN' => 'https://external.example']);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', $client->getInternalResponse()->getContent());
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        $client->request('GET', '/id/per_photo_http/embed.json');
        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['photo']);
        $client->request('GET', '/photo-owner.json');
        self::assertResponseIsSuccessful();
        self::assertSame($photo, json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['photo']);

        $boot = $this->ownerWorkspace($client, $owner);
        $replacement = $this->postPhoto($client, $boot, PhotoFixture::squarePng(alternate: true));
        $replacementPath = parse_url($replacement, PHP_URL_PATH);
        $draft['photo'] = $replacement;
        $this->save($client, $boot, $draft, 'preserve');
        $client->getCookieJar()->clear();
        $client->request('GET', $path);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng(), public: true, immutable: true);
        $client->request('GET', $replacementPath);
        self::assertResponseStatusCodeSame(404);

        $boot = $this->ownerWorkspace($client, $owner);
        $this->save($client, $boot, $draft, 'publish');
        $client->getCookieJar()->clear();
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $oldPhotoTag, 'HTTP_IF_MODIFIED_SINCE' => $lastModified]);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($client->getResponse()->headers->has('ETag'));
        $client->request('GET', '/id/per_photo_http/embed/photo', [], [], ['HTTP_IF_NONE_MATCH' => $oldEmbedTag]);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng(alternate: true), public: true);
        $replacementEmbedTag = $client->getResponse()->headers->get('ETag');
        self::assertNotSame($oldEmbedTag, $replacementEmbedTag);
        $client->request('GET', $replacementPath);
        $this->assertOriginalPhoto($client, PhotoFixture::squarePng(alternate: true), public: true, immutable: true);
        $replacementTag = $client->getResponse()->headers->get('ETag');

        $boot = $this->ownerWorkspace($client, $owner);
        $this->save($client, $boot, $draft, 'unpublish');
        $client->getCookieJar()->clear();
        $client->request('GET', $replacementPath, [], [], ['HTTP_IF_NONE_MATCH' => $replacementTag]);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/id/per_photo_http/embed/photo', [], [], ['HTTP_IF_NONE_MATCH' => $replacementEmbedTag]);
        self::assertResponseStatusCodeSame(404);

        $boot = $this->ownerWorkspace($client, $owner);
        self::assertCount(2, glob($this->directory.'/photos/per_photo_http/*'));
        $client->request('DELETE', $boot['api']['delete'], [], [], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileDelete']]);
        self::assertResponseIsSuccessful();
        self::assertDirectoryDoesNotExist($this->directory.'/photos/per_photo_http');
        $client->request('GET', $replacementPath);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $boot['api']['photoUpload'], [], ['photo' => $this->upload(PhotoFixture::squarePng())], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testCurrentPublicFileMustStillExistToServeAWarmThumbnail(): void
    {
        if (!function_exists('imagepng')) self::markTestSkipped('Requires GD with PNG support.');
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $client->disableReboot();
        $storage = new ProfilePhotoStorage($this->directory.'/photos', 'https://profiles.example');
        self::getContainer()->set(ProfilePhotoStorage::class, $storage);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $profile = new Profile('per_thumbnail', ProfileType::Person, 'portrait');
        $image = imagecreatetruecolor(400, 400);
        ob_start();
        imagepng($image, null, 0);
        $bytes = ob_get_clean();
        $url = $storage->store($profile, $this->upload($bytes));
        $profile->setPublishedData(['displayName' => 'Portrait', 'photo' => $url, 'url' => 'https://profiles.example/portrait']);
        $em->persist($profile);
        $em->flush();
        $path = '/id/per_thumbnail/embed/photo';
        $client->request('GET', '/portrait');
        self::assertSelectorExists('img.avatar-card[src="'.$path.'"]');
        $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSame([160, 160], array_slice(getimagesizefromstring($client->getResponse()->getContent()), 0, 2));
        $tag = $client->getResponse()->getEtag();
        $client->request('GET', parse_url($url, PHP_URL_PATH));
        $this->assertOriginalPhoto($client, $bytes, public: true, immutable: true);

        if (function_exists('imagettftext')) {
            $client->request('GET', '/portrait/social.png');
            self::assertResponseHeaderSame('Content-Type', 'image/png');
            $preview = imagecreatefromstring($client->getResponse()->getContent());
            self::assertSame(0x000000, imagecolorat($preview, 520, 135));
            $previewTag = $client->getResponse()->getEtag();
        }
        $storage->purge($profile);
        if (isset($previewTag)) {
            $client->request('GET', '/portrait/social.png', server: ['HTTP_IF_NONE_MATCH' => $previewTag]);
            self::assertResponseStatusCodeSame(200);
            self::assertNotSame($previewTag, $client->getResponse()->getEtag());
            self::assertSame(0xffffff, imagecolorat(imagecreatefromstring($client->getResponse()->getContent()), 520, 135));
        }
        $client->request('GET', $path, server: ['HTTP_IF_NONE_MATCH' => $tag]);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($client->getResponse()->headers->has('ETag'));
    }

    public function testUploadRateLimitIsAccountScopedAndDoesNotAllocateAdditionalFiles(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $client->disableReboot();
        self::getContainer()->set(ProfilePhotoStorage::class, new ProfilePhotoStorage($this->directory.'/photos', 'https://profiles.example'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('upload-limit@example.org')->setPassword('unused-test-hash');
        $profile = new Profile('per_photo_limit', ProfileType::Person, 'upload-limit');
        $profile->setDraftData(self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person, 'upload-limit', 'Upload Limit'));
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner)] as $entity) $em->persist($entity);
        $em->flush();
        $boot = $this->ownerWorkspace($client, $owner);
        for ($attempt = 0; $attempt < 12; ++$attempt) {
            $client->request('POST', $boot['api']['photoUpload'], [], ['photo' => $this->upload(PhotoFixture::squarePng())], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
            self::assertResponseStatusCodeSame(201);
        }
        $client->request('POST', $boot['api']['photoUpload'], [], ['photo' => $this->upload(PhotoFixture::squarePng(alternate: true))], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertCount(1, glob($this->directory.'/photos/per_photo_limit/*'));
    }

    private function ownerWorkspace(KernelBrowser $client, User $owner): array
    {
        $client->loginUser($owner);
        $client->request('GET', '/editor');
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        return json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    private function postPhoto(KernelBrowser $client, array $boot, string $bytes): string
    {
        $client->request('POST', $boot['api']['photoUpload'], [], ['photo' => $this->upload($bytes)], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(201);
        $result = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($result['ok']);
        self::assertSame('https://profiles.example/media/profiles/per_photo_http/'.hash('sha256', $bytes).'.png', $result['photo']);
        return $result['photo'];
    }

    private function assertOriginalPhoto(KernelBrowser $client, string $bytes, bool $public = false, bool $immutable = false): void
    {
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective($public ? 'no-cache' : 'no-store'));
        self::assertSame($public, $client->getResponse()->headers->has('ETag'));
        self::assertSame($immutable, $client->getResponse()->headers->has('Last-Modified'));
        self::assertSame($bytes, $client->getInternalResponse()->getContent());
    }

    private function save(KernelBrowser $client, array $boot, array $draft, string $action): void
    {
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => $action], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
    }

    private function upload(string $bytes): UploadedFile
    {
        $path = tempnam($this->directory, 'source-');
        if ($path === false) throw new \RuntimeException('Could not create an upload fixture.');
        file_put_contents($path, $bytes);
        return new UploadedFile($path, 'original.png', 'image/png', null, true);
    }
}
