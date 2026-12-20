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
use App\Service\VerificationDnsResolver;
use App\Service\VerificationNetworkException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class VerificationProtocolTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-protocol-routes-');
        if ($path === false) throw new \RuntimeException('Cannot create an isolated database.');
        $this->databasePath = $path;
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example', 'OPENPROFILE_GITHUB_CLIENT_ID' => 'test-github-client', 'OPENPROFILE_GITHUB_CLIENT_SECRET' => 'PRIVATE_TEST_SECRET', 'OPENPROFILE_LINKEDIN_CLIENT_ID' => 'test-linkedin-client', 'OPENPROFILE_LINKEDIN_CLIENT_SECRET' => 'PRIVATE_LINKEDIN_SECRET'] as $name => $value) {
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

    public function testProtocolMutationsRequireLoginAccessAndCsrf(): void
    {
        [$client, $owner] = $this->fixture();
        $client->jsonRequest('POST', '/api/profiles/per_protocol_route/verification/website/check', ['linkId' => 'example']);
        self::assertResponseRedirects('/login');
        $client->loginUser($owner);
        $client->jsonRequest('POST', '/api/profiles/per_protocol_route/verification/website/check', ['linkId' => 'example']);
        self::assertResponseStatusCodeSame(403);
        $boot = $this->workspace($client);
        $client->jsonRequest('POST', '/api/profiles/per_protocol_foreign/verification/website/check', ['linkId' => 'example'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', '/api/profiles/per_protocol_route/verification/website/check', ['url' => 'http://127.0.0.1/admin'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]);
        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
    }

    public function testRetiredDomainEndpointsCannotReadOrConsumeExistingChallenges(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_protocol_route']);
        $challenge = new ProfileVerification($profile, 'domain', 'example.org');
        $details = ['recordName' => '_openprofile.example.org', 'recordValue' => 'PRIVATE_DOMAIN_TOKEN'];
        $challenge->pending($details, new \DateTimeImmutable('+1 hour'));
        $em->persist($challenge);
        $em->flush();
        self::getContainer()->set('app.verification.http_client', new MockHttpClient(static function (): never { throw new \LogicException('Retired domain endpoints cannot perform network requests.'); }));
        foreach (['start' => ['domain' => 'example.org'], 'check' => ['id' => $challenge->getId()]] as $operation => $body) {
            $client->jsonRequest('POST', $boot['api']['verification'].'/domain/'.$operation, $body, ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]);
            self::assertResponseStatusCodeSame(404);
            self::assertStringNotContainsString('PRIVATE_DOMAIN_TOKEN', $client->getResponse()->getContent());
        }
        $em->clear();
        $stored = $em->find(ProfileVerification::class, $challenge->getId());
        self::assertSame('pending', $stored->getStoredStatus());
        self::assertSame($details, $stored->getDetails());
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode($client->getResponse()->getContent(), true)['evidence']);
    }

    public function testDnsCheckFailuresHaveSafeSpecificDiagnostics(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        self::getContainer()->set(VerificationDnsResolver::class, new class extends VerificationDnsResolver {
            public function addresses(string $host): array { throw new VerificationNetworkException('dns', 'lookup_failed'); }
        });
        $log = self::getContainer()->getParameter('kernel.logs_dir').'/verification.log';
        $offset = is_file($log) ? strlen(file_get_contents($log)) : 0;
        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'website-private'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]);
        self::assertResponseStatusCodeSame(502);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertSame('dns.lookup_failed', $result['reference']);
        self::assertStringContainsString('DNS records', $result['error']);
        self::assertStringNotContainsString('PRIVATE_', $client->getResponse()->getContent());
        self::assertFileExists($log);
        $entry = substr(file_get_contents($log), $offset);
        self::assertStringContainsString('"operation":"website.check"', $entry);
        self::assertStringContainsString('"reference":"dns.lookup_failed"', $entry);
        foreach (['PRIVATE_', 'website.example.org'] as $private) self::assertStringNotContainsString($private, $entry);
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode($client->getResponse()->getContent(), true)['evidence']);
    }


    public function testWebsiteTransportFailureIsDistinctFromMissingProofAndNeverLeaksException(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        self::getContainer()->set(VerificationDnsResolver::class, new class extends VerificationDnsResolver {
            public function addresses(string $host): array { return ['8.8.8.8']; }
        });
        self::getContainer()->set('app.verification.http_client', new MockHttpClient(static function (): never {
            throw new TransportException('PRIVATE_TRANSPORT_DETAILS https://website.example.org/?token=PRIVATE_TOKEN');
        }));
        $log = self::getContainer()->getParameter('kernel.logs_dir').'/verification.log';
        $offset = is_file($log) ? strlen(file_get_contents($log)) : 0;
        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'website'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]);
        self::assertResponseStatusCodeSame(502);
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertSame('website.request_failed', $result['reference']);
        self::assertStringContainsString('HTTPS', $result['error']);
        self::assertStringNotContainsString('PRIVATE_', $client->getResponse()->getContent());
        $entry = substr(file_get_contents($log), $offset);
        self::assertStringContainsString('website.request_failed', $entry);
        self::assertStringNotContainsString('PRIVATE_', $entry);
    }

    public function testWebsiteEvidenceCanBeCheckedAndPersistedPrivately(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        $dns = new class extends VerificationDnsResolver {
            public function addresses(string $host): array { return ['8.8.8.8']; }
        };
        self::getContainer()->set(VerificationDnsResolver::class, $dns);
        self::getContainer()->set('app.verification.http_client', new MockHttpClient([
            new MockResponse('<!doctype html><p>No backlink yet.</p>', ['response_headers' => ['content-type: text/html']]),
            new MockResponse('<!doctype html><a href="https://profiles.example/protocol-route" rel="me">My OpenProfile</a>', ['response_headers' => ['content-type: text/html']]),
        ]));
        $headers = ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']];
        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'website'], $headers);
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('No matching rel=', json_decode($client->getResponse()->getContent(), true)['error']);
        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'website'], $headers);
        self::assertResponseIsSuccessful();
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        $evidence = json_decode($client->getResponse()->getContent(), true)['evidence'];
        self::assertCount(1, $evidence);
        foreach ($evidence as $proof) {
            self::assertSame('verified', $proof['status']);
            self::assertFalse($proof['public']);
        }
    }

    public function testUnexpectedServerFailureIsNotReportedAsAnExternalNetworkError(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        self::getContainer()->set(VerificationDnsResolver::class, new class extends VerificationDnsResolver {
            public function domain(string $input): string { throw new \RuntimeException('PRIVATE_RUNTIME_DETAILS'); }
        });
        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'example'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]);
        self::assertResponseStatusCodeSame(500);
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertSame('website.check_failed', $result['reference']);
        self::assertStringNotContainsString('external service', $result['error']);
        self::assertStringNotContainsString('PRIVATE_', $client->getResponse()->getContent());
    }

    public function testSavedWebsiteListIsPrivateProfileSpecificAndNeedsNoNetwork(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $person = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_protocol_route']);
        $organization = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'org_protocol_route']);
        $draft = $person->getDraftData();
        $draft['links'] = [
            ['id' => 'private', 'label' => 'Private saved website', 'url' => 'https://private.example.org/about', 'public' => false],
            ['id' => 'public', 'label' => 'Public saved website', 'url' => 'https://saved.example.org', 'public' => true],
            ['id' => 'http', 'label' => 'Old address', 'url' => 'http://old.example.org', 'public' => true],
            ['id' => 'fragment', 'label' => 'Fragment', 'url' => 'https://saved.example.org/#section', 'public' => true],
            ['id' => 'self', 'label' => 'Self', 'url' => 'https://profiles.example/protocol-route', 'public' => true],
        ];
        $person->setDraftData($draft);
        $organization->setDraftData(['links' => [['id' => 'org-only', 'label' => 'Organization only', 'url' => 'https://organization.example.org', 'public' => false]]]);
        $exact = new ProfileVerification($person, 'website', 'https://saved.example.org/');
        $exact->verify(['url' => 'https://saved.example.org/', 'profileUrl' => 'https://profiles.example/protocol-route'], new \DateTimeImmutable('+30 days'), null);
        $otherPage = new ProfileVerification($person, 'website', 'https://saved.example.org/about');
        $otherPage->verify(['url' => 'https://saved.example.org/about', 'profileUrl' => 'https://profiles.example/protocol-route'], new \DateTimeImmutable('+30 days'), null);
        $em->persist($exact);$em->persist($otherPage);$em->flush();
        self::getContainer()->set('app.verification.http_client', new MockHttpClient(static function (): never { throw new \LogicException('Listing saved links cannot make network requests.'); }));
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $state = json_decode($client->getResponse()->getContent(), true);
        self::assertSame(['private', 'public', 'http', 'fragment', 'self'], array_column($state['websites'], 'id'));
        self::assertFalse($state['websites'][0]['public']);
        self::assertSame([true, true, false, false, false], array_column($state['websites'], 'checkable'));
        self::assertSame([$exact->getId()], $state['websites'][1]['evidenceIds']);
        self::assertSame([], $state['websites'][3]['evidenceIds']);
        self::assertStringNotContainsString('organization.example.org', $client->getResponse()->getContent());
        $client->request('GET', '/api/profiles/org_protocol_route/verification');
        self::assertResponseIsSuccessful();
        self::assertSame(['org-only'], array_column(json_decode($client->getResponse()->getContent(), true)['websites'], 'id'));
        self::assertStringNotContainsString('private.example.org', $client->getResponse()->getContent());
        $client->request('GET', '/protocol-route.json');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('private.example.org', $client->getResponse()->getContent());
        self::assertStringNotContainsString('saved.example.org', $client->getResponse()->getContent(), 'Saving or listing a link never publishes it.');
    }

    public function testWebsiteEndpointRejectsArbitraryUrlsForeignIdsAndAmbiguousRows(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();$client->loginUser($owner);
        $boot = $this->workspace($client);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_protocol_route']);
        $organization = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'org_protocol_route']);
        $organization->setDraftData(['links' => [['id' => 'org-only', 'label' => 'Organization', 'url' => 'https://organization.example.org', 'public' => false]]]);
        $em->flush();
        self::getContainer()->set('app.verification.http_client', new MockHttpClient(static function (): never { throw new \LogicException('Rejected link selection cannot make HTTP requests.'); }));
        $headers = ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']];
        foreach ([['url' => 'https://arbitrary.example.org'], ['linkId' => 'website', 'url' => 'https://arbitrary.example.org'], ['linkId' => 'org-only'], ['linkId' => 'removed'], ['linkId' => []]] as $body) {
            $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', $body, $headers);
            self::assertResponseStatusCodeSame(400);
        }
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_protocol_route']);
        $draft = $profile->getDraftData();
        $draft['links'] = [
            ['id' => 'duplicate', 'label' => 'First', 'url' => 'https://first.example.org'],
            ['id' => 'duplicate', 'label' => 'Second', 'url' => 'https://second.example.org'],
            ['id' => 'http', 'label' => 'HTTP', 'url' => 'http://old.example.org'],
            ['id' => 'fragment', 'label' => 'Fragment', 'url' => 'https://saved.example.org/#section'],
            ['label' => 'No ID', 'url' => 'https://saved.example.org/'],
        ];
        $profile->setDraftData($draft);$em->flush();
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        $links = json_decode($client->getResponse()->getContent(), true)['websites'];
        self::assertSame([false, false, false, false, false], array_column($links, 'checkable'));
        self::assertSame('', $links[4]['id']);
        foreach (['duplicate', 'http', 'fragment'] as $linkId) {
            $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => $linkId], $headers);
            self::assertResponseStatusCodeSame(400);
        }
        self::assertSame(0, $em->getRepository(ProfileVerification::class)->count([]));
    }

    public function testWebsiteCheckResolvesTheCurrentSavedUrlAndRejectsRemovedRows(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();$client->loginUser($owner);
        $boot = $this->workspace($client);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_protocol_route']);
        $draft = $profile->getDraftData();
        self::getContainer()->set(VerificationDnsResolver::class, new class extends VerificationDnsResolver {
            public function addresses(string $host): array { return ['8.8.8.8']; }
        });
        $calls = 0;
        self::getContainer()->set('app.verification.http_client', new MockHttpClient(static function (string $method, string $url) use (&$calls): MockResponse {
            ++$calls;self::assertSame('https://new.example.org/about', $url);
            return new MockResponse('<a href="https://profiles.example/protocol-route" rel="me">My profile</a>', ['response_headers' => ['content-type: text/html']]);
        }));
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_protocol_route']);
        $draft['links'][0]['url'] = 'https://new.example.org/about';
        $profile->setDraftData($draft);$em->flush();
        $headers = ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']];
        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'website'], $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $calls);
        $id = json_decode($client->getResponse()->getContent(), true)['id'];
        $proof = $em->find(ProfileVerification::class, $id);
        self::assertSame('https://new.example.org/about', $proof->getSubject());self::assertFalse($proof->isPublic());
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_protocol_route']);
        $draft['links'] = [];$profile->setDraftData($draft);$em->flush();
        $client->jsonRequest('POST', $boot['api']['verification'].'/website/check', ['linkId' => 'website'], $headers);
        self::assertResponseStatusCodeSame(400);self::assertSame(1, $calls);
        $client->request('GET', $boot['api']['verification']);
        $state = json_decode($client->getResponse()->getContent(), true);
        self::assertSame([], $state['websites']);self::assertCount(1, $state['evidence']);
        $client->jsonRequest('DELETE', $boot['api']['verification'].'/evidence/'.$id, [], $headers);
        self::assertResponseIsSuccessful();
        self::assertNull($em->find(ProfileVerification::class, $id), 'Removing a saved link does not strand its confirmation controls.');
    }

    public function testOauthCancelCallbackConsumesStateAndNeverReflectsRawProviderError(): void
    {
        [$client, $owner] = $this->fixture();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        $client->jsonRequest('POST', $boot['api']['verification'].'/github/start', [], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]);
        // The API intentionally requires an object, not an empty JSON list.
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', $boot['api']['verification'].'/github/start', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']], '{}');
        self::assertResponseIsSuccessful();
        $url = json_decode($client->getResponse()->getContent(), true)['authorizationUrl'];
        self::assertStringStartsWith('https://github.com/login/oauth/authorize?', $url);
        self::assertStringNotContainsString('PRIVATE_TEST_SECRET', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $callback = '/verification/oauth/github/callback?'.http_build_query(['state' => $query['state'], 'error' => 'access_denied', 'error_description' => 'PRIVATE_RAW_PROVIDER_ERROR']);
        $client->request('GET', $callback);
        self::assertResponseRedirects('/verification?verification=cancelled&provider=github');
        self::assertStringNotContainsString('PRIVATE_RAW_PROVIDER_ERROR', $client->getResponse()->getContent());
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $client->request('GET', $callback);
        self::assertResponseRedirects('/verification?verification=expired&provider=github');
    }

    public function testPersonalAccountConnectionCannotBeAddedToOrganization(): void
    {
        [$client, $owner] = $this->fixture();
        $client->loginUser($owner);
        $boot = $this->workspace($client, 'org_protocol_route');
        $client->request('POST', $boot['api']['verification'].'/github/start', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']], '{}');
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('personal profiles', $client->getResponse()->getContent());
    }

    #[DataProvider('linkedInCallbackIssuers')]
    public function testLinkedinCallbackChecksSignedIssuerBeforeCreatingAProof(string $issuer, bool $accepted): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        $jwks = ['keys' => [['kid' => 'callback-key', 'kty' => 'RSA', 'n' => self::b64($details['rsa']['n']), 'e' => self::b64($details['rsa']['e'])]]];
        $http = new MockHttpClient(function (string $method, string $url) use ($issuer, $key, $jwks): MockResponse {
            if ($url === 'https://www.linkedin.com/oauth/v2/accessToken') {
                $claims = ['iss' => $issuer, 'aud' => 'test-linkedin-client', 'sub' => 'linkedin-member-fixture', 'iat' => time(), 'exp' => time() + 600];
                $signed = self::b64('{"alg":"RS256","kid":"callback-key"}').'.'.self::b64(json_encode($claims));
                openssl_sign($signed, $signature, $key, OPENSSL_ALGO_SHA256);
                return new MockResponse(json_encode(['access_token' => 'PRIVATE_LINKEDIN_TOKEN', 'token_type' => 'Bearer', 'id_token' => $signed.'.'.self::b64($signature)]));
            }
            if ($url === 'https://www.linkedin.com/oauth/openid/jwks') return new MockResponse(json_encode($jwks));
            self::assertSame('https://api.linkedin.com/v2/userinfo', $url);
            return new MockResponse('{"sub":"linkedin-member-fixture","name":"PRIVATE_LINKEDIN_NAME"}');
        });
        self::getContainer()->set('app.verification.http_client', $http);
        $client->request('POST', $boot['api']['verification'].'/linkedin/start', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']], '{}');
        self::assertResponseIsSuccessful();
        parse_str(parse_url(json_decode($client->getResponse()->getContent(), true)['authorizationUrl'], PHP_URL_QUERY), $query);
        self::assertArrayNotHasKey('nonce', $query);
        $client->request('GET', '/verification/oauth/linkedin/callback?'.http_build_query(['state' => $query['state'], 'code' => 'PRIVATE_AUTH_CODE']));
        self::assertResponseRedirects($accepted ? '/verification?verification=connected&provider=linkedin' : '/verification?verification=failed&provider=linkedin&connection_error=id_token.issuer_mismatch');
        $proof = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ProfileVerification::class)->findOneBy(['kind' => 'linkedin']);
        if ($accepted) {
            self::assertInstanceOf(ProfileVerification::class, $proof);
            self::assertSame('linkedin-member-fixture', $proof->getSubject());
            self::assertSame([], $proof->getDetails());
            self::assertFalse($proof->isPublic());
        } else self::assertNull($proof);
        self::assertStringNotContainsString('PRIVATE_', $client->getResponse()->getContent());
    }

    public static function linkedInCallbackIssuers(): array
    {
        return ['current discovery' => ['https://www.linkedin.com/oauth', true], 'documented legacy' => ['https://www.linkedin.com', true], 'untrusted issuer' => ['https://www.linkedin.com/oauth.evil', false]];
    }

    public function testRejectedLinkedinCredentialsProduceSafeImmediateDiagnostics(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $boot = $this->workspace($client);
        self::getContainer()->set('app.verification.http_client', new MockHttpClient(new MockResponse('{"error":"invalid_client","error_description":"PRIVATE_PROVIDER_RESPONSE"}', ['http_code' => 401])));
        $log = self::getContainer()->getParameter('kernel.logs_dir').'/verification.log';
        $offset = is_file($log) ? strlen(file_get_contents($log)) : 0;
        $client->request('POST', $boot['api']['verification'].'/linkedin/start', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']], '{}');
        self::assertResponseIsSuccessful();
        parse_str(parse_url(json_decode($client->getResponse()->getContent(), true)['authorizationUrl'], PHP_URL_QUERY), $query);
        $client->request('GET', '/verification/oauth/linkedin/callback?'.http_build_query(['state' => $query['state'], 'code' => 'PRIVATE_AUTH_CODE']));
        self::assertResponseRedirects('/verification?verification=failed&provider=linkedin&connection_error=token_exchange.invalid_client');
        self::assertFileExists($log, 'Handled 302 failures must reach the dedicated log without an error-level trigger.');
        $entry = substr(file_get_contents($log), $offset);
        self::assertStringContainsString('"stage":"token_exchange"', $entry);
        self::assertStringContainsString('"reason":"invalid_client"', $entry);
        self::assertArrayNotHasKey('nonce', $query);
        foreach (['PRIVATE_', $query['state'], 'error_description'] as $secret) self::assertStringNotContainsString($secret, $entry);
        self::assertStringNotContainsString('PRIVATE_', $client->getResponse()->getContent());
    }

    private static function b64(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }

    private function fixture(): array
    {
        // Isolate the persistent IP rate-limit bucket across tests and reruns.
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2))]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('protocol-owner@example.org')->setPassword('unused')->setVerified(true);
        $em->persist($owner);
        foreach ([['per_protocol_route', ProfileType::Person, 'protocol-route'], ['org_protocol_route', ProfileType::Organization, 'protocol-organization']] as [$id, $type, $handle]) {
            $profile = new Profile($id, $type, $handle);
            $draft = (new ProfileDraftFactory())->create($type, $handle, 'Protocol Test');
            $draft['links'] = [
                ['id' => 'website', 'label' => 'Website', 'url' => 'https://website.example.org', 'public' => false],
                ['id' => 'website-private', 'label' => 'Private page', 'url' => 'https://website.example.org/private-path?token=PRIVATE_QUERY', 'public' => false],
                ['id' => 'example', 'label' => 'Example', 'url' => 'https://example.org', 'public' => false],
            ];
            $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        }
        $em->persist(new Profile('per_protocol_foreign', ProfileType::Person, 'protocol-foreign'));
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
}
