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
use App\Service\ProfileStateSanitizer;
use App\Service\VerificationDnsHttps;
use App\Service\VerificationDnsResolver;
use App\Service\VerificationNetworkException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class VerificationDnsFallbackTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-dns-fallback-routes-');
        if ($path === false) throw new \RuntimeException('Cannot create an isolated database.');
        $this->databasePath = $path;
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example', 'OPENPROFILE_DNS_TRANSPORT' => 'auto'] as $name => $value) {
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

    public function testWebsiteCheckUsesHttpsFallbackAndPersistsAPrivateProof(): void
    {
        [$client, $boot] = $this->fixture();
        $requests = [];
        $dns = $this->installFallback(new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url];
            if ($url === VerificationDnsHttps::ENDPOINT) {
                self::assertSame('POST', $method);
                $type = unpack('n', substr($options['body'], -4, 2))[1];
                self::assertContains($type, [1, 28]);
                return self::dnsResponse('website.example.org', $type, $type === 1 ? [[1, inet_pton('8.8.8.8')]] : []);
            }
            self::assertSame(['GET', 'https://website.example.org/'], [$method, $url]);
            self::assertSame('8.8.8.8', $options['resolve']['website.example.org']);
            return new MockResponse('<!doctype html><a href="https://profiles.example/dns-fallback" rel="me">My OpenProfile</a>', ['response_headers' => ['content-type: text/html']]);
        }));

        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'website'], $this->headers($boot));
        self::assertResponseIsSuccessful();
        $id = $this->json($client)['id'];
        self::assertSame([['website.example.org', DNS_A]], $dns->nativeQueries);
        self::assertSame([
            ['POST', VerificationDnsHttps::ENDPOINT],
            ['POST', VerificationDnsHttps::ENDPOINT],
            ['GET', 'https://website.example.org/'],
        ], $requests);
        $this->assertPrivateEvidence($client, $boot, $id, 'website');
        $client->request('GET', '/dns-fallback.json');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('website.example.org', $client->getResponse()->getContent());
        $proof = $this->storedProof($id);
        self::assertSame('https://website.example.org/', $proof->getSubject());
        self::assertSame('verified', $proof->getStoredStatus());
        self::assertNotNull($proof->getVerifiedAt());
        self::assertFalse($proof->isPublic());
    }


    #[DataProvider('failedChecks')]
    public function testFailedHttpsChecksNeverVerifyOrLeakPrivateDetails(string $reference): void
    {
        [$client, $boot] = $this->fixture();
        $calls = 0;
        $dns = $this->installFallback(new MockHttpClient(function (string $method, string $url) use ($reference, &$calls): MockResponse {
            ++$calls;
            self::assertSame(['POST', VerificationDnsHttps::ENDPOINT], [$method, $url]);
            if ($reference === 'dns.https_unavailable') throw new TransportException('PRIVATE_TRANSPORT_DETAILS https://resolver.example.org/?token=PRIVATE_TOKEN');
            // Even a usable public address cannot authorize a malformed packet.
            $message = self::dnsMessage('website.example.org', 1, [[1, inet_pton('8.8.8.8')]]).'PRIVATE_RAW_DNS_REPLY';
            return new MockResponse($message, ['response_headers' => ['content-type: application/dns-message']]);
        }));
        $log = self::getContainer()->getParameter('kernel.logs_dir').'/verification.log';
        $offset = is_file($log) ? strlen(file_get_contents($log)) : 0;
        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'website-private'], $this->headers($boot));
        self::assertResponseStatusCodeSame(502);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSame($reference, $this->json($client)['reference']);
        self::assertSame(1, $calls, 'A failed DNS response must not reach the website or retry unrelated endpoints.');
        self::assertCount(1, $dns->nativeQueries);
        self::assertFileExists($log);
        $entry = substr(file_get_contents($log), $offset);
        self::assertStringContainsString('"operation":"website.check"', $entry);
        self::assertStringContainsString('"reference":"'.$reference.'"', $entry);
        foreach (['PRIVATE_', 'website.example.org'] as $private) {
            self::assertStringNotContainsString($private, $client->getResponse()->getContent());
            self::assertStringNotContainsString($private, $entry);
        }
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json($client)['evidence']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertSame(0, $em->getRepository(ProfileVerification::class)->count([]));
    }

    public static function failedChecks(): array
    {
        return [
            'website HTTPS transport failure' => ['dns.https_unavailable'],
            'website malformed DNS response' => ['dns.https_invalid_response'],
        ];
    }

    private function installFallback(MockHttpClient $http): VerificationDnsResolver
    {
        // Keep the production resolver and HTTPS decoder; only native DNS fails.
        $dns = new class(new VerificationDnsHttps($http), 'auto') extends VerificationDnsResolver {
            public array $nativeQueries = [];
            protected function nativeQuery(string $host, int $type): array
            {
                $this->nativeQueries[] = [$host, $type];
                throw new VerificationNetworkException('dns', 'lookup_failed');
            }
        };
        self::getContainer()->set('app.verification.http_client', $http);
        self::getContainer()->set(VerificationDnsResolver::class, $dns);
        return $dns;
    }

    private function assertPrivateEvidence(KernelBrowser $client, array $boot, string $id, string $kind): void
    {
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        $evidence = $this->json($client)['evidence'];
        self::assertCount(1, $evidence);
        self::assertSame($id, $evidence[0]['id']);
        self::assertSame($kind, $evidence[0]['kind']);
        self::assertSame('verified', $evidence[0]['status']);
        self::assertFalse($evidence[0]['public']);
    }

    private function storedProof(string $id): ProfileVerification
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $proof = $em->find(ProfileVerification::class, $id);
        self::assertInstanceOf(ProfileVerification::class, $proof);
        return $proof;
    }

    /** Independent DNS wire fixture; records contain [wire type, RDATA]. */
    private static function dnsMessage(string $host, int $type, array $records): string
    {
        $name = implode('', array_map(static fn (string $label): string => chr(strlen($label)).$label, explode('.', $host)))."\0";
        $message = pack('nnnnnn', 0, 0x8180, 1, count($records), 0, 0).$name.pack('nn', $type, 1);
        foreach ($records as [$recordType, $data]) $message .= "\xc0\x0c".pack('nnNn', $recordType, 1, 60, strlen($data)).$data;
        return $message;
    }

    private static function dnsResponse(string $host, int $type, array $records): MockResponse
    {
        return new MockResponse(self::dnsMessage($host, $type, $records), ['response_headers' => ['content-type: application/dns-message']]);
    }

    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2))]);
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('dns-fallback-owner@example.org')->setPassword('unused')->setVerified(true);
        $profile = new Profile('per_dns_fallback', ProfileType::Person, 'dns-fallback');
        $draft = (new ProfileDraftFactory())->create(ProfileType::Person, 'dns-fallback', 'DNS Fallback Test');
        $draft['links'] = [
            ['id' => 'website', 'label' => 'Website', 'url' => 'https://website.example.org', 'public' => false],
            ['id' => 'website-private', 'label' => 'Private page', 'url' => 'https://website.example.org/private-path?token=PRIVATE_QUERY', 'public' => false],
            ['id' => 'example', 'label' => 'Example', 'url' => 'https://example.org', 'public' => false],
        ];
        $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
        $em->persist($owner);
        $em->persist($profile);
        $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        $em->flush();
        $client->loginUser($owner);
        $client->request('GET', '/verification');
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        $boot = json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        return [$client, $boot];
    }

    private function headers(array $boot): array { return ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]; }
    private function json(KernelBrowser $client): array { return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR); }
}
