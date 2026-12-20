<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Passkey;
use App\Entity\User;
use App\Security\PasskeyService;
use App\Tests\Fixtures\PasskeyAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class PasskeyTest extends WebTestCase
{
    private const PASSWORD = 'example-test-password';
    private const ORIGIN = 'https://profiles.example';
    private KernelBrowser $client;
    private User $user;
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('Requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $this->databasePath = tempnam(sys_get_temp_dir(), 'openprofile-passkey-');
        foreach (['DATABASE_URL' => 'sqlite:///'.$this->databasePath, 'APP_BASE_URL' => self::ORIGIN] as $key => $value) {
            $this->previousEnvironment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }
        $this->client = self::createClient([], [
            'HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'HTTP_ORIGIN' => self::ORIGIN,
            'REMOTE_ADDR' => '2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::1',
        ]);
        $em = $this->em();
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $this->user = (new User())->setEmail('owner@example.org')->setVerified(true)
            ->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
        $em->persist($this->user);
        $em->flush();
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

    public function testPasswordlessLoginUpdatesUsageAndRemovalRevokesTheKey(): void
    {
        $device = $this->register();
        [$token, $options] = $this->startLogin();
        self::assertSame('profiles.example', $options['rpId']);
        self::assertSame([], $options['allowCredentials']);
        self::assertSame('required', $options['userVerification']);
        self::assertArrayNotHasKey('user', $options);
        self::assertSame('/app', $this->signIn($token, $device->assertion($options))['next']);
        $page = $this->client->request('GET', '/account/passkeys');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#passkeys', 'Last used');
        self::assertSelectorTextContains('#passkeys', 'Test key');
        self::assertStringNotContainsString('credentialPublicKey', $this->client->getResponse()->getContent());
        $form = $page->filter('.passkey-list form')->form(['current_password' => 'incorrect']);
        $this->client->submit($form);
        self::assertResponseRedirects('/account/passkeys', 303);
        self::assertSame(1, $this->em()->getRepository(Passkey::class)->count([]));
        $form['current_password'] = self::PASSWORD;
        $this->client->submit($form);
        self::assertResponseRedirects('/account/passkeys', 303);
        self::assertSame(0, $this->em()->getRepository(Passkey::class)->count([]));
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $device->assertion($options, counter: 2), 401);
        $this->client->request('GET', '/account/passkeys');
        self::assertResponseRedirects();
    }

    public function testRemovingOnePasskeyKeepsTheOtherUsable(): void
    {
        $first = $this->register();
        $token = $this->registrationToken();
        $options = $this->post('/account/passkeys/options', [
            '_token' => $token, 'current_password' => self::PASSWORD, 'label' => 'Second key',
        ]);
        self::assertCount(1, $options['excludeCredentials']);
        $second = new PasskeyAuthenticator();
        $this->post('/account/passkeys/verify', ['_token' => $token, 'credential' => $second->register($options)]);
        $page = $this->client->request('GET', '/account/passkeys');
        self::assertCount(2, $page->filter('.passkey-list li'));
        $form = $page->filterXPath('//li[strong="Test key"]/details/form')->form(['current_password' => self::PASSWORD]);
        $this->client->submit($form);
        self::assertResponseRedirects('/account/passkeys', 303);
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $first->assertion($options), 401);
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $second->assertion($options));
        $this->client->request('GET', '/account/passkeys');
        self::assertSelectorTextContains('.passkey-list', 'Second key');
        self::assertSelectorNotExists('.passkey-list li:nth-child(2)');
    }

    public function testUnverifiedAccountsCannotEnroll(): void
    {
        $this->user->setVerified(false);
        $this->em()->flush();
        $this->client->loginUser($this->user);
        $this->client->request('GET', '/account/passkeys');
        self::assertSelectorTextContains('#passkeys', 'Confirm your sign-in email');
        self::assertSelectorNotExists('[data-passkey="register"]');
        $this->post('/account/passkeys/options', ['current_password' => self::PASSWORD], 403);
    }

    public function testOriginCsrfAndPasswordAreRequired(): void
    {
        $this->client->request('POST', '/account/passkeys/options');
        self::assertResponseRedirects();
        $this->client->loginUser($this->user);
        $token = $this->registrationToken();
        $params = ['_token' => $token, 'label' => 'Test key', 'current_password' => self::PASSWORD];
        $this->client->request('POST', '/account/passkeys/options', $params, [], ['HTTP_ORIGIN' => 'https://other.example']);
        self::assertResponseStatusCodeSame(403);
        $this->post('/account/passkeys/options', ['_token' => 'invalid'] + $params, 403);
        $this->post('/account/passkeys/options', ['current_password' => 'wrong'] + $params, 403);
        $this->post('/account/passkeys/options', ['label' => '🔑'] + $params, 422);
        $this->post('/account/passkeys/verify', ['_token' => $token, 'credential' => '{}'], 422);
        self::assertSame(0, $this->em()->getRepository(Passkey::class)->count([]));
        $this->client->restart();
        $this->post('/login/passkey/options', ['_token' => 'invalid'], 403);
        $this->post('/login/passkey/verify', ['_token' => 'invalid'], 403);
    }

    public function testInvalidAssertionsAndReplaysNeverAuthenticate(): void
    {
        $device = $this->register();
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $device->assertion($options, origin: 'https://sub.profiles.example'), 401);
        $this->signIn($token, $device->assertion($options), 401);
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $device->assertion($options, flags: 1), 401);
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $device->assertion($options, handle: 'YWJj'), 401);
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $device->assertion(['rpId' => 'wrong.example'] + $options), 401);
        [$token, $options] = $this->startLogin();
        $bad = json_decode($device->assertion($options), true, flags: JSON_THROW_ON_ERROR);
        $bad['response']['signature'] = 'AAAA';
        $this->signIn($token, json_encode($bad, JSON_THROW_ON_ERROR), 401);
        [$token, $options] = $this->startLogin();
        $valid = $device->assertion($options);
        $this->signIn($token, $valid);
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $valid, 401);
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $device->assertion($options, counter: 1), 401);
        $this->client->request('GET', '/account/passkeys');
        self::assertResponseRedirects();
    }

    public function testRegistrationIsBoundToOneAccountAndExpires(): void
    {
        $service = self::getContainer()->get(PasskeyService::class);
        $session = new Session(new MockArraySessionStorage());
        $device = new PasskeyAuthenticator();
        $start = fn () => json_decode($service->beginRegistration($session, $this->user, 'Test'), true, flags: JSON_THROW_ON_ERROR);
        $response = $device->register($start());
        $other = (new User())->setEmail('other@example.org')->setVerified(true);
        self::assertNull($service->finishRegistration($session, $other, $response));
        self::assertNull($service->finishRegistration($session, $this->user, $response));
        $response = $device->register($start());
        $pending = $session->get('_openprofile_passkey');
        $pending['expires'] = time() - 1;
        $session->set('_openprofile_passkey', $pending);
        self::assertNull($service->finishRegistration($session, $this->user, $response));
        $response = $device->register($start());
        $this->user->invalidateSessions();
        self::assertNull($service->finishRegistration($session, $this->user, $response));
    }

    public function testPasskeyDoesNotSkipTwoFactorOrAllowSuspendedUsers(): void
    {
        $device = $this->register();
        $em = $this->em();
        $user = $em->find(User::class, $this->user->getId());
        $user->enableTwoFactor('test-only', [], 0);
        $em->flush();
        [$token, $options] = $this->startLogin();
        self::assertSame('/account/two-factor/challenge', $this->signIn($token, $device->assertion($options))['next']);
        $this->client->request('GET', '/account/passkeys');
        self::assertResponseRedirects('/account/two-factor/challenge', 303);
        $em = $this->em();
        $em->find(User::class, $this->user->getId())->setSuspended(true);
        $em->flush();
        [$token, $options] = $this->startLogin();
        $this->signIn($token, $device->assertion($options, counter: 2), 401);
    }

    private function em(): EntityManagerInterface { return self::getContainer()->get(EntityManagerInterface::class); }

    private function registrationToken(): string
    {
        $page = $this->client->request('GET', '/account/passkeys');
        self::assertResponseIsSuccessful();
        return $page->filter('[data-passkey="register"] input[name="_token"]')->attr('value');
    }

    private function register(): PasskeyAuthenticator
    {
        $this->client->loginUser($this->user);
        $token = $this->registrationToken();
        $options = $this->post('/account/passkeys/options', ['_token' => $token, 'current_password' => self::PASSWORD, 'label' => 'Test key']);
        self::assertSame('required', $options['authenticatorSelection']['residentKey']);
        self::assertSame('required', $options['authenticatorSelection']['userVerification']);
        self::assertSame('profiles.example', $options['rp']['id']);
        $device = new PasskeyAuthenticator();
        $result = $this->post('/account/passkeys/verify', ['_token' => $token, 'credential' => $device->register($options)]);
        self::assertSame('/account/passkeys', $result['next']);
        return $device;
    }

    private function startLogin(): array
    {
        $this->client->restart();
        $page = $this->client->request('GET', '/login');
        $token = $page->filter('[data-passkey="login"]')->attr('data-token');
        return [$token, $this->post('/login/passkey/options', ['_token' => $token])];
    }

    private function signIn(string $token, string $credential, int $status = 200): array
    {
        return $this->post('/login/passkey/verify', ['_token' => $token, 'credential' => $credential], $status);
    }

    private function post(string $path, array $params, int $status = 200): array
    {
        $this->client->request('POST', $path, $params);
        self::assertResponseStatusCodeSame($status);
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control', ''));
        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
