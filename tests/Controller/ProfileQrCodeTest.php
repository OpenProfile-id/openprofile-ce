<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileQrCode;
use App\Service\ProfileStateSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProfileQrCodeTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-qr-');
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

    public function testPublishedPeopleAndOrganizationsExposeTheSameImageByHandleAndStableId(): void
    {
        [$client, , $person, $organization] = $this->fixture();
        foreach ([$person, $organization] as $profile) {
            $client->request('GET', '/'.$profile->getHandle());
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-card-formats-panel] a[href="/'.$profile->getHandle().'.qr"][type="image/svg+xml"]');
            $client->request('GET', '/'.$profile->getHandle().'.qr');
            $this->assertQrResponse($client, 'inline; filename="'.$profile->getHandle().'-qr.svg"');
            $body = $client->getResponse()->getContent();
            self::assertSame((new ProfileQrCode('https://profiles.example'))->svg($profile), $body);
            $client->request('GET', '/id/'.$profile->getPublicId().'.qr');
            $this->assertQrResponse($client, 'inline; filename="'.$profile->getPublicId().'-qr.svg"');
            self::assertSame($body, $client->getResponse()->getContent());

            $client->request('GET', '/'.$profile->getHandle().'.qr?download=1');
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('attachment;', $client->getResponse()->headers->get('Content-Disposition', ''));
            self::assertStringContainsString($profile->getHandle().'-qr.svg', $client->getResponse()->headers->get('Content-Disposition', ''));
            self::assertSame($body, $client->getResponse()->getContent());
        }
    }

    public function testQrConditionalRequestsAndDownloadDisposition(): void
    {
        [$client, , $person] = $this->fixture();
        $path = '/id/'.$person->getPublicId().'.qr';
        $client->request('GET', $path);
        $tag = $client->getResponse()->headers->get('ETag');
        self::assertNotEmpty($tag);
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tag]);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', $client->getResponse()->getContent());
        $client->request('GET', $path.'?download=1', [], [], ['HTTP_IF_NONE_MATCH' => $tag]);
        self::assertResponseIsSuccessful();
        self::assertNotSame($tag, $client->getResponse()->headers->get('ETag'));
        self::assertStringStartsWith('attachment;', $client->getResponse()->headers->get('Content-Disposition', ''));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => $person->getPublicId()]);
        $profile->setHandle('qr-conditional-rename');
        $em->flush();
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tag]);
        self::assertResponseIsSuccessful();
        self::assertNotSame($tag, $client->getResponse()->headers->get('ETag'));
        $tag = $client->getResponse()->headers->get('ETag');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => $person->getPublicId()])->setPublishedData(null);
        $em->flush();
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tag]);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($client->getResponse()->headers->has('ETag'));
    }

    public function testRequestHostQueriesAndPrivateDraftChangesCannotAlterTheQrTarget(): void
    {
        [$client, , $person] = $this->fixture();
        $client->request('GET', '/qr-person.qr');
        self::assertResponseIsSuccessful();
        $body = $client->getResponse()->getContent();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $stored = $em->getRepository(Profile::class)->findOneBy(['publicId' => $person->getPublicId()]);
        $draft = $stored->getDraftData();
        $draft['url'] = 'https://private-draft.example/';
        $draft['handle'] = 'unsaved-handle';
        $draft['emails'][0]['address'] = 'private-only@example.org';
        $stored->setDraftData($draft);
        $em->flush();
        $client->request('GET', 'https://untrusted-host.example/qr-person.qr?url=https://untrusted-target.example/&handle=qr-company&publicId=org_qr_company&download[]=1');
        $this->assertQrResponse($client, 'inline; filename="qr-person-qr.svg"');
        self::assertSame($body, $client->getResponse()->getContent());
        foreach (['private-only', 'unsaved-handle', 'untrusted-target', 'untrusted-host', 'private-draft'] as $private) {
            self::assertStringNotContainsString($private, $body);
        }
    }

    public function testHandleAliasesAndStableIdsFollowTheCurrentAddressAfterRename(): void
    {
        [$client, , $person] = $this->fixture();
        $client->request('GET', '/id/'.$person->getPublicId().'.qr');
        $before = $client->getResponse()->getContent();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $stored = $em->getRepository(Profile::class)->findOneBy(['publicId' => $person->getPublicId()]);
        $stored->setHandle('qr-renamed-person');
        $em->flush();
        $client->request('GET', '/qr-person.qr?download=1&handle=attacker');
        self::assertResponseRedirects('/qr-renamed-person.qr?download=1', 301);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $after = $client->getResponse()->getContent();
        self::assertNotSame($before, $after);
        self::assertSame((new ProfileQrCode('https://profiles.example'))->svg($stored), $after);
        $client->request('GET', '/id/'.$person->getPublicId().'.qr');
        $this->assertQrResponse($client, 'inline; filename="'.$person->getPublicId().'-qr.svg"');
        self::assertSame($after, $client->getResponse()->getContent());
    }

    public function testUnpublishedDeletedAndUnknownProfilesDoNotExposeQrImagesEvenToTheirOwner(): void
    {
        [$client, $owner, $person, $organization] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $person->setPublishedData(null);
        $publication = $organization->getPublishedData();
        $organization->softDelete()->setPublishedData($publication);
        $em->flush();
        $paths = ['/qr-person.qr', '/id/per_qr_person.qr', '/qr-company.qr', '/id/org_qr_company.qr', '/missing-profile.qr', '/id/per_missing_profile.qr'];
        foreach ([false, true] as $signedIn) {
            if ($signedIn) $client->loginUser($owner);
            foreach ($paths as $path) {
                $client->request('GET', $path);
                self::assertResponseStatusCodeSame(404);
                self::assertFalse($client->getResponse()->headers->has('Location'));
                self::assertFalse($client->getResponse()->headers->has('Content-Disposition'));
            }
        }
    }

    public function testHeadAndReadOnlyRoutesPreserveTheProfileAndRejectMalformedIdentities(): void
    {
        [$client, , $person] = $this->fixture();
        foreach (['/qr-person.qr', '/id/'.$person->getPublicId().'.qr'] as $path) {
            $client->request('HEAD', $path);
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('image/svg+xml', $client->getResponse()->headers->get('Content-Type', ''));
            self::assertSame('', $client->getResponse()->getContent());
            foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $client->request($method, $path);
                self::assertResponseStatusCodeSame(405);
            }
        }
        foreach (['/x.qr', '/-bad-name.qr', '/'.str_repeat('x', 31).'.qr', '/id/per_.qr', '/id/user_example.qr', '/id/PER_QR_PERSON.qr'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
        }
        $client->request('GET', '/qr-person.json');
        self::assertResponseIsSuccessful();
        self::assertSame('per_qr_person', json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id']);
    }

    public function testMountedInstallationsEncodeTheConfiguredBasePathExactlyOnce(): void
    {
        $_SERVER['APP_BASE_URL'] = $_ENV['APP_BASE_URL'] = 'https://profiles.example/profiles/';
        putenv('APP_BASE_URL=https://profiles.example/profiles/');
        [$client, , $person] = $this->fixture();
        $mount = ['SCRIPT_NAME' => '/profiles/index.php', 'PHP_SELF' => '/profiles/index.php', 'SCRIPT_FILENAME' => '/var/www/public/index.php'];
        $client->request('GET', '/profiles/qr-person.qr', [], [], $mount);
        self::assertResponseIsSuccessful();
        self::assertSame((new ProfileQrCode('https://profiles.example/profiles'))->svg($person), $client->getResponse()->getContent());
        $client->request('GET', '/profiles/id/'.$person->getPublicId().'.qr', [], [], $mount);
        self::assertResponseIsSuccessful();
        self::assertSame((new ProfileQrCode('https://profiles.example/profiles'))->svg($person), $client->getResponse()->getContent());
    }

    private function assertQrResponse(KernelBrowser $client, string $disposition): void
    {
        self::assertResponseIsSuccessful();
        $headers = $client->getResponse()->headers;
        self::assertSame('image/svg+xml; charset=utf-8', $headers->get('Content-Type'));
        self::assertSame($disposition, $headers->get('Content-Disposition'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertTrue($headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($headers->hasCacheControlDirective('no-store'));
        self::assertNotEmpty($headers->get('ETag'));
        self::assertFalse($headers->has('Last-Modified'));
        $svg = $client->getResponse()->getContent();
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($svg, LIBXML_NONET));
        self::assertSame('svg', $document->documentElement->localName);
        self::assertSame('http://www.w3.org/2000/svg', $document->documentElement->namespaceURI);
        foreach (['script', 'foreignObject', 'image', 'a', 'text'] as $element) self::assertSame(0, $document->getElementsByTagName($element)->length);
        self::assertStringNotContainsString('Private QR fixture', $svg);
        self::assertStringNotContainsString('private@example.org', $svg);
    }

    /** @return array{KernelBrowser, User, Profile, Profile} */
    private function fixture(): array
    {
        $client = self::createClient(['debug' => false], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $owner = (new User())->setEmail('qr-owner@example.org')->setPassword('unused-hash')->setVerified(true);
        $em->persist($owner);
        $profiles = [];
        foreach ([[ProfileType::Person, 'per_qr_person', 'qr-person'], [ProfileType::Organization, 'org_qr_company', 'qr-company']] as [$type, $id, $handle]) {
            $profile = new Profile($id, $type, $handle);
            $draft = (new ProfileDraftFactory())->create($type, $handle, 'Private QR fixture');
            $draft['emails'] = [['id' => 'private', 'label' => 'Private', 'address' => 'private@example.org', 'public' => false]];
            $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
            $profiles[] = $profile;
        }
        $em->flush();
        return [$client, $owner, ...$profiles];
    }
}
