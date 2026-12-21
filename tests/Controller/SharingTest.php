<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use App\Tests\Fixtures\PhotoFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SharingTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-sharing-');
        if ($path === false) throw new \RuntimeException('Could not create an isolated test database.');
        $this->databasePath = $path;
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example'] as $key => $value) {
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
        if ($this->databasePath !== null) @unlink($this->databasePath);
    }

    public function testOnlyPublishedCardIsEmbeddableAndRemainsAnonymous(): void
    {
        [$client, $owner] = $this->fixture();
        $client->request('GET', '/app/sharing');
        self::assertResponseRedirects('https://profiles.example/login');
        foreach (['per_share_person' => 'Nora Winter', 'org_share_company' => 'Studio Morgen'] as $id => $name) {
            $client->request('GET', '/id/'.$id.'/embed?theme=dark');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('.embed-card.h-card h1.p-name', $name);
            self::assertSelectorCount($id === 'org_share_company' ? 1 : 0, '.p-name.p-org');
            self::assertSelectorNotExists('.u-photo, .u-email, .p-tel, .p-note');
            self::assertSelectorTextSame('.embed-card footer', 'View profile ↗');
            self::assertSelectorExists('.embed-card footer > a:only-child');
            self::assertSelectorExists('html[data-theme="dark"]');
            self::assertSelectorNotExists('script,form');
            $response = $client->getResponse();
            self::assertFalse($response->headers->has('X-Frame-Options'));
            self::assertFalse($response->headers->has('Set-Cookie'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertStringContainsString('frame-ancestors *', $response->headers->get('Content-Security-Policy'));
            self::assertStringContainsString("script-src 'none'", $response->headers->get('Content-Security-Policy'));
            foreach (['PRIVATE_BIO_CANARY', 'UNPUBLISHED_NAME_CANARY', 'private@example.org', 'public@example.org', 'Private Street', 'login@example.org', 'plausible.io'] as $value) {
                self::assertStringNotContainsString($value, $response->getContent());
            }
        }
        $client->request('GET', '/id/per_share_person/embed?theme[]=evil');
        self::assertSelectorExists('html[data-theme="light"]');
        $client->request('POST', '/id/per_share_person/embed');
        self::assertResponseStatusCodeSame(405);
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        $client->request('GET', '/nora-share');
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        $client->loginUser($owner);
        $client->request('GET', '/id/per_share_person/embed');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/app/sharing');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
    }

    public function testSharingTabsAndLegacySignaturePreserveTheAuthorizedProfile(): void
    {
        [$client, $owner] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/app/sharing?profile=org_share_company&tab=badges&theme=dark');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href*="source=draft"]');
        self::assertSelectorExists('.sharing-tabs a[href*="profile=org_share_company"][href*="theme=dark"]');
        $code = $client->getCrawler()->filter('#sharing-code')->text();
        self::assertStringContainsString('href="https://profiles.example/morgen-share" rel="me"', $code);
        self::assertStringContainsString('sharing-badge-dark.svg', $code);
        self::assertTrue(self::getContainer()->get(\App\Service\WebsiteVerification::class)->hasBacklink($code, 'https://profiles.example/morgen-share'));
        $client->request('GET', '/app/sharing?profile=org_share_company&tab=card&theme=light');
        self::assertResponseIsSuccessful();
        $code = $client->getCrawler()->filter('#sharing-code')->text();
        self::assertStringContainsString('<openprofile-card profile-id="org_share_company" theme="light">', $code);
        self::assertMatchesRegularExpression('~https://profiles\.example/assets/profile-card\.js\?v=[a-f0-9]{16}~', $code);
        self::assertStringContainsString('href="https://profiles.example/morgen-share" rel="me"', $code);
        self::assertStringNotContainsString('<iframe', $code);
        self::assertSelectorExists('openprofile-card[profile-id="org_share_company"]');
        self::assertSelectorNotExists('iframe.sharing-preview-frame');
        $client->request('GET', '/formats?format=signature&profile=org_share_company&source=published');
        self::assertResponseRedirects('/app/sharing?tab=signature&profile=org_share_company&source=published', 302);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#email-signature-panel');
        self::assertSelectorExists('.sharing-tabs a[href*="source=published"]');
        $client->request('GET', '/formats?profile=org_share_company');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#email-signature-panel');
        self::assertSelectorExists('[data-code-format="qr"]');
        $client->request('GET', '/app/sharing?profile=per_not_owned');
        self::assertResponseStatusCodeSame(404);
    }

    public function testEmbedUsesStableIdAndBecomesUnavailableAfterUnpublishOrDelete(): void
    {
        [$client] = $this->fixture();
        $client->request('GET', '/id/per_share_person/embed');
        self::assertSelectorTextSame('h1', 'Nora Winter');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person']);
        $profile->setHandle('renamed-share');
        $profile->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        $client->request('GET', '/id/per_share_person/embed');
        self::assertSelectorExists('a.u-url.u-uid[href="https://profiles.example/renamed-share"]');
        $client->request('GET', '/id/per_share_person/embed.json', [], [], ['HTTP_ORIGIN' => 'https://other.example']);
        self::assertResponseIsSuccessful();
        self::assertSame('https://profiles.example/renamed-share', json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['url']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person'])->setPublishedData(null);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => 'org_share_company'])->softDelete();
        $em->flush();
        foreach (['per_share_person', 'org_share_company', 'per_nonexistent'] as $id) {
            $client->request('GET', '/id/'.$id.'/embed');
            self::assertResponseStatusCodeSame(404);
            self::assertSelectorTextContains('.embed-unavailable', 'Profile unavailable.');
            self::assertSelectorNotExists('.h-card');
            self::assertStringNotContainsString('Nora Winter', $client->getResponse()->getContent());
            $client->request('GET', '/id/'.$id.'/embed/photo');
            self::assertResponseStatusCodeSame(404);
            self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
            $client->request('GET', '/id/'.$id.'/embed.json', [], [], ['HTTP_ORIGIN' => 'https://other.example']);
            self::assertResponseStatusCodeSame(404);
            self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
            self::assertSame(['error' => 'profile_unavailable'], json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));
        }
    }

    public function testWidgetDataIsAnonymousAndLimitedToPublicCardFields(): void
    {
        [$client, $owner] = $this->fixture();
        foreach (['per_share_person' => 'Nora Winter', 'org_share_company' => 'Studio Morgen'] as $id => $name) {
            $client->request('GET', '/id/'.$id.'/embed.json', [], [], ['HTTP_ORIGIN' => 'https://external.example']);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
            self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
            self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-cache'));
            self::assertNotEmpty($client->getResponse()->headers->get('ETag'));
            self::assertFalse($client->getResponse()->headers->has('Last-Modified'));
            self::assertFalse($client->getResponse()->headers->has('Access-Control-Allow-Credentials'));
            self::assertFalse($client->getResponse()->headers->has('Set-Cookie'));
            $data = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['name', 'initials', 'descriptor', 'location', 'bio', 'photo', 'organization', 'handle', 'url'], array_keys($data));
            self::assertSame($name, $data['name']);
            self::assertFalse($data['photo']);
            foreach (['PRIVATE_BIO_CANARY', 'UNPUBLISHED_NAME_CANARY', 'private@example.org', 'public@example.org', 'Private Street', 'login@example.org'] as $private) {
                self::assertStringNotContainsString($private, $client->getResponse()->getContent());
            }
        }
        // No general-purpose CORS change on other formats or authenticated pages.
        $client->request('GET', '/nora-share.json', [], [], ['HTTP_ORIGIN' => 'https://external.example']);
        self::assertFalse($client->getResponse()->headers->has('Access-Control-Allow-Origin'));
        $client->request('POST', '/id/per_share_person/embed.json');
        self::assertResponseStatusCodeSame(405);
        $client->loginUser($owner);
        $client->request('GET', '/id/per_share_person/embed.json');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
    }

    public function testWidgetConditionalRefreshAndUnpublishKeepCorsAndPrivacy(): void
    {
        [$client] = $this->fixture();
        $path = '/id/per_share_person/embed.json';
        $client->request('GET', $path, [], [], ['HTTP_ORIGIN' => 'https://external.example']);
        $tag = $client->getResponse()->headers->get('ETag');
        self::assertNotEmpty($tag);
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tag, 'HTTP_ORIGIN' => 'https://external.example']);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', $client->getResponse()->getContent());
        self::assertResponseHeaderSame('ETag', $tag);
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        self::assertFalse($client->getResponse()->headers->has('Set-Cookie'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person']);
        $publication = $profile->getPublishedData();
        $publication['jobTitle'] = 'Lead Product Designer';
        $profile->setPublishedData($publication);
        $em->flush();
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tag]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Lead Product Designer', $client->getResponse()->getContent());
        self::assertNotSame($tag, $client->getResponse()->headers->get('ETag'));
        $tag = $client->getResponse()->headers->get('ETag');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person'])->setPublishedData(null);
        $em->flush();
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tag, 'HTTP_ORIGIN' => 'https://external.example']);
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        self::assertFalse($client->getResponse()->headers->has('ETag'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testLegacyPublicRasterPhotoAndPrivateReplacement(): void
    {
        [$client] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person']);
        $public = $profile->getPublishedData();
        // Inline photos need not be square.
        $bytes = PhotoFixture::png();
        $public['photo'] = 'data:image/png;base64,'.base64_encode($bytes);
        $profile->setPublishedData($public);
        $draft = $profile->getDraftData();
        $draft['photo'] = 'data:image/png;base64,'.base64_encode(PhotoFixture::squarePng(alternate: true));
        $draft['visibility']['photo'] = false;
        $profile->setDraftData($draft);
        $em->flush();
        $client->request('GET', '/id/per_share_person/embed.json');
        self::assertTrue(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['photo']);
        self::assertStringNotContainsString('data:image', $client->getResponse()->getContent());
        $client->request('GET', '/id/per_share_person/embed');
        self::assertSelectorExists('.h-card img.embed-avatar.u-photo[src="/id/per_share_person/embed/photo"]');
        $client->request('GET', '/id/per_share_person/embed/photo', [], [], ['HTTP_ORIGIN' => 'https://external.example']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-cache'));
        self::assertNotEmpty($client->getResponse()->headers->get('ETag'));
        self::assertFalse($client->getResponse()->headers->has('Last-Modified'));
        self::assertSame($bytes, $client->getResponse()->getContent());
        // An external URL or mislabeled payload must not be fetched or served.
        foreach (['https://external.example/image.png', 'data:image/png;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>'), 'data:image/jpeg;base64,'.base64_encode($bytes), null] as $invalid) {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person']);
            $public = $profile->getPublishedData();
            if ($invalid === null) unset($public['photo']); else $public['photo'] = $invalid;
            $profile->setPublishedData($public);
            $em->flush();
            $client->request('GET', '/id/per_share_person/embed.json');
            self::assertFalse(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['photo']);
            $client->request('GET', '/id/per_share_person/embed/photo');
            self::assertResponseStatusCodeSame(404);
        }
    }

    private function fixture(): array
    {
        $client = self::createClient(['debug' => false], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $owner = (new User())->setEmail('login@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $em->persist($owner);
        $factory = self::getContainer()->get(ProfileDraftFactory::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        foreach ([[ProfileType::Person, 'per_share_person', 'nora-share', 'Nora Winter'], [ProfileType::Organization, 'org_share_company', 'morgen-share', 'Studio Morgen']] as [$type, $id, $handle, $name]) {
            $profile = new Profile($id, $type, $handle);
            $draft = $factory->create($type, $handle, $name);
            $draft['bio'] = 'PRIVATE_BIO_CANARY';
            $draft['visibility']['bio'] = false;
            $draft['street'] = 'Private Street';
            $draft['visibility']['street'] = false;
            $draft['emails'] = [
                ['id' => 'private', 'label' => 'Other', 'address' => 'private@example.org', 'public' => false],
                ['id' => 'public', 'label' => 'Work', 'address' => 'public@example.org', 'public' => true],
            ];
            $draft['jobTitle'] = 'Product Designer';
            $draft['visibility']['jobTitle'] = true;
            $profile->setPublishedData($sanitizer->publishFromDraft($profile, $draft));
            $draft['firstName'] = 'UNPUBLISHED_NAME_CANARY';
            $profile->setDraftData($draft);
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        }
        $em->flush();
        return [$client, $owner];
    }
}
