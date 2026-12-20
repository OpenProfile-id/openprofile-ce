<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Command\RefreshVerificationCommand;
use App\Entity\Profile;
use App\Entity\ProfileVerification;
use App\Entity\User;
use App\Enum\ProfileType;
use App\Repository\ProfileVerificationRepository;
use App\Service\LinkedInIdTokenValidator;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use App\Service\ProfileVerificationManager;
use App\Service\VerificationDnsResolver;
use App\Service\VerificationOAuth;
use App\Service\VerificationOAuthHttp;
use App\Service\VerificationProviderConfig;
use App\Service\VerificationProviderException;
use App\Service\VerificationSafeHttp;
use App\Service\WebsiteVerification;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class VerificationProtocolsTest extends KernelTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-protocols-');
        if ($path === false) throw new \RuntimeException('Cannot create an isolated database.');
        $this->databasePath = $path;
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example'] as $name => $value) {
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


    public function testGithubPkceFlowUsesStableIdAndImportsNoPrivateProfileFields(): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $session = new Session(new MockArraySessionStorage());
        $calls = 0;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            ++$calls;
            if ($calls === 1) {
                self::assertSame('POST', $method);
                self::assertSame('https://github.com/login/oauth/access_token', $url);
                self::assertStringContainsString('code_verifier=', (string) $options['body']);
                self::assertSame(0, $options['max_redirects']);
                return new MockResponse(json_encode(['access_token' => 'PRIVATE_GITHUB_TOKEN', 'token_type' => 'bearer']));
            }
            self::assertSame('https://api.github.com/user', $url);
            return new MockResponse(json_encode(['id' => 12345, 'login' => 'octocat', 'html_url' => 'https://github.com/octocat', 'type' => 'User', 'name' => 'PRIVATE_PROVIDER_NAME', 'email' => 'PRIVATE_PROVIDER_EMAIL@example.org']));
        });
        $oauth = $this->oauth($http, $manager);
        $url = $oauth->start($profile, $user, 'github', $session);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('', $query['scope']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame('https://profiles.example/verification/oauth/github/callback', $query['redirect_uri']);
        $pending = $oauth->consumeState('github', $query['state'], $user, $session);
        self::assertSame(self::b64(hash('sha256', $pending['verifier'], true)), $query['code_challenge']);
        $proof = $oauth->complete($profile, 'github', 'provider-code', $pending);
        self::assertSame('12345', $proof->getSubject());
        self::assertSame(['login' => 'octocat', 'url' => 'https://github.com/octocat'], $proof->getDetails());
        self::assertFalse($proof->isPublic());
        self::assertSame(2, $calls);
        foreach (['PRIVATE_GITHUB_TOKEN', 'PRIVATE_PROVIDER_NAME', 'PRIVATE_PROVIDER_EMAIL'] as $secret) self::assertStringNotContainsString($secret, json_encode($manager->evidenceFor($profile)));
        $this->expectException(\InvalidArgumentException::class);
        $oauth->consumeState('github', $query['state'], $user, $session);
    }

    public function testOauthStateCannotBeUsedByAnotherUserOrAfterExpiry(): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $oauth = $this->oauth(new MockHttpClient(), $manager);
        $session = new Session(new MockArraySessionStorage());
        $other = (new User())->setEmail('other@example.org')->setPassword('unused')->setVerified(true);
        self::getContainer()->get(EntityManagerInterface::class)->persist($other);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        parse_str(parse_url($oauth->start($profile, $user, 'github', $session), PHP_URL_QUERY), $query);
        try { $oauth->consumeState('github', $query['state'], $other, $session); self::fail('Cross-account state accepted.'); }
        catch (\InvalidArgumentException) { self::assertFalse($session->has('openprofile.verification.oauth')); }
        parse_str(parse_url($oauth->start($profile, $user, 'github', $session), PHP_URL_QUERY), $query);
        $pending = $session->get('openprofile.verification.oauth');
        $pending['expiresAt'] = time() - 1;
        $session->set('openprofile.verification.oauth', $pending);
        $this->expectException(\InvalidArgumentException::class);
        $oauth->consumeState('github', $query['state'], $user, $session);
    }

    #[DataProvider('linkedInIssuers')]
    public function testLinkedinVerifiesSignedOidcSubjectWithoutPublicUrlOrName(string $issuer): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $session = new Session(new MockArraySessionStorage());
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = openssl_pkey_get_details($key);
        $jwks = ['keys' => [['kid' => 'linkedin-key', 'kty' => 'RSA', 'n' => self::b64($details['rsa']['n']), 'e' => self::b64($details['rsa']['e'])]]];
        $http = new MockHttpClient(function (string $method, string $url) use ($key, $jwks, $issuer): MockResponse {
            if ($url === 'https://www.linkedin.com/oauth/v2/accessToken') {
                $claims = ['iss' => $issuer, 'aud' => 'linkedin-client', 'sub' => 'private-pairwise-subject', 'iat' => time(), 'exp' => time() + 600, 'name' => 'PRIVATE_LINKEDIN_NAME'];
                $signed = self::b64('{"alg":"RS256","kid":"linkedin-key"}').'.'.self::b64(json_encode($claims));
                openssl_sign($signed, $signature, $key, OPENSSL_ALGO_SHA256);
                return new MockResponse(json_encode(['access_token' => 'PRIVATE_LINKEDIN_TOKEN', 'token_type' => 'Bearer', 'id_token' => $signed.'.'.self::b64($signature)]));
            }
            if ($url === 'https://www.linkedin.com/oauth/openid/jwks') return new MockResponse(json_encode($jwks));
            self::assertSame('https://api.linkedin.com/v2/userinfo', $url);
            return new MockResponse(json_encode(['sub' => 'private-pairwise-subject', 'name' => 'PRIVATE_LINKEDIN_NAME', 'email' => 'PRIVATE_EMAIL@example.org', 'picture' => 'https://example.org/private-picture']));
        });
        $oauth = $this->oauth($http, $manager);
        parse_str(parse_url($oauth->start($profile, $user, 'linkedin', $session), PHP_URL_QUERY), $query);
        self::assertSame('openid profile', $query['scope']);
        self::assertArrayNotHasKey('nonce', $query);
        $pending = $oauth->consumeState('linkedin', $query['state'], $user, $session);
        self::assertSame('not_requested', $pending['nonceMode']);
        self::assertArrayHasKey('nonce', $pending);
        self::assertNull($pending['nonce']);
        $proof = $oauth->complete($profile, 'linkedin', 'provider-code', $pending);
        self::assertSame('private-pairwise-subject', $proof->getSubject());
        self::assertSame([], $proof->getDetails());
        $manager->setVisibility($proof, true);
        $public = $manager->publicFor($profile);
        self::assertSame('LinkedIn', $public[0]['label']);
        self::assertArrayNotHasKey('url', $public[0]);
        foreach (['private-pairwise', 'PRIVATE_LINKEDIN', 'PRIVATE_EMAIL', 'private-picture'] as $secret) self::assertStringNotContainsString($secret, json_encode($public));
    }

    public static function linkedInIssuers(): array
    {
        return ['current discovery' => ['https://www.linkedin.com/oauth'], 'documented legacy' => ['https://www.linkedin.com']];
    }

    #[DataProvider('legacyLinkedInNonces')]
    public function testLegacyPendingLinkedinConnectionsStillEnforceTheirSentNonce(?string $returnedNonce, ?string $expectedReason): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $claims = ['iss' => 'https://www.linkedin.com/oauth', 'aud' => 'linkedin-client', 'sub' => 'legacy-member', 'iat' => time(), 'exp' => time() + 600];
        if ($returnedNonce !== null) $claims['nonce'] = $returnedNonce;
        $oauth = $this->oauth($this->linkedinClient($claims, 'legacy-member'), $manager);
        $session = new Session(new MockArraySessionStorage());
        parse_str(parse_url($oauth->start($profile, $user, 'linkedin', $session), PHP_URL_QUERY), $query);
        $pending = $session->get('openprofile.verification.oauth');
        unset($pending['nonceMode']);
        $pending['nonce'] = 'legacy-nonce';
        $session->set('openprofile.verification.oauth', $pending);
        $pending = $oauth->consumeState('linkedin', $query['state'], $user, $session);
        if ($expectedReason === null) {
            $proof = $oauth->complete($profile, 'linkedin', 'provider-code', $pending);
            self::assertSame('legacy-member', $proof->getSubject());
            self::assertFalse($proof->isPublic());
            return;
        }
        try {
            $oauth->complete($profile, 'linkedin', 'provider-code', $pending);
            self::fail('Legacy sent nonce was not checked.');
        } catch (VerificationProviderException $error) {
            self::assertSame('id_token', $error->stage);
            self::assertSame($expectedReason, $error->reason);
            self::assertSame([], $manager->evidenceFor($profile));
        }
    }

    public static function legacyLinkedInNonces(): array
    {
        return ['matching' => ['legacy-nonce', null], 'missing' => [null, 'nonce_missing'], 'mismatch' => ['wrong-nonce', 'nonce_mismatch']];
    }

    #[DataProvider('invalidNonceStates')]
    public function testMalformedPendingStateCannotSelectNonceFreeFlow(array $replacement, array $remove): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $calls = 0;
        $oauth = $this->oauth(new MockHttpClient(function () use (&$calls): never { ++$calls; throw new \LogicException('Invalid state reached the provider.'); }), $manager);
        $session = new Session(new MockArraySessionStorage());
        parse_str(parse_url($oauth->start($profile, $user, 'linkedin', $session), PHP_URL_QUERY), $query);
        $pending = array_replace($session->get('openprofile.verification.oauth'), $replacement);
        foreach ($remove as $key) unset($pending[$key]);
        $provider = $pending['provider'];
        $session->set('openprofile.verification.oauth', $pending);
        try { $oauth->consumeState($provider, $query['state'], $user, $session); self::fail('Malformed nonce context accepted.'); }
        catch (\InvalidArgumentException) { self::assertFalse($session->has('openprofile.verification.oauth')); }
        try { $oauth->complete($profile, $provider, 'provider-code', $pending); self::fail('Malformed context reached code exchange.'); }
        catch (\InvalidArgumentException) { self::assertSame(0, $calls); }
    }

    public static function invalidNonceStates(): array
    {
        return [
            'no marker and no nonce' => [[], ['nonceMode', 'nonce']],
            'legacy null nonce' => [[], ['nonceMode']],
            'legacy empty nonce' => [['nonce' => ''], ['nonceMode']],
            'missing explicit null' => [[], ['nonce']],
            'contradictory sent nonce' => [['nonce' => 'legacy-nonce'], []],
            'unknown mode' => [['nonceMode' => 'optional'], []],
            'null mode' => [['nonceMode' => null], []],
            'boolean mode' => [['nonceMode' => false], []],
            'other provider' => [['provider' => 'github'], []],
        ];
    }

    public function testNonceFreeLinkedinFlowKeepsStateUserProviderProfileExpiryAndReplayChecks(): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $other = (new User())->setEmail('nonce-other@example.org')->setPassword('unused')->setVerified(true);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($other);
        $em->flush();
        $calls = 0;
        $oauth = $this->oauth(new MockHttpClient(function () use (&$calls): never { ++$calls; throw new \LogicException('Rejected connection reached the provider.'); }), $manager);
        $session = new Session(new MockArraySessionStorage());
        foreach (['wrong_state', 'other_user', 'other_provider', 'expired', 'other_profile', 'replay'] as $case) {
            parse_str(parse_url($oauth->start($profile, $user, 'linkedin', $session), PHP_URL_QUERY), $query);
            if ($case === 'expired') {
                $pending = $session->get('openprofile.verification.oauth');
                $pending['expiresAt'] = time() - 1;
                $session->set('openprofile.verification.oauth', $pending);
            }
            try {
                $pending = $oauth->consumeState($case === 'other_provider' ? 'github' : 'linkedin', $case === 'wrong_state' ? 'wrong-state' : $query['state'], $case === 'other_user' ? $other : $user, $session);
                if ($case === 'other_profile') {
                    $pending['profileId'] = 'per_different_profile';
                    $oauth->complete($profile, 'linkedin', 'provider-code', $pending);
                } elseif ($case === 'replay') $oauth->consumeState('linkedin', $query['state'], $user, $session);
                self::fail('Connection guard failed: '.$case);
            } catch (\InvalidArgumentException) { self::assertSame(0, $calls, $case); }
        }
    }

    public function testNonceFreeLinkedinFlowRejectsMismatchedUserInfoSubject(): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $claims = ['iss' => 'https://www.linkedin.com/oauth', 'aud' => 'linkedin-client', 'sub' => 'signed-member', 'iat' => time(), 'exp' => time() + 600];
        $oauth = $this->oauth($this->linkedinClient($claims, 'different-member'), $manager);
        $session = new Session(new MockArraySessionStorage());
        parse_str(parse_url($oauth->start($profile, $user, 'linkedin', $session), PHP_URL_QUERY), $query);
        try {
            $oauth->complete($profile, 'linkedin', 'provider-code', $oauth->consumeState('linkedin', $query['state'], $user, $session));
            self::fail('Mismatched provider subjects authenticated.');
        } catch (VerificationProviderException $error) {
            self::assertSame('provider_profile', $error->stage);
            self::assertSame('subject_mismatch', $error->reason);
            self::assertSame([], $manager->evidenceFor($profile));
        }
    }

    private function linkedinClient(array $claims, string $userinfoSubject): MockHttpClient
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        $jwks = ['keys' => [['kid' => 'nonce-fixture', 'kty' => 'RSA', 'n' => self::b64($details['rsa']['n']), 'e' => self::b64($details['rsa']['e'])]]];
        return new MockHttpClient(function (string $method, string $url) use ($claims, $key, $jwks, $userinfoSubject): MockResponse {
            if ($url === 'https://www.linkedin.com/oauth/v2/accessToken') {
                $signed = self::b64('{"alg":"RS256","kid":"nonce-fixture"}').'.'.self::b64(json_encode($claims));
                openssl_sign($signed, $signature, $key, OPENSSL_ALGO_SHA256);
                return new MockResponse(json_encode(['access_token' => 'PRIVATE_NONCE_TOKEN', 'token_type' => 'Bearer', 'id_token' => $signed.'.'.self::b64($signature)]));
            }
            if ($url === 'https://www.linkedin.com/oauth/openid/jwks') return new MockResponse(json_encode($jwks));
            self::assertSame('https://api.linkedin.com/v2/userinfo', $url);
            return new MockResponse(json_encode(['sub' => $userinfoSubject]));
        });
    }

    public function testProviderAccountCannotBeConnectedToTwoProfiles(): void
    {
        [$profile, , $manager] = $this->fixture();
        $manager->upsertVerified($profile, 'github', '12345', ['login' => 'octocat', 'url' => 'https://github.com/octocat'], new \DateTimeImmutable('+1 day'));
        $other = new Profile('per_protocol_other', ProfileType::Person, 'other-protocol');
        self::getContainer()->get(EntityManagerInterface::class)->persist($other);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->expectException(ConflictHttpException::class);
        $manager->upsertVerified($other, 'github', '12345', ['login' => 'octocat', 'url' => 'https://github.com/octocat'], new \DateTimeImmutable('+1 day'));
    }

    public function testRefreshRemovesDefiniteMissingProofButKeepsOutageUntilExpiry(): void
    {
        [$profile, , $manager] = $this->fixture();
        $missing = $manager->upsertVerified($profile, 'website', 'https://missing.example.org/', ['url' => 'https://missing.example.org/', 'profileUrl' => 'https://profiles.example/protocol-person'], new \DateTimeImmutable('+2 days'));
        $outage = $manager->upsertVerified($profile, 'website', 'https://outage.example.org/', ['url' => 'https://outage.example.org/', 'profileUrl' => 'https://profiles.example/protocol-person'], new \DateTimeImmutable('+2 days'));
        foreach ([$missing, $outage] as $proof) (new \ReflectionProperty(ProfileVerification::class, 'updatedAt'))->setValue($proof, new \DateTimeImmutable('-2 days'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $expiry = $outage->getExpiresAt();
        // A historical domain row must never enter the periodic network batch.
        $retired = new ProfileVerification($profile, 'domain', 'retired.example.org');
        $retired->verify(['recordValue' => 'PRIVATE_HISTORICAL_TXT'], new \DateTimeImmutable('+2 days'), null);
        $retired->setPublic(true);
        (new \ReflectionProperty(ProfileVerification::class, 'updatedAt'))->setValue($retired, new \DateTimeImmutable('-3 days'));
        self::getContainer()->get(EntityManagerInterface::class)->persist($retired);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $dns = new class extends VerificationDnsResolver { public function addresses(string $host): array { return ['8.8.8.8']; } };
        $http = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, 'outage.')
            ? new MockResponse('', ['http_code' => 503])
            : new MockResponse('<html>No backlink</html>', ['response_headers' => ['content-type: text/html']]));
        $command = new RefreshVerificationCommand(self::getContainer()->get(ProfileVerificationRepository::class), $manager, new WebsiteVerification(new VerificationSafeHttp($http, $dns), $manager, 'https://profiles.example'), self::getContainer()->get(EntityManagerInterface::class));
        $tester = new CommandTester($command);
        self::assertSame(1, $tester->execute(['--limit' => '2']));
        self::assertStringContainsString('1 removed, 1 temporarily unavailable', $tester->getDisplay());
        self::assertNull($manager->findByIdFor($profile, $missing->getId()));
        self::assertSame($expiry, $manager->findByIdFor($profile, $outage->getId())->getExpiresAt());
        self::assertSame('verified', self::getContainer()->get(EntityManagerInterface::class)->find(ProfileVerification::class, $retired->getId())->getStoredStatus());
        self::assertFalse($manager->isCurrent($retired));
        self::assertSame(2, $tester->execute(['--limit' => '999999']));
    }

    public function testWeeklyRefreshDrainsBatchesAndKeepsRenewalStatusPrivate(): void
    {
        [$profile, , $manager] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $updatedAt = new \ReflectionProperty(ProfileVerification::class, 'updatedAt');
        $urls = ['https://outage.example.org/', 'https://ok.example.org/', 'https://recent.example.org/'];
        foreach ($urls as $i => $url) {
            $proof = $manager->upsertVerified($profile, 'website', $url, ['url' => $url, 'profileUrl' => 'https://profiles.example/protocol-person'], new \DateTimeImmutable('+2 days'));
            $manager->setVisibility($proof, true);
            if ($i < 2) $updatedAt->setValue($proof, new \DateTimeImmutable($i === 0 ? '-8 days' : '-7 days'));
        }
        $pending = new ProfileVerification($profile, 'website', 'https://pending.example.org/');
        $pending->pending([], new \DateTimeImmutable('-1 hour'));
        $em->persist($pending);
        $em->flush();
        $before = array_column($manager->evidenceFor($profile), null, 'url');
        $dns = new class extends VerificationDnsResolver { public function addresses(string $host): array { return ['8.8.8.8']; } };
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $url;
            if (count($requests) === 1) return new MockResponse('', ['http_code' => 503]);
            return new MockResponse('<a rel="me" href="https://profiles.example/protocol-person">Profile</a>', ['response_headers' => ['content-type: text/html']]);
        });
        $websites = new WebsiteVerification(new VerificationSafeHttp($http, $dns), $manager, 'https://profiles.example');
        $tester = new CommandTester(new RefreshVerificationCommand(self::getContainer()->get(ProfileVerificationRepository::class), $manager, $websites, $em));
        self::assertSame(0, $tester->execute(['--cleanup-only' => true]));
        self::assertSame([], $requests);
        self::assertStringContainsString('Removed 1 expired', $tester->getDisplay());
        self::assertCount(3, $manager->evidenceFor($profile));

        self::assertSame(1, $tester->execute(['--all-due' => true, '--limit' => '1']));
        self::assertSame([$urls[0], $urls[1]], $requests);
        self::assertStringContainsString('Rechecked 2: 1 renewed, 0 removed, 1 temporarily unavailable', $tester->getDisplay());
        $profile = $em->find(Profile::class, $profile->getId());
        $after = array_column($manager->evidenceFor($profile), null, 'url');
        self::assertSame('failed', $after[$urls[0]]['renewal']);
        self::assertSame($before[$urls[0]]['verifiedAt'], $after[$urls[0]]['verifiedAt']);
        self::assertSame($before[$urls[0]]['expiresAt'], $after[$urls[0]]['expiresAt']);
        self::assertSame('renewed', $after[$urls[1]]['renewal']);
        self::assertEqualsWithDelta(strtotime('+30 days'), strtotime($after[$urls[1]]['expiresAt']), 5);
        self::assertArrayNotHasKey('renewal', $after[$urls[2]]);
        self::assertCount(3, $manager->publicFor($profile));
        foreach ($manager->publicFor($profile) as $row) self::assertArrayNotHasKey('renewal', $row);
        self::assertSame(0, $tester->execute(['--all-due' => true]));
        self::assertSame([$urls[0], $urls[1]], $requests);

        // The owner can recover immediately. A manual check clears the warning.
        $websites->check($profile, $urls[0]);
        $recovered = array_column($manager->evidenceFor($profile), null, 'url')[$urls[0]];
        self::assertArrayNotHasKey('renewal', $recovered);
        self::assertTrue($recovered['public']);
        self::assertGreaterThan(strtotime($before[$urls[0]]['expiresAt']), strtotime($recovered['expiresAt']));
    }

    /** @return array{Profile,User,ProfileVerificationManager} */
    private function fixture(): array
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $user = (new User())->setEmail('owner@example.org')->setPassword('unused')->setVerified(true);
        $profile = new Profile('per_protocol_person', ProfileType::Person, 'protocol-person');
        $draft = (new ProfileDraftFactory())->create(ProfileType::Person, 'protocol-person', 'Protocol Person');
        $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
        $em->persist($user);
        $em->persist($profile);
        $em->flush();
        return [$profile, $user, self::getContainer()->get(ProfileVerificationManager::class)];
    }

    private function oauth(MockHttpClient $http, ProfileVerificationManager $manager): VerificationOAuth
    {
        return new VerificationOAuth(new VerificationProviderConfig('https://profiles.example', 'github-client', 'PRIVATE_GITHUB_SECRET', 'linkedin-client', 'PRIVATE_LINKEDIN_SECRET'), new VerificationOAuthHttp($http), new LinkedInIdTokenValidator(), $manager);
    }

    private static function b64(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
}
