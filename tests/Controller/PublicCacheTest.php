<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\SiteSettings;
use App\Enum\ProfileType;
use App\Repository\SiteSettingsRepository;
use App\Service\ProfileVerificationManager;
use App\Service\ProfileSocialImage;
use App\Tests\Fixtures\PhotoFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PublicCacheTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Profile $person;
    private array $previousDatabase = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->previousDatabase = [$_SERVER['DATABASE_URL'] ?? null, $_ENV['DATABASE_URL'] ?? null, getenv('DATABASE_URL')];
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';
        putenv('DATABASE_URL=sqlite:///:memory:');
        $this->client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(\Doctrine\DBAL\Platforms\SQLitePlatform::class, $this->em->getConnection()->getDatabasePlatform());
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->em->persist(new SiteSettings());
        $this->em->flush();
        $id = 'per_cache_'.bin2hex(random_bytes(5));
        $this->person = new Profile($id, ProfileType::Person, 'cache-person');
        $this->person->setPublishedData([
            'id' => $id, 'handle' => 'cache-person', 'displayName' => 'Initial Name',
            'profileType' => 'person', 'url' => 'https://profiles.example/cache-person',
            'bio' => 'Public biography',
        ]);
        $this->em->persist($this->person);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        [$server, $env, $process] = $this->previousDatabase;
        if ($server === null) unset($_SERVER['DATABASE_URL']); else $_SERVER['DATABASE_URL'] = $server;
        if ($env === null) unset($_ENV['DATABASE_URL']); else $_ENV['DATABASE_URL'] = $env;
        $process === false ? putenv('DATABASE_URL') : putenv('DATABASE_URL='.$process);
    }

    private function get(string $url, int $status = 200, ?string $tag = null): string
    {
        $this->client->request('GET', $url, server: $tag ? ['HTTP_IF_NONE_MATCH' => $tag] : []);
        self::assertResponseStatusCodeSame($status);
        // BrowserKit resets Doctrine services between requests.
        $this->person = $this->em->find(Profile::class, $this->person->getId());
        return (string) $this->client->getResponse()->getContent();
    }

    private function assertHit(): void
    {
        self::assertGreaterThan(0, $this->client->getRequest()->attributes->getInt('_op_hits'));
    }

    public function testSocialImageTracksOnlyPublishedInputsAndRechecksAccessOnEveryRequest(): void
    {
        if (!function_exists('imagepng') || !function_exists('imagettftext')) self::markTestSkipped('Requires GD with PNG and FreeType.');
        $images = self::getContainer()->get(ProfileSocialImage::class);
        $images->warm($this->person);
        $url = '/cache-person/social.png';
        $first = $images->metadata($this->person);
        $bytes = $this->get($url.'?v=arbitrary');
        $this->assertHit();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertSame([1200, 630, IMAGETYPE_PNG], array_slice(getimagesizefromstring($bytes), 0, 3));
        $tag = $this->client->getResponse()->getEtag();
        self::assertNotNull($tag);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-cache'));
        $this->person->setDraftData([
            'firstName' => 'Secret', 'jobTitle' => 'Private role', 'theme' => '1337',
            'photo' => 'data:image/png;base64,'.base64_encode(PhotoFixture::squarePng()),
        ]);
        $this->em->flush();
        self::assertSame($first, $images->metadata($this->person));
        $this->get($url, 304, $tag);
        $this->assertHit();

        // A public job or company change must not invalidate the image or its URL.
        foreach (['organization' => 'Example Studio', 'jobTitle' => 'Designer'] as $field => $value) {
            $this->person->setPublishedData($this->person->getPublishedData() + [$field => $value]);
            $this->em->flush();
            self::assertSame($first, $images->metadata($this->person));
            $this->get($url, 304, $tag);
            $this->assertHit();
        }

        $previous = $first;
        foreach ([
            ['_profileTheme' => '1337'], ['displayName' => 'New Name'],
            ['photo' => 'data:image/png;base64,'.base64_encode(PhotoFixture::squarePng())],
            ['photo' => 'data:image/png;base64,'.base64_encode(PhotoFixture::squarePng(true))],
            ['photo' => null],
        ] as $change) {
            $this->person->setPublishedData(array_replace($this->person->getPublishedData(), $change));
            $this->em->flush();
            $current = $images->metadata($this->person);
            self::assertNotSame($previous['url'], $current['url']);
            $updated = $this->get($url.'?'.parse_url($previous['url'], PHP_URL_QUERY), 200, $tag);
            self::assertNotSame(hash('sha256', $bytes), hash('sha256', $updated));
            $tag = $this->client->getResponse()->getEtag();
            $previous = $current;
            $bytes = $updated;
        }
        $this->person->setPublishedData(null);
        $this->em->flush();
        $this->get($url, 404, $tag);
        self::assertFalse($this->client->getResponse()->headers->has('ETag'));
        self::assertNull($images->png($this->person));
    }

    public function testHistoricalSocialImageFollowsTheHandleAndDisappearsOnDeletion(): void
    {
        if (!function_exists('imagepng') || !function_exists('imagettftext')) self::markTestSkipped('Requires GD with PNG and FreeType.');
        $this->get('/cache-person/social.png');
        $tag = $this->client->getResponse()->getEtag();
        $this->person->setHandle('new-address');
        $this->em->flush();
        $this->client->request('HEAD', '/new-address/social.png', server: ['HTTP_IF_NONE_MATCH' => $tag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('', $this->client->getInternalResponse()->getContent());
        self::assertNotSame($tag, $this->client->getResponse()->getEtag());
        $this->get('/cache-person/social.png?v=old', 301, $tag);
        self::assertResponseRedirects('/new-address/social.png?v=old', 301);
        $this->person->softDelete();
        $this->em->flush();
        $this->get('/cache-person/social.png', 404, $tag);
        $this->get('/new-address/social.png', 404, $tag);
    }

    public function testCachedFilesStillCheckPublicationDraftsAndChangesWithinOneSecond(): void
    {
        $url = '/id/'.$this->person->getPublicId();
        $small = $this->get('/cache-person.json');
        self::assertSame($small, $this->get('/cache-person.json'));
        self::assertFalse($this->client->getRequest()->attributes->has('_op_hits'));
        self::assertFalse($this->client->getRequest()->attributes->has('_op_misses'));

        $this->person->setPublishedData($this->person->getPublishedData() + [
            'links' => array_map(static fn (int $i) => [
                'label' => 'Project '.$i, 'url' => 'https://projects.example/sample/project-'.$i,
            ], range(1, 25)),
        ]);
        $this->em->flush();
        $first = $this->get('/cache-person.json');
        self::assertSame($first, $this->get($url.'.json'));
        $this->assertHit();
        $tag = $this->client->getResponse()->getEtag();
        $this->person->setDraftData(['bio' => 'Secret draft']);
        $this->em->flush();
        $this->get($url.'.json', 304, $tag);
        $this->assertHit();

        $this->person->setPublishedData(array_replace($this->person->getPublishedData(), ['bio' => 'Changed biography']));
        $this->em->flush();
        $updated = $this->get($url.'.json', 200, $tag);
        self::assertStringContainsString('Changed biography', $updated);
        self::assertStringNotContainsString('Secret draft', $updated);

        $tags = [];
        foreach (['.json', '.jsonld', '.vcf', '.md', '.jscontact.json', '/embed.json', '.qr'] as $suffix) {
            $this->get($url.$suffix);
            $tags[$suffix] = $this->client->getResponse()->getEtag();
            $this->get($url.$suffix, 304, $tags[$suffix]);
            $this->assertHit();
        }
        $this->person->setPublishedData(null);
        $this->em->flush();
        foreach ($tags as $suffix => $etag) {
            $this->get($url.$suffix, 404, $etag);
            self::assertFalse($this->client->getResponse()->headers->has('ETag'));
        }
    }

    public function testAvatarLinksToItsOwnProfileOnlyOnExtensionPages(): void
    {
        $this->person->setPublishedData($this->person->getPublishedData() + [
            'photo' => 'data:image/png;base64,'.base64_encode(PhotoFixture::squarePng()),
            'extensions' => ['career' => ['enabled' => true]],
        ]);
        $org = new Profile('org_avatar_links', ProfileType::Organization, 'example-studio');
        $org->setPublishedData([
            'profileType' => 'organization', 'displayName' => 'Example Studio',
            'extensions' => array_fill_keys(['team', 'projects', 'publications', 'services', 'wallet'], ['enabled' => true]),
        ]);
        $this->em->persist($org);
        $this->em->flush();

        foreach (['/cache-person' => ['career'], '/example-studio' => ['team', 'projects', 'publications', 'services', 'wallet']] as $path => $tabs) {
            foreach ($tabs as $tab) {
                $this->get($path.'/'.$tab.'?ref=test');
                $link = $this->client->getCrawler()->filter('.card-identity a.card-avatar-link');
                self::assertCount(1, $link);
                self::assertSame($path, $link->attr('href'));
                self::assertNotEmpty($link->attr('aria-label'));
                self::assertCount(1, $link->filter($tab === 'career' ? 'img.avatar-card' : 'div.avatar-card'));
                self::assertSelectorExists('.card-identifier-link[href="'.$path.'"]');
            }
            $this->get($path);
            self::assertSelectorExists('.card-identity > .avatar-card');
            self::assertSelectorNotExists('.card-identity a');
            $this->get($path.'/'.$tabs[0]);
            $this->assertHit();
            self::assertSelectorExists('.card-avatar-link[href="'.$path.'"] > .avatar-card');
        }
    }

    public function testHeaderReusesMarkupWithANewNonceAndFollowsVerificationExpiry(): void
    {
        $this->person->setPublishedData($this->person->getPublishedData() + ['legalNotice' => ['text' => str_repeat('Public legal notice. ', 100)]]);
        $this->em->flush();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $proof = $manager->upsertVerified($this->person, 'github', '54321', [
            'login' => 'proof-name', 'url' => 'https://github.com/proof-name',
        ], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($proof, true);
        $this->get('/cache-person');
        $csp = $this->client->getResponse()->headers->get('Content-Security-Policy');
        $html = $this->get('/cache-person');
        $this->assertHit();
        self::assertStringContainsString('proof-name', $html);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertNotSame($csp, $this->client->getResponse()->headers->get('Content-Security-Policy'));
        $this->get('/cache-person.json');
        self::assertStringContainsString('proof-name', $this->get('/cache-person.json'));
        $this->assertHit();
        $tag = $this->client->getResponse()->getEtag();
        $proof = $this->em->find($proof::class, $proof->getId());
        $proof->verify($proof->getDetails(), new \DateTimeImmutable('-1 second'), null);
        $this->em->flush();
        self::assertStringNotContainsString('proof-name', $this->get('/cache-person.json', 200, $tag));
        self::assertStringNotContainsString('proof-name', $this->get('/cache-person'));
    }

    public function testSitemapInvalidationFollowsTheDatabaseTransactionAndIgnoresDrafts(): void
    {
        $settings = self::getContainer()->get(SiteSettingsRepository::class);
        $revision = $settings->sitemapRevision();
        self::assertNotNull($revision);
        $first = $this->get('/sitemap.xml');
        self::assertStringContainsString('/cache-person</loc>', $first);
        $this->person->setDraftData(['bio' => 'Draft']);
        $this->em->flush();
        self::assertSame($revision, $settings->sitemapRevision());
        self::assertSame($first, $this->get('/sitemap.xml'));
        $this->assertHit();

        $this->em->beginTransaction();
        $this->person->setSitemapOptIn(false);
        $this->em->flush();
        self::assertNotSame($revision, $settings->sitemapRevision());
        self::assertStringNotContainsString('/cache-person', $this->get('/sitemap.xml'));
        $this->em->rollback();
        $this->em->refresh($this->person);
        self::assertSame($revision, $settings->sitemapRevision());
        self::assertSame($first, $this->get('/sitemap.xml'));
        $this->assertHit();

        $this->person->setHandle('cache-renamed');
        $this->person->setPublishedData(['displayName' => 'Changed', 'extensions' => ['services' => ['enabled' => true]]]);
        $this->em->flush();
        $xml = $this->get('/sitemap.xml');
        self::assertStringContainsString('/cache-renamed/services</loc>', $xml);
        self::assertStringNotContainsString('/cache-person', $xml);
        $this->person->softDelete();
        $this->em->flush();
        self::assertStringNotContainsString('cache-renamed', $this->get('/sitemap.xml'));
    }

    public function testThumbnailVariantsAreRevalidatedAndDisappearWithThePhoto(): void
    {
        if (!function_exists('imagepng')) self::markTestSkipped('Requires GD with PNG support.');
        $image = imagecreatetruecolor(640, 480);
        imagefilledrectangle($image, 0, 0, 639, 479, imagecolorallocate($image, 20, 90, 160));
        ob_start();
        imagepng($image, null, 0);
        $bytes = ob_get_clean();
        $data = $this->person->getPublishedData();
        $this->person->setPublishedData($data + ['photo' => 'data:image/png;base64,'.base64_encode($bytes)]);
        $this->em->flush();
        $path = '/id/'.$this->person->getPublicId().'/embed/photo';
        $small = $this->get($path);
        self::assertSame([160, 120], array_slice(getimagesizefromstring($small), 0, 2));
        self::assertLessThan(strlen($bytes), strlen($small));
        $tag = $this->client->getResponse()->getEtag();
        $this->get($path, 304, $tag);
        $this->assertHit();
        $large = $this->get($path.'?size=320', 200, $tag);
        self::assertSame([320, 240], array_slice(getimagesizefromstring($large), 0, 2));
        $this->person->setPublishedData($data);
        $this->em->flush();
        $this->get($path, 404, $tag);
        $this->get($path.'?size=320', 404);
    }

    public function testWidgetScriptTracksItsStylesheetAndScriptTogether(): void
    {
        $assets = dirname(__DIR__, 2).'/public/assets/';
        $fingerprint = static fn (string $file) => substr(hash_file('sha256', $assets.$file), 0, 16);
        $expected = substr(hash('sha256', $fingerprint('profile-card.js').$fingerprint('sharing-widget.css')), 0, 16);
        $sharing = self::getContainer()->get(\App\Service\ProfileSharing::class);
        self::assertStringEndsWith('/assets/profile-card.js?v='.$expected, $sharing->widgetScriptUrl());
    }

    public function testAllTemplatesUseIdenticalContentVersionsForTheSameFile(): void
    {
        $version = substr(hash_file('sha256', dirname(__DIR__, 2).'/public/assets/app.css'), 0, 16);
        foreach (['/cache-person', '/register', '/login'] as $path) {
            self::assertStringContainsString('/assets/app.css?v='.$version, $this->get($path));
        }
    }
}
