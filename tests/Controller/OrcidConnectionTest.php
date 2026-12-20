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
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OrcidConnectionTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-orcid-routes-');
        if ($path === false) throw new \RuntimeException('Cannot create an isolated database.');
        $this->databasePath = $path;
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example', 'OPENPROFILE_ORCID_CLIENT_ID' => 'test-orcid-client', 'OPENPROFILE_ORCID_CLIENT_SECRET' => 'PRIVATE_ORCID_SECRET'] as $name => $value) {
            $this->previousEnvironment[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv($name.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->previousEnvironment as $name => [$server, $env, $process]) {
            if ($server === null) unset($_SERVER[$name]); else $_SERVER[$name] = $server;
            if ($env === null) unset($_ENV[$name]); else $_ENV[$name] = $env;
            $process === false ? putenv($name) : putenv($name.'='.$process);
        }
        if ($this->databasePath !== null) @unlink($this->databasePath);
    }

    public function testConnectionStartRequiresLoginCsrfOwnedPersonalProfile(): void
    {
        [$client, $owner] = $this->fixture();
        $client->jsonRequest('POST', '/api/profiles/per_orcid_route/verification/orcid/start', []);
        self::assertResponseRedirects('/login');
        $client->loginUser($owner);
        $client->jsonRequest('POST', '/api/profiles/per_orcid_route/verification/orcid/start', []);
        self::assertResponseStatusCodeSame(403);
        $boot = $this->workspace($client);
        $this->start($client, '/api/profiles/per_orcid_foreign/verification', $boot['csrf']['verification']);
        self::assertResponseStatusCodeSame(403);
        $organization = $this->workspace($client, 'org_orcid_route');
        $this->start($client, $organization['api']['verification'], $organization['csrf']['verification']);
        self::assertResponseStatusCodeSame(400);
        $boot = $this->workspace($client);
        $this->start($client, $boot['api']['verification'], $boot['csrf']['verification']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        $client->request('GET', $boot['api']['verification']);
        self::assertTrue(json_decode($client->getResponse()->getContent(), true)['providers']['orcid']['available']);
    }

    #[DataProvider('callbackOutcomes')]
    public function testCallbackStoresOnlyValidIdAndUsesSafeOneUseDiagnostics(string $case, string $redirect): void
    {
        [$client, $owner] = $this->fixture();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        $calls = 0;
        self::getContainer()->set('app.verification.http_client', new MockHttpClient(function (string $method, string $url) use (&$calls, $case): MockResponse {
            ++$calls;
            self::assertSame('POST', $method);
            self::assertSame('https://orcid.org/oauth/token', $url);
            if ($case === 'rejected') return new MockResponse('{"error":"invalid_client","error_description":"PRIVATE_ORCID_RESPONSE"}', ['http_code' => 401]);
            return new MockResponse(json_encode([
                'access_token' => 'PRIVATE_ORCID_TOKEN', 'refresh_token' => 'PRIVATE_ORCID_REFRESH', 'token_type' => 'bearer',
                'scope' => '/authenticate /read-public', 'orcid' => $case === 'malformed' ? '0000-0002-1825-0098' : '0000-0002-1825-0097',
                'name' => 'PRIVATE_ORCID_NAME',
            ]));
        }));
        $log = self::getContainer()->getParameter('kernel.logs_dir').'/verification.log';
        $offset = is_file($log) ? strlen(file_get_contents($log)) : 0;
        $this->start($client, $boot['api']['verification'], $boot['csrf']['verification']);
        self::assertResponseIsSuccessful();
        parse_str(parse_url(json_decode($client->getResponse()->getContent(), true)['authorizationUrl'], PHP_URL_QUERY), $query);
        $callback = '/verification/oauth/orcid/callback?'.http_build_query(['state' => $query['state']] + ($case === 'cancelled' ? ['error' => 'access_denied', 'error_description' => 'PRIVATE_ORCID_CANCEL'] : ['code' => 'PRIVATE_ORCID_CODE']));
        $client->request('GET', $callback);
        self::assertResponseRedirects($redirect);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringNotContainsString('PRIVATE_', $client->getResponse()->getContent());
        $proof = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ProfileVerification::class)->findOneBy(['kind' => 'orcid']);
        if ($case === 'success') {
            self::assertInstanceOf(ProfileVerification::class, $proof);
            self::assertSame('0000-0002-1825-0097', $proof->getSubject());
            self::assertSame(['url' => 'https://orcid.org/0000-0002-1825-0097'], $proof->getDetails());
            self::assertFalse($proof->isPublic());
        } else self::assertNull($proof);
        self::assertSame($case === 'cancelled' ? 0 : 1, $calls);
        $client->request('GET', $callback);
        self::assertResponseRedirects('/verification?verification=expired&provider=orcid');
        self::assertSame($case === 'cancelled' ? 0 : 1, $calls, 'A replay must not contact the provider.');
        $entry = is_file($log) ? substr(file_get_contents($log), $offset) : '';
        foreach (['PRIVATE_', $query['state'], 'error_description'] as $private) self::assertStringNotContainsString($private, $entry);
    }

    public static function callbackOutcomes(): array
    {
        return [
            'connected' => ['success', '/verification?verification=connected&provider=orcid'],
            'cancelled' => ['cancelled', '/verification?verification=cancelled&provider=orcid'],
            'credential diagnostic' => ['rejected', '/verification?verification=failed&provider=orcid&connection_error=token_exchange.invalid_client'],
            'malformed ID' => ['malformed', '/verification?verification=failed&provider=orcid&connection_error=token_exchange.invalid_response'],
        ];
    }

    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2))]);
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('orcid-route-owner@example.org')->setPassword('unused')->setVerified(true);
        $em->persist($owner);
        foreach ([['per_orcid_route', ProfileType::Person, 'orcid-route'], ['org_orcid_route', ProfileType::Organization, 'orcid-organization']] as [$id, $type, $handle]) {
            $profile = new Profile($id, $type, $handle);
            $profile->setDraftData((new ProfileDraftFactory())->create($type, $handle, 'ORCID Test'));
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        }
        $em->persist(new Profile('per_orcid_foreign', ProfileType::Person, 'orcid-foreign'));
        $em->flush();
        return [$client, $owner];
    }

    private function workspace(KernelBrowser $client, string $profile = 'personal'): array
    {
        $client->request('GET', '/verification?profile='.$profile);
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        return json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    private function start(KernelBrowser $client, string $api, string $csrf): void
    {
        $client->request('POST', $api.'/orcid/start', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf], '{}');
    }
}
