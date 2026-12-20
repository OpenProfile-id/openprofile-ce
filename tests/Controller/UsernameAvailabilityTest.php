<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileHandle;
use App\Entity\User;
use App\Enum\ProfileType;
use App\Service\HandlePolicy;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class UsernameAvailabilityTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];
    private string $clientIp;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        }
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-availability-');
        if ($path === false) throw new \RuntimeException('Could not create the isolated test database.');
        $this->databasePath = $path;
        $this->clientIp = '2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::36';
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

    public function testAnonymousLookupNormalizesTheNameAndDoesNotReserveIt(): void
    {
        $client = $this->client();
        foreach (['  New-Name  ' => 'new-name', str_repeat('a', 30) => str_repeat('a', 30)] as $entered => $normalized) {
            $this->request($client, $entered);
            self::assertResponseIsSuccessful();
            self::assertSame([
                'username' => $normalized,
                'available' => true,
                'status' => 'available',
                'message' => 'This username is available.',
            ], $this->json($client));
            $this->assertUncachedPublicResponse($client);
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([User::class, Profile::class, ProfileHandle::class] as $entity) self::assertSame(0, $em->getRepository($entity)->count([]));
        self::assertSame([], $client->getResponse()->headers->getCookies(), 'A public check does not need to start a session.');
    }

    public function testCurrentPrivateHistoricalAndDeletedClaimsAllReturnTheSameTakenResult(): void
    {
        $client = $this->client();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $public = (new Profile('per_availability_public', ProfileType::Person, 'public-person'))->setPublishedData(['displayName' => 'Public person']);
        $private = (new Profile('per_availability_private', ProfileType::Person, 'private-person'))->setDraftData(['email' => 'PRIVATE_ACCOUNT_CANARY@example.org']);
        $renamed = (new Profile('org_availability_renamed', ProfileType::Organization, 'former-name'))->setHandle('current-name');
        $deleted = new Profile('per_availability_deleted', ProfileType::Person, 'deleted-person');
        $deleted->softDelete();
        foreach ([$public, $private, $renamed, $deleted] as $profile) $em->persist($profile);
        $em->flush();
        $before = $em->getConnection()->fetchAllAssociative('SELECT * FROM profile ORDER BY id');

        foreach (['public-person', 'private-person', 'former-name', 'current-name', 'deleted-person'] as $name) {
            $this->request($client, $name);
            self::assertResponseIsSuccessful();
            self::assertSame([
                'username' => $name,
                'available' => false,
                'status' => 'taken',
                'message' => 'This username is already in use.',
            ], $this->json($client));
            $this->assertUncachedPublicResponse($client);
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame($before, $em->getConnection()->fetchAllAssociative('SELECT * FROM profile ORDER BY id'));
        self::assertSame(5, $em->getRepository(ProfileHandle::class)->count([]));
        self::assertSame(0, $em->getRepository(User::class)->count([]));
    }

    public function testTheCentralReservedListAndSyntaxRulesApplyWithoutAProfileLookup(): void
    {
        $client = $this->client();
        $policy = self::getContainer()->get(HandlePolicy::class);
        // Even when the registry is unavailable, local policy errors remain clear.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('DROP TABLE profile_handle');
        foreach ($policy->reservedNames() as $name) {
            $this->request($client, strtoupper($name));
            self::assertResponseIsSuccessful();
            $data = $this->json($client);
            self::assertSame($name, $data['username']);
            self::assertSame('reserved', $data['status']);
            self::assertFalse($data['available']);
            self::assertSame($policy->error($name), $data['message']);
        }
        foreach (['xy', '-invalid', 'invalid-', 'two words', 'nörä', str_repeat('a', 31)] as $name) {
            $this->request($client, $name);
            self::assertResponseIsSuccessful();
            self::assertSame('invalid', $this->json($client)['status']);
            self::assertFalse($this->json($client)['available']);
            self::assertSame($policy->error($name), $this->json($client)['message']);
        }
        $this->assertUncachedPublicResponse($client);
    }

    public function testMalformedAndOversizedQueriesHaveBoundedSafeResponses(): void
    {
        $client = $this->client();
        foreach (['', '?username=', '?username%5B%5D=valid-name', '?username%5Bnested%5D=valid-name', '?username=%FF', '?username='.str_repeat('a', 129)] as $query) {
            $client->request('GET', '/site/username-availability'.$query);
            self::assertResponseIsSuccessful();
            $data = $this->json($client);
            self::assertSame('', $data['username']);
            self::assertSame('invalid', $data['status']);
            self::assertFalse($data['available']);
            self::assertLessThan(400, strlen($client->getResponse()->getContent()));
            $this->assertUncachedPublicResponse($client);
        }
    }

    public function testRateLimitIsPerClientAndDoesNotSpendTheRegistrationQuota(): void
    {
        $client = $this->client();
        $client->disableReboot();
        $this->request($client, 'first-name');
        self::assertResponseIsSuccessful();
        $key = 'ip:'.hash('sha256', $this->clientIp);
        self::assertTrue(self::getContainer()->get('limiter.username_availability')->create($key)->consume(119)->isAccepted());

        $this->request($client, '  Another-Name  ');
        self::assertResponseStatusCodeSame(429);
        self::assertSame('another-name', $this->json($client)['username']);
        self::assertSame('rate_limited', $this->json($client)['status']);
        self::assertNull($this->json($client)['available']);
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertLessThanOrEqual(60, (int) $client->getResponse()->headers->get('Retry-After'));
        $this->assertUncachedPublicResponse($client);
        self::assertTrue(self::getContainer()->get('limiter.account_registration')->create($key)->consume(5)->isAccepted());

        $client->setServerParameter('REMOTE_ADDR', '2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::37');
        $this->request($client, 'another-name');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json($client)['available']);
    }

    public function testRegistryFailureReturnsUnknownAvailabilityWithoutDatabaseDetails(): void
    {
        $client = $this->client();
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('DROP TABLE profile_handle');
        $this->request($client, 'new-name');
        self::assertResponseStatusCodeSame(503);
        self::assertSame([
            'username' => 'new-name',
            'available' => null,
            'status' => 'error',
            'message' => 'Username availability could not be checked. Please try again.',
        ], $this->json($client));
        foreach (['profile_handle', 'SQLSTATE', 'SELECT', 'stack'] as $detail) self::assertStringNotContainsString($detail, $client->getResponse()->getContent());
        $this->assertUncachedPublicResponse($client);
    }

    public function testTheLookupIsReadOnlyAndRegistrationRechecksANameAfterAnAvailableResult(): void
    {
        $client = $this->client();
        $client->request('POST', '/site/username-availability', ['username' => 'new-name']);
        self::assertResponseStatusCodeSame(405);
        $this->request($client, 'new-name');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json($client)['available']);

        // A live check is advisory, never a reservation. Another profile can
        // claim the name before this visitor submits the registration form.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new Profile('per_availability_competing', ProfileType::Person, 'new-name'));
        $em->flush();
        $crawler = $client->request('GET', '/register?username=new-name');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('form')->form([
            'registration[handle]' => 'new-name',
            'registration[email]' => 'new-person@example.org',
            'registration[plainPassword]' => 'Long test password 2026!',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'This OpenProfile address is already in use.');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(0, $em->getRepository(User::class)->count([]));
        self::assertSame(1, $em->getRepository(Profile::class)->count([]));
        self::assertSame(1, $em->getRepository(ProfileHandle::class)->count([]));
    }

    public function testRegistrationHasAnAccessibleLiveCheck(): void
    {
        $client = $this->client();
        foreach (['/register?username=new-name'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('script[defer][src="/assets/username-availability.js?v='.substr(hash_file('sha256', dirname(__DIR__, 2).'/public/assets/username-availability.js'), 0, 16).'"]');
            self::assertSelectorExists('form[data-username-availability="/site/username-availability"] input[data-username-input]');
            self::assertSelectorExists('form[data-username-availability] [data-username-status][role="status"][aria-live="polite"][aria-atomic="true"]');
            $crawler = $client->getCrawler();
            $statusId = $crawler->filter('[data-username-status]')->attr('id');
            self::assertNotEmpty($statusId);
            self::assertContains($statusId, preg_split('/\s+/', $crawler->filter('[data-username-input]')->attr('aria-describedby')));
        }
        self::assertSelectorExists('form[method="post"] input[name="registration[_token]"]');
        self::assertSelectorExists('input[name="registration[handle]"][value="new-name"]');
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->count([]));
    }

    private function client(): KernelBrowser
    {
        $client = self::createClient(['debug' => false], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => $this->clientIp]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        return $client;
    }

    private function request(KernelBrowser $client, string $username): void
    {
        $client->request('GET', '/site/username-availability?username='.rawurlencode($username));
    }

    private function json(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertUncachedPublicResponse(KernelBrowser $client): void
    {
        self::assertStringStartsWith('application/json', $client->getResponse()->headers->get('Content-Type', ''));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($client->getResponse()->headers->has('ETag'));
        self::assertFalse($client->getResponse()->headers->has('Last-Modified'));
        self::assertFalse($client->getResponse()->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($client->getResponse()->headers->has('Location'));
    }
}
