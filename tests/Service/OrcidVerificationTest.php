<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Profile;
use App\Entity\ProfileVerification;
use App\Entity\User;
use App\Enum\ProfileType;
use App\Service\LinkedInIdTokenValidator;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use App\Service\ProfileVerificationManager;
use App\Service\VerificationOAuth;
use App\Service\VerificationOAuthHttp;
use App\Service\VerificationProviderConfig;
use App\Service\VerificationProviderException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class OrcidVerificationTest extends KernelTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-orcid-');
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

    #[DataProvider('authenticatedIdentifiers')]
    public function testCodeExchangeStoresOnlyAuthenticatedIdAndExpiresEvidence(string $id, string $scope): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $session = new Session(new MockArraySessionStorage());
        $calls = 0;
        $response = $this->tokens(['orcid' => $id, 'scope' => $scope]);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls, $response): MockResponse {
            ++$calls;
            self::assertSame('POST', $method);
            self::assertSame('https://orcid.org/oauth/token', $url);
            self::assertSame(0, $options['max_redirects']);
            self::assertTrue($options['verify_peer']);
            self::assertTrue($options['verify_host']);
            parse_str($options['body'], $body);
            self::assertSame([
                'grant_type' => 'authorization_code', 'client_id' => 'orcid-client',
                'client_secret' => 'PRIVATE_ORCID_SECRET', 'redirect_uri' => 'https://profiles.example/verification/oauth/orcid/callback',
                'code' => 'provider-code',
            ], $body);
            return new MockResponse(json_encode($response));
        });
        $oauth = $this->oauth($http, $manager);
        $url = $oauth->start($profile, $user, 'orcid', $session);
        self::assertSame('https://orcid.org/oauth/authorize', strtok($url, '?'));
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('/authenticate', $query['scope']);
        self::assertSame('code', $query['response_type']);
        self::assertSame('orcid-client', $query['client_id']);
        self::assertSame('https://profiles.example/verification/oauth/orcid/callback', $query['redirect_uri']);
        self::assertArrayNotHasKey('client_secret', $query);
        self::assertArrayNotHasKey('nonce', $query);
        self::assertArrayNotHasKey('code_challenge', $query);
        self::assertSame(64, strlen($query['state']));
        $pending = $oauth->consumeState('orcid', $query['state'], $user, $session);
        self::assertFalse($session->has('openprofile.verification.oauth'));
        $proof = $oauth->complete($profile, 'orcid', 'provider-code', $pending);
        self::assertSame(1, $calls, 'The authenticated ID requires only code exchange, no record read.');
        self::assertSame('orcid', $proof->getKind());
        self::assertSame($id, $proof->getSubject());
        self::assertSame(['url' => 'https://orcid.org/'.$id], $proof->getDetails());
        self::assertFalse($proof->isPublic());
        self::assertSame('orcid:'.hash('sha256', $id), $proof->getExternalKey());
        self::assertEqualsWithDelta(time() + 180 * 86400, $proof->getExpiresAt()->getTimestamp(), 2);
        self::assertSame([], $manager->publicFor($profile));
        $manager->setVisibility($proof, true);
        $public = $manager->publicFor($profile);
        self::assertSame('ORCID', $public[0]['label']);
        self::assertSame($id, $public[0]['subject']);
        self::assertSame('https://orcid.org/'.$id, $public[0]['url']);
        $stored = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchAllAssociative('SELECT * FROM profile_verification');
        foreach (['PRIVATE_ORCID_TOKEN', 'PRIVATE_ORCID_REFRESH', 'PRIVATE_ORCID_NAME', 'PRIVATE_ORCID_EMAIL', 'PRIVATE_ORCID_SECRET'] as $private) {
            self::assertStringNotContainsString($private, json_encode([$stored, $manager->evidenceFor($profile), $public]));
        }
        (new \ReflectionProperty(ProfileVerification::class, 'expiresAt'))->setValue($proof, new \DateTimeImmutable('-1 second'));
        self::assertSame([], $manager->publicFor($profile));
        $this->expectException(\InvalidArgumentException::class);
        $oauth->consumeState('orcid', $query['state'], $user, $session);
    }

    public static function authenticatedIdentifiers(): array
    {
        return [
            'numeric ID' => ['0000-0002-1825-0097', '/authenticate'],
            'X checksum and additive public scope' => ['0000-0002-1694-233X', '/read-public /authenticate'],
        ];
    }

    #[DataProvider('invalidTokenResponses')]
    public function testMalformedProviderResponsesCannotProduceEvidence(array $replacement, array $remove): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $response = $this->tokens($replacement);
        foreach ($remove as $key) unset($response[$key]);
        $oauth = $this->oauth(new MockHttpClient(new MockResponse(json_encode($response))), $manager);
        $session = new Session(new MockArraySessionStorage());
        parse_str(parse_url($oauth->start($profile, $user, 'orcid', $session), PHP_URL_QUERY), $query);
        try {
            $oauth->complete($profile, 'orcid', 'provider-code', $oauth->consumeState('orcid', $query['state'], $user, $session));
            self::fail('Invalid ORCID response was accepted.');
        } catch (VerificationProviderException $error) {
            self::assertSame('token_exchange', $error->stage);
            self::assertSame('invalid_response', $error->reason);
            self::assertStringNotContainsString('PRIVATE_', $error->getMessage());
            self::assertSame([], $manager->evidenceFor($profile));
        }
    }

    public static function invalidTokenResponses(): array
    {
        return [
            'missing iD' => [[], ['orcid']],
            'invalid checksum' => [['orcid' => '0000-0002-1825-0098'], []],
            'non-canonical URL' => [['orcid' => 'https://orcid.org/0000-0002-1825-0097'], []],
            'array iD' => [['orcid' => ['0000-0002-1825-0097']], []],
            'missing scope' => [[], ['scope']],
            'wrong scope' => [['scope' => '/read-public'], []],
            'array scope' => [['scope' => ['/authenticate']], []],
            'missing access token' => [[], ['access_token']],
            'empty access token' => [['access_token' => ''], []],
            'token with line break' => [['access_token' => "PRIVATE_TOKEN\n"], []],
            'missing token type' => [[], ['token_type']],
            'wrong token type' => [['token_type' => 'basic'], []],
            'array token type' => [['token_type' => ['bearer']], []],
            'null token type' => [['token_type' => null], []],
        ];
    }

    public function testStateBindingExpiryAndReplayRejectBeforeAnyNetworkRequest(): void
    {
        [$profile, $user, $manager] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $other = (new User())->setEmail('other-orcid@example.org')->setPassword('unused')->setVerified(true);
        $em->persist($other);
        $em->flush();
        $calls = 0;
        $oauth = $this->oauth(new MockHttpClient(function () use (&$calls): never { ++$calls; throw new \LogicException('Invalid state reached the provider.'); }), $manager);
        $session = new Session(new MockArraySessionStorage());
        foreach (['wrong_state', 'other_user', 'other_provider', 'expired', 'other_profile', 'replay', 'new_attempt'] as $case) {
            parse_str(parse_url($oauth->start($profile, $user, 'orcid', $session), PHP_URL_QUERY), $query);
            if ($case === 'expired') {
                $pending = $session->get('openprofile.verification.oauth');
                $pending['expiresAt'] = time() - 1;
                $session->set('openprofile.verification.oauth', $pending);
            }
            if ($case === 'new_attempt') $oauth->start($profile, $user, 'orcid', $session);
            try {
                $pending = $oauth->consumeState($case === 'other_provider' ? 'linkedin' : 'orcid', $case === 'wrong_state' ? 'wrong' : $query['state'], $case === 'other_user' ? $other : $user, $session);
                if ($case === 'other_profile') {
                    $pending['profileId'] = 'per_not_owned';
                    $oauth->complete($profile, 'orcid', 'provider-code', $pending);
                } elseif ($case === 'replay') $oauth->consumeState('orcid', $query['state'], $user, $session);
                self::fail('Guard failed: '.$case);
            } catch (\InvalidArgumentException) { self::assertSame(0, $calls, $case); }
        }
        $organization = new Profile('org_orcid', ProfileType::Organization, 'orcid-company');
        $this->expectException(\InvalidArgumentException::class);
        $oauth->start($organization, $user, 'orcid', $session);
    }

    public function testAccountCannotBeConnectedToAnotherProfile(): void
    {
        [$profile, , $manager] = $this->fixture();
        $id = '0000-0002-1825-0097';
        $manager->upsertVerified($profile, 'orcid', $id, ['url' => 'https://orcid.org/'.$id], new \DateTimeImmutable('+1 day'));
        $other = new Profile('per_orcid_other', ProfileType::Person, 'orcid-other');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($other);
        $em->flush();
        $this->expectException(ConflictHttpException::class);
        $manager->upsertVerified($other, 'orcid', $id, ['url' => 'https://orcid.org/'.$id], new \DateTimeImmutable('+1 day'));
    }

    public function testReplacingAnAccountDoesNotTransferPublicConsent(): void
    {
        [$profile, , $manager] = $this->fixture();
        $firstId = '0000-0002-1825-0097';
        $first = $manager->upsertVerified($profile, 'orcid', $firstId, ['url' => 'https://orcid.org/'.$firstId], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($first, true);
        $secondId = '0000-0002-1694-233X';
        $second = $manager->upsertVerified($profile, 'orcid', $secondId, ['url' => 'https://orcid.org/'.$secondId], new \DateTimeImmutable('+1 day'));
        self::assertFalse($second->isPublic());
        self::assertNull($manager->findByIdFor($profile, $first->getId()));
        self::assertCount(1, $manager->evidenceFor($profile));
        self::assertSame([], $manager->publicFor($profile));
    }

    /** @return array{Profile,User,ProfileVerificationManager} */
    private function fixture(): array
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $user = (new User())->setEmail('orcid-owner@example.org')->setPassword('unused')->setVerified(true);
        $profile = new Profile('per_orcid_person', ProfileType::Person, 'orcid-person');
        $draft = (new ProfileDraftFactory())->create(ProfileType::Person, 'orcid-person', 'ORCID Person');
        $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
        $em->persist($user);
        $em->persist($profile);
        $em->flush();
        return [$profile, $user, self::getContainer()->get(ProfileVerificationManager::class)];
    }

    private function oauth(MockHttpClient $http, ProfileVerificationManager $manager): VerificationOAuth
    {
        return new VerificationOAuth(new VerificationProviderConfig('https://profiles.example', orcidClientId: 'orcid-client', orcidClientSecret: 'PRIVATE_ORCID_SECRET'), new VerificationOAuthHttp($http), new LinkedInIdTokenValidator(), $manager);
    }

    private function tokens(array $replacement = []): array
    {
        return array_replace([
            'access_token' => 'PRIVATE_ORCID_TOKEN', 'refresh_token' => 'PRIVATE_ORCID_REFRESH', 'token_type' => 'bearer',
            'scope' => '/authenticate', 'orcid' => '0000-0002-1825-0097', 'name' => 'PRIVATE_ORCID_NAME', 'email' => 'PRIVATE_ORCID_EMAIL@example.org',
        ], $replacement);
    }
}
