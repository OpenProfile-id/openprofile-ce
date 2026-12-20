<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\ProfileVerification;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileIdGenerator;
use App\Service\ProfileStateSanitizer;
use App\Service\ProfileVerificationManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PublicProfileIdTest extends WebTestCase
{
    private const FORMATS = [
        'json' => 'application/json',
        'jsonld' => 'application/ld+json',
        'md' => 'text/markdown',
        'vcf' => 'text/vcard',
        'jscontact.json' => 'application/jscontact+json',
    ];

    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        }
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-public-id-');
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

    public function testAnonymousIdReadsMatchEveryHandleFormatForPeopleAndOrganizations(): void
    {
        [$client, , $person, $organization] = $this->fixture();
        foreach ([$person, $organization] as $profile) {
            foreach (self::FORMATS as $format => $contentType) {
                $client->request('GET', '/'.$profile->getHandle().'.'.$format);
                self::assertResponseIsSuccessful();
                $handleBody = $client->getResponse()->getContent();
                $client->request('GET', '/id/'.$profile->getPublicId().'.'.$format);
                $this->assertPublicFormat($client, $contentType);
                self::assertSame($handleBody, $client->getResponse()->getContent(), $format);
                self::assertStringNotContainsString('secret-only@example.org', $handleBody, $format);
                self::assertStringNotContainsString('unpublished-only@example.org', $handleBody, $format);
                self::assertStringNotContainsString('Private biography canary', $handleBody, $format);
                self::assertStringNotContainsString('Forged proof canary', $handleBody, $format);
            }
        }

        // Query keys never replace the identity selected by the route.
        $client->request('GET', '/id/'.$person->getPublicId().'.json?publicId='.$organization->getPublicId().'&handle='.$organization->getHandle());
        self::assertResponseIsSuccessful();
        self::assertSame($person->getPublicId(), $this->json($client)['id']);
        self::assertSame('https://profiles.example/'.$person->getHandle(), $this->json($client)['url']);
    }

    public function testConditionalRefreshRevalidatesAllFormatsAndNeverReturns304ForUnavailableProfiles(): void
    {
        [$client, , $person, $organization] = $this->fixture();
        $id = $person->getPublicId();
        $orgId = $organization->getPublicId();
        $handle = $person->getHandle();
        $paths = [];
        foreach (array_keys(self::FORMATS) as $format) {
            $paths[] = '/'.$handle.'.'.$format;
            $paths[] = '/id/'.$id.'.'.$format;
            $paths[] = '/id/'.$orgId.'.'.$format;
        }
        $tags = [];
        foreach ($paths as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            $tag = $tags[$path] = $client->getResponse()->headers->get('ETag');
            self::assertNotEmpty($tag);
            $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tag]);
            self::assertResponseStatusCodeSame(304);
            self::assertSame('', $client->getResponse()->getContent());
            self::assertResponseHeaderSame('ETag', $tag);
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-cache'));
            self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $client->request('HEAD', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tag]);
            self::assertResponseStatusCodeSame(304);
            $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => '"unrelated"', 'HTTP_IF_MODIFIED_SINCE' => 'Sat, 01 Jan 2000 00:00:00 GMT']);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('ETag', $tag);
        }

        $path = '/id/'.$id.'.json';
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        $draft = $profile->getDraftData();
        $draft['jobTitle'] = 'PRIVATE_DRAFT_CHANGE';
        $profile->setDraftData($draft);
        $em->flush();
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tags[$path]]);
        self::assertResponseStatusCodeSame(304);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        $publication = $profile->getPublishedData();
        $publication['jobTitle'] = 'New published job';
        $profile->setPublishedData($publication);
        $em->flush();
        $client->request('GET', $path, [], [], ['HTTP_IF_NONE_MATCH' => $tags[$path]]);
        self::assertResponseIsSuccessful();
        self::assertSame('New published job', $this->json($client)['jobTitle']);
        self::assertNotSame($tags[$path], $client->getResponse()->headers->get('ETag'));
        $tags[$path] = $client->getResponse()->headers->get('ETag');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => $id])->setPublishedData(null);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => $orgId])->softDelete();
        $em->flush();
        foreach ($tags as $url => $tag) {
            foreach ([$tag, '*'] as $condition) {
                $client->request('GET', $url, [], [], ['HTTP_IF_NONE_MATCH' => $condition]);
                self::assertResponseStatusCodeSame(404);
                self::assertFalse($client->getResponse()->headers->has('ETag'));
                self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            }
        }
    }

    public function testTheSameIdUrlSurvivesARealRenameAndOnlyShowsExplicitPublications(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $id = $person->getPublicId();
        $originalHandle = $person->getHandle();
        $client->loginUser($owner);
        $client->request('GET', '/editor?profile=personal');
        self::assertResponseIsSuccessful();
        $boot = $this->bootstrap($client);
        $draft = $boot['states']['personal']['draft'];
        $draft['handle'] = 'id-renamed-person';
        $draft['jobTitle'] = 'Lead Product Designer';
        $draft['emails'][0]['address'] = 'updated-public@example.org';
        $draft['phones'][0]['number'] = '+49 30 555 0299';
        $this->save($client, $boot, $draft, 'preserve');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/id/'.$id.'.json');
        $this->assertPublicFormat($client, 'application/json');
        $beforePublication = $this->json($client);
        self::assertSame($id, $beforePublication['id']);
        self::assertSame('id-renamed-person', $beforePublication['handle']);
        self::assertSame('https://profiles.example/id-renamed-person', $beforePublication['url']);
        self::assertSame('Product Designer', $beforePublication['jobTitle']);
        self::assertSame('person-public@example.org', $beforePublication['emails'][0]['address']);
        self::assertStringNotContainsString('updated-public@example.org', $client->getResponse()->getContent());
        $client->request('GET', '/'.$originalHandle.'.json');
        self::assertResponseRedirects('/id-renamed-person.json', 301);

        $this->save($client, $boot, $draft, 'publish');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/id/'.$id.'.json');
        $this->assertPublicFormat($client, 'application/json');
        $afterPublication = $this->json($client);
        self::assertSame($id, $afterPublication['id']);
        self::assertSame('Lead Product Designer', $afterPublication['jobTitle']);
        self::assertSame('updated-public@example.org', $afterPublication['emails'][0]['address']);
        self::assertSame('+49 30 555 0299', $afterPublication['phones'][0]['number']);
        self::assertStringNotContainsString('secret-only@example.org', $client->getResponse()->getContent());
        foreach (self::FORMATS as $format => $contentType) {
            $client->request('GET', '/id/'.$id.'.'.$format);
            $this->assertPublicFormat($client, $contentType);
            $body = $client->getResponse()->getContent();
            $client->request('GET', '/id-renamed-person.'.$format);
            self::assertResponseIsSuccessful();
            self::assertSame($body, $client->getResponse()->getContent(), $format);
        }

        $this->save($client, $boot, $draft, 'unpublish');
        self::assertResponseIsSuccessful();
        foreach (array_keys(self::FORMATS) as $format) {
            $client->request('GET', '/id/'.$id.'.'.$format);
            self::assertResponseStatusCodeSame(404);
            self::assertFalse($client->getResponse()->headers->has('Location'), 'Even the signed-in owner cannot read an unpublished profile through a public ID URL.');
        }
    }

    public function testUnavailableAndMalformedIdsStayPrivateAndLegacyIdsRemainReadable(): void
    {
        [$client, $owner, $person, $organization] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $person->setPublishedData(null);
        // A deleted row must remain unavailable even if a historical snapshot
        // was retained: testing only softDelete's cleared data would miss this.
        $historicalPublication = $organization->getPublishedData();
        $organization->softDelete()->setPublishedData($historicalPublication);
        $legacy = new Profile('per_demo_7b4132e8', ProfileType::Person, 'legacy-id-person');
        $draft = (new ProfileDraftFactory())->create(ProfileType::Person, $legacy->getHandle(), 'Legacy Example');
        $legacy->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($legacy, $draft));
        $em->persist($legacy);
        $em->flush();

        foreach ([$person->getPublicId(), $organization->getPublicId(), 'per_missing_profile'] as $id) {
            $client->request('GET', '/id/'.$id);
            self::assertResponseStatusCodeSame(404);
            self::assertFalse($client->getResponse()->headers->has('Location'));
            foreach (array_keys(self::FORMATS) as $format) {
                $client->request('GET', '/id/'.$id.'.'.$format);
                self::assertResponseStatusCodeSame(404);
                self::assertFalse($client->getResponse()->headers->has('Location'));
                self::assertStringNotContainsString('secret-only@example.org', $client->getResponse()->getContent());
            }
        }
        $client->loginUser($owner);
        foreach ([$person->getPublicId(), $organization->getPublicId()] as $id) {
            $client->request('GET', '/id/'.$id.'.json');
            self::assertResponseStatusCodeSame(404);
        }
        foreach (['per_', 'user_example', strtoupper($legacy->getPublicId()), 'per_'.str_repeat('a', 37), $legacy->getPublicId().'-extra'] as $id) {
            $client->request('GET', '/id/'.$id.'.json');
            self::assertResponseStatusCodeSame(404);
        }
        // Wallet QR codes and shared cards use the bare ID as a stable public link.
        $client->request('GET', '/id/'.$legacy->getPublicId());
        self::assertResponseRedirects('/legacy-id-person', 302);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        foreach (['.xml', '.asc'] as $suffix) {
            $client->request('GET', '/id/'.$legacy->getPublicId().$suffix);
            self::assertResponseStatusCodeSame(404);
        }
        $client->request('GET', '/id/'.$legacy->getPublicId().'.json');
        $this->assertPublicFormat($client, 'application/json');
        self::assertSame($legacy->getPublicId(), $this->json($client)['id']);
    }

    public function testIdReadsUseLiveProofVisibilityRevocationAndExpiryWithoutRepublishing(): void
    {
        [$client, , $person] = $this->fixture();
        $id = $person->getPublicId();
        $publication = $person->getPublishedData();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $proof = $manager->upsertVerified($person, 'github', '123456', ['login' => 'octocat', 'url' => 'https://github.com/octocat', 'accessToken' => 'PROVIDER_SECRET'], new \DateTimeImmutable('+1 day'));
        $proofId = $proof->getId();
        $client->request('GET', '/id/'.$id.'.json');
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('proofs', $this->json($client));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(ProfileVerificationManager::class)->setVisibility($em->find(ProfileVerification::class, $proofId), true);
        $proofTags = [];
        foreach (self::FORMATS as $format => $contentType) {
            $client->request('GET', '/id/'.$id.'.'.$format);
            $this->assertPublicFormat($client, $contentType);
            self::assertStringContainsString('GitHub', $client->getResponse()->getContent(), $format);
            $proofTags[$format] = $client->getResponse()->headers->get('ETag');
            self::assertStringNotContainsString('PROVIDER_SECRET', $client->getResponse()->getContent(), $format);
            self::assertStringNotContainsString('Forged proof canary', $client->getResponse()->getContent(), $format);
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(ProfileVerificationManager::class)->revoke($em->find(ProfileVerification::class, $proofId));
        foreach (self::FORMATS as $format => $contentType) {
            $client->request('GET', '/id/'.$id.'.'.$format, [], [], ['HTTP_IF_NONE_MATCH' => $proofTags[$format], 'HTTP_IF_MODIFIED_SINCE' => 'Tue, 01 Jan 2030 00:00:00 GMT']);
            $this->assertPublicFormat($client, $contentType);
            self::assertStringNotContainsString('GitHub', $client->getResponse()->getContent(), $format);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $proof = $manager->upsertVerified($profile, 'github', '123456', ['login' => 'octocat', 'url' => 'https://github.com/octocat'], new \DateTimeImmutable('+1 day'));
        $proofId = $proof->getId();
        $manager->setVisibility($proof, true);
        $client->request('GET', '/id/'.$id.'.json');
        self::assertCount(1, $this->json($client)['proofs']);
        $expiryTags = [];
        foreach (array_keys(self::FORMATS) as $format) {
            $client->request('GET', '/id/'.$id.'.'.$format);
            $expiryTags[$format] = $client->getResponse()->headers->get('ETag');
        }
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE profile_verification SET expires_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $proofId]);
        foreach (self::FORMATS as $format => $contentType) {
            $client->request('GET', '/id/'.$id.'.'.$format, [], [], ['HTTP_IF_NONE_MATCH' => $expiryTags[$format]]);
            $this->assertPublicFormat($client, $contentType);
            self::assertStringNotContainsString('GitHub', $client->getResponse()->getContent(), $format);
        }
        self::assertSame($publication, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Profile::class)->findOneBy(['publicId' => $id])->getPublishedData());
    }

    public function testIdRoutesSupportHeadButCannotWriteOrUnlockTheWorkspaceApi(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $id = $person->getPublicId();
        $draft = $person->getDraftData();
        $publication = $person->getPublishedData();
        foreach (self::FORMATS as $format => $contentType) {
            $client->request('HEAD', '/id/'.$id.'.'.$format);
            $this->assertPublicFormat($client, $contentType);
            self::assertSame('', $client->getResponse()->getContent());
        }
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $client->jsonRequest($method, '/id/'.$id.'.json', ['publicationAction' => 'unpublish']);
            self::assertResponseStatusCodeSame(405);
        }
        $client->jsonRequest('PUT', '/api/profiles/'.$id.'/state', ['publicationAction' => 'unpublish']);
        self::assertResponseRedirects('https://profiles.example/login');
        $client->jsonRequest('DELETE', '/api/profiles/'.$id);
        self::assertResponseRedirects('https://profiles.example/login');
        $client->loginUser($owner);
        $client->jsonRequest('PUT', '/id/'.$id.'.json', ['publicationAction' => 'unpublish']);
        self::assertResponseStatusCodeSame(405);
        $client->jsonRequest('PUT', '/api/profiles/'.$id.'/state', ['publicationAction' => 'unpublish']);
        self::assertResponseStatusCodeSame(403, 'The authenticated write API still requires its CSRF token.');
        $stored = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        self::assertSame($draft, $stored->getDraftData());
        self::assertSame($publication, $stored->getPublishedData());
        self::assertFalse($stored->isDeleted());
    }

    public function testWorkspaceShowsTheSelectedProfilesPersistedId(): void
    {
        [$client, $owner, $person, $organization] = $this->fixture('preview.example');
        $client->loginUser($owner);
        foreach ([['personal', $person], [$organization->getPublicId(), $organization]] as [$selection, $profile]) {
            $client->request('GET', '/profile-id?profile='.$selection);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('[data-profile-id]', $profile->getPublicId());
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => $person->getPublicId()])->setPublishedData(null);
        $em->flush();
        $client->request('GET', '/profile-id?profile=personal');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-profile-id]', $person->getPublicId());
        $client->request('GET', '/id/'.$person->getPublicId().'.json');
        self::assertResponseStatusCodeSame(404);
    }

    public function testWorkspaceAndIdRoutesSupportAMountedInstallationPath(): void
    {
        $_SERVER['APP_BASE_URL'] = $_ENV['APP_BASE_URL'] = 'https://profiles.example/profiles';
        putenv('APP_BASE_URL=https://profiles.example/profiles');
        [$client, $owner, $person, $organization] = $this->fixture('preview.example');
        $client->loginUser($owner);
        $mount = [
            'SCRIPT_NAME' => '/profiles/index.php',
            'PHP_SELF' => '/profiles/index.php',
            'SCRIPT_FILENAME' => '/var/www/public/index.php',
        ];
        foreach ([['personal', $person], [$organization->getPublicId(), $organization]] as [$selection, $profile]) {
            $client->request('GET', '/profiles/profile-id?profile='.$selection, [], [], $mount);
            self::assertResponseIsSuccessful();
            self::assertSame('/profiles', $client->getRequest()->getBaseUrl());
            self::assertSelectorTextSame('[data-profile-id]', $profile->getPublicId());
        }
        $client->request('GET', '/profiles/id/'.$organization->getPublicId().'.json', [], [], $mount);
        self::assertResponseIsSuccessful();
        self::assertSame($organization->getPublicId(), $this->json($client)['id']);
        self::assertSame('https://profiles.example/profiles/'.$organization->getHandle(), $this->json($client)['url']);
    }

    /** @return array{KernelBrowser, User, Profile, Profile} */
    private function fixture(string $host = 'profiles.example'): array
    {
        // Privacy checks use production-style errors, not debug pages embedding test source.
        $client = self::createClient(['debug' => false], ['HTTP_HOST' => $host, 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2))]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        // Write-path coverage must not share persistent limiter keys with another test.
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('secret-account@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $em->persist($owner);
        $profiles = [];
        foreach ([[ProfileType::Person, 'id-person', 'ID Person', 'person-public@example.org'], [ProfileType::Organization, 'id-company', 'ID Company', 'company-public@example.org']] as [$type, $handle, $name, $email]) {
            $profile = new Profile((new ProfileIdGenerator())->generate($type), $type, $handle);
            $draft = (new ProfileDraftFactory())->create($type, $handle, $name);
            $draft['jobTitle'] = 'Product Designer';
            $draft['visibility']['jobTitle'] = true;
            $draft['bio'] = 'Private biography canary';
            $draft['visibility']['bio'] = false;
            $draft['emails'] = [
                ['id' => 'public-email', 'label' => 'Work', 'address' => $email, 'public' => true],
                ['id' => 'private-email', 'label' => 'Home', 'address' => 'secret-only@example.org', 'public' => false],
            ];
            $draft['phones'] = [['id' => 'public-phone', 'label' => 'Work', 'number' => '+49 30 555 0199', 'public' => true]];
            $publication = self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft);
            $publication['proofs'] = [['kind' => 'github', 'subject' => 'Forged proof canary']];
            $profile->setPublishedData($publication);
            $draft['jobTitle'] = 'Unpublished job canary';
            $draft['emails'][0]['address'] = 'unpublished-only@example.org';
            $profile->setDraftData($draft);
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
            $profiles[] = $profile;
        }
        $em->flush();
        return [$client, $owner, ...$profiles];
    }

    private function assertPublicFormat(KernelBrowser $client, string $contentType): void
    {
        self::assertResponseStatusCodeSame(200);
        $headers = $client->getResponse()->headers;
        self::assertStringStartsWith($contentType, $headers->get('Content-Type', ''));
        self::assertFalse($headers->has('Location'));
        self::assertTrue($headers->hasCacheControlDirective('private'));
        self::assertTrue($headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($headers->hasCacheControlDirective('no-store'));
        self::assertMatchesRegularExpression('~^W/"[a-f0-9]{64}"$~', (string) $headers->get('ETag'));
        self::assertFalse($headers->has('Last-Modified'));
        self::assertFalse($headers->has('Access-Control-Allow-Origin'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
    }

    private function save(KernelBrowser $client, array $boot, array $draft, string $action): void
    {
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => $action], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
    }

    private function json(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function bootstrap(KernelBrowser $client): array
    {
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        return json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
