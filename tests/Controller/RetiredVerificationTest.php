<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Entity\WorldIdVerification;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** World ID must remain disabled while PGP stays usable. */
final class RetiredVerificationTest extends WebTestCase
{
    private const CLAIM = 'RETIRED_VERIFICATION_CANARY';
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-retired-verification-');
        if ($path === false) throw new \RuntimeException('Could not create the isolated test database.');
        $this->databasePath = $path;
        // An environment variable alone cannot enable a provider.
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example', 'WORLD_ID_ENABLED' => '1'] as $key => $value) {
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

    public function testVerificationPageKeepsPgpAndRetiredEndpointsAreAbsent(): void
    {
        [$client, $owner, $profile] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/verification');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#pgp-form');
        self::assertSelectorCount(0, '#world-id-start, #world-id-dialog, .public-human-badge, [data-verification-tab="world-id"]');
        $html = $client->getResponse()->getContent();
        foreach (['World ID', 'world-id.js', 'idkit', 'qrcode', 'bridge.worldcoin.org', self::CLAIM] as $retired) {
            self::assertStringNotContainsString($retired, $html);
        }
        $boot = $this->bootstrap($html);
        self::assertArrayNotHasKey('worldId', $boot);
        self::assertTrue($boot['account']['verified'], 'Email verification is independent of the retired provider.');
        self::assertSame(self::pgp()['fingerprint'], $boot['personal']['published']['payload']['pgp']['fingerprint']);
        $routes = self::getContainer()->get('router')->getRouteCollection();
        foreach (['request', 'verify', 'visibility'] as $action) {
            self::assertNull($routes->get('api_world_id_'.$action));
            $client->jsonRequest('POST', '/api/profiles/'.$profile->getPublicId().'/world-id/'.$action, ['proof' => self::CLAIM]);
            self::assertResponseStatusCodeSame(404);
            self::assertStringNotContainsString('bridge.worldcoin.org', (string) $client->getResponse()->headers->get('Content-Security-Policy'));
        }
    }

    public function testLegacyClaimsDisappearFromEveryRepresentationAndPreservedAcknowledgements(): void
    {
        [$client, $owner, $profile] = $this->fixture();
        $original = $profile->getPublishedData();
        $publishedAt = $profile->getPublishedAt()->format(DATE_ATOM);
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json', '.asc', '/career', '/wallet', '/projects', '/publications', '/imprint'] as $suffix) {
            $client->request('GET', '/retired-verification'.$suffix);
            self::assertResponseIsSuccessful();
            $body = $client->getResponse()->getContent();
            foreach ([self::CLAIM, 'World ID', 'worldId', 'world_id', 'verifiedHuman', 'public-human-badge'] as $retired) {
                self::assertStringNotContainsString($retired, $body, $suffix);
            }
        }

        $client->loginUser($owner);
        $client->request('GET', '/editor');
        self::assertResponseIsSuccessful();
        $boot = $this->bootstrap($client->getResponse()->getContent());
        $state = $boot['states'][$boot['currentRef']];
        $this->assertNoClaims($state['published']['payload']);
        self::assertSame($state['published'], $boot['personal']['published']);

        $draft = $state['draft'];
        $draft['firstName'] = 'PRIVATE_PENDING_NAME';
        $draft['visibility']['firstName'] = false;
        foreach (self::claims() as $key => $value) $draft[$key] = $value;
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'preserve'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $ack = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNoClaims($ack['draft']);
        $this->assertNoClaims($ack['published']['payload']);
        self::assertSame('Public Profile', $ack['published']['payload']['displayName']);
        self::assertStringNotContainsString('PRIVATE_PENDING_NAME', json_encode($ack['published'], JSON_THROW_ON_ERROR));
        self::assertSame($publishedAt, $ack['published']['at']);
        self::assertSame(self::pgp()['fingerprint'], $ack['published']['payload']['pgp']['fingerprint']);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $stored = $em->getRepository(Profile::class)->findOneBy(['publicId' => $profile->getPublicId()]);
        self::assertSame($original, $stored->getPublishedData(), 'Reading a safe copy must not republish or rewrite stored history.');
        self::assertSame($publishedAt, $stored->getPublishedAt()->format(DATE_ATOM));
        self::assertSame(1, $em->getRepository(WorldIdVerification::class)->count([]));
        self::assertSame([], (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()), 'Historical storage remains mapped without a destructive migration.');
    }

    public function testPublishingPgpStillWorksAndCannotRestoreVerificationClaims(): void
    {
        [$client, $owner] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/verification');
        self::assertResponseIsSuccessful();
        $boot = $this->bootstrap($client->getResponse()->getContent());
        $draft = $boot['personal']['draft'];
        $draft['pgp'] = self::pgp();
        foreach (self::claims() as $key => $value) $draft[$key] = $value;
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'published' => self::claims(), 'publicationAction' => 'publish'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $ack = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNoClaims($ack['draft']);
        $this->assertNoClaims($ack['published']['payload']);
        self::assertSame(self::pgp()['fingerprint'], $ack['published']['payload']['pgp']['fingerprint']);
        $client->getCookieJar()->clear();
        $client->request('GET', '/retired-verification.asc');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pgp-keys; charset=utf-8');
        self::assertSame(self::pgp()['armored'], $client->getResponse()->getContent());
        $client->request('GET', '/retired-verification.json');
        self::assertResponseIsSuccessful();
        $payload = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNoClaims($payload);
        self::assertSame(self::pgp()['fingerprint'], $payload['pgp']['fingerprint']);
    }

    /** @return array{KernelBrowser, User, Profile} */
    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (:name, :seq)', ['name' => 'app_user', 'seq' => random_int(1_000_000, 900_000_000)]);
        $owner = (new User())->setEmail('retired-check@example.org')->setPassword('test-only')->setVerified(true);
        $profile = new Profile('per_retired_verification', ProfileType::Person, 'retired-verification');
        $draft = self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person, $profile->getHandle(), 'Public Profile');
        $draft['pgp'] = self::pgp();
        $draft['legalNotice'] = ['enabled' => true, 'text' => 'Public legal notice'];
        $draft['extensions']['career']['enabled'] = true;
        $draft['extensions']['wallet']['enabled'] = true;
        $draft['extensions']['projects'] = ['enabled' => true, 'items' => [['title' => 'Public project', 'public' => true]]];
        $draft['extensions']['publications'] = ['enabled' => true, 'items' => [['title' => 'Public publication', 'public' => true]]];
        $profile->setDraftData($draft);
        $payload = self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft);
        $profile->setPublishedData($payload + self::claims());
        $legacy = new WorldIdVerification($owner, $profile, 'app_'.str_repeat('a', 32), 'rp_'.str_repeat('b', 16), 'legacy-action', 'production', str_repeat('c', 64));
        $legacy->setShowPublicBadge(true);
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner), $legacy] as $entity) $em->persist($entity);
        $em->flush();
        return [$client, $owner, $profile];
    }

    private function assertNoClaims(array $payload): void
    {
        foreach (array_keys(self::claims()) as $key) self::assertArrayNotHasKey($key, $payload);
        self::assertStringNotContainsString(self::CLAIM, json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function bootstrap(string $html): array
    {
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $html, $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        return json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function claims(): array
    {
        return ['verification' => ['worldId' => ['provider' => self::CLAIM]], 'worldId' => ['proof' => self::CLAIM], 'world_id' => self::CLAIM, 'verified' => true, 'verifiedHuman' => true];
    }

    private static function pgp(): array
    {
        // A structurally valid synthetic public packet, never used for signing.
        $body = chr(4).pack('N', 1700000000).chr(1).pack('n', 256).chr(128).str_repeat(chr(1), 31).pack('n', 17)."\x01\x00\x01";
        $packet = chr(0xc6).chr(strlen($body)).$body;
        return ['armored' => "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\n".base64_encode($packet)."\n-----END PGP PUBLIC KEY BLOCK-----\n", 'fingerprint' => strtoupper(sha1(chr(0x99).pack('n', strlen($body)).$body)), 'version' => 4, 'algorithm' => 'RSA', 'public' => true];
    }
}
