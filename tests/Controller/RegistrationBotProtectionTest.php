<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Real registration requests, isolated persistence, and a mocked provider. */
final class RegistrationBotProtectionTest extends WebTestCase
{
    private const SITE_KEY = '0x4AAAAAAAAPUBLIC12345';
    private const SECRET_KEY = '0x4AAAAAAASECRET12345';
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('The isolated registration tests require pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-challenge-');
        if ($path === false) throw new \RuntimeException('Could not create the isolated test database.');
        $this->databasePath = $path;
        foreach ([
            'DATABASE_URL' => 'sqlite:///'. $path,
            'APP_BASE_URL' => 'https://profiles.example',
            'MAILER_DSN' => 'null://null',
            'MAILER_FROM' => '',
            'OPENPROFILE_SUPPORT_EMAIL' => 'support@profiles.example',
            'OPENPROFILE_INSTANCE_NAME' => 'Example Profiles',
            'OPENPROFILE_TURNSTILE_ENABLED' => '1',
            'OPENPROFILE_TURNSTILE_SITE_KEY' => self::SITE_KEY,
            'OPENPROFILE_TURNSTILE_SECRET_KEY' => self::SECRET_KEY,
        ] as $key => $value) {
            $this->previousEnvironment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $this->setEnvironment($key, $value);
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

    public function testValidChallengeCreatesTheAccountAndSendsItsConfirmation(): void
    {
        $http = new MockHttpClient($this->response());
        $client = $this->client($http);
        $values = $this->formValues($client);
        self::assertSelectorExists('[data-registration-turnstile][data-site-key="'.self::SITE_KEY.'"][data-action="register"]');
        self::assertSelectorExists('[data-registration-turnstile] [data-turnstile-widget]');
        self::assertSelectorTextNotContains('#register-form', 'Protected by Cloudflare Turnstile');
        self::assertSelectorTextNotContains('#register-form', 'Privacy details');
        self::assertSelectorNotExists('#registration-terms');
        self::assertSelectorExists('#register-form button[type="submit"][disabled]');
        self::assertStringNotContainsString(self::SECRET_KEY, $client->getResponse()->getContent());
        $values['cf-turnstile-response'] = $this->token();
        $client->request('POST', '/register', $values);

        self::assertResponseRedirects('/login');
        $this->assertAccountCount(1);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailAddressContains($email, 'To', $values['registration']['email']);
        self::assertSame('support@profiles.example', $email->getFrom()[0]->getAddress());
        self::assertSame('Example Profiles', $email->getFrom()[0]->getName());
        self::assertSame(1, $http->getRequestsCount());
        self::assertFalse($client->getRequest()->request->has('cf-turnstile-response'));
    }

    #[DataProvider('malformedTokens')]
    public function testMissingOrMalformedChallengeCannotCreateAnAccountOrSendMail(mixed $token): void
    {
        $http = new MockHttpClient();
        $client = $this->client($http);
        $values = $this->formValues($client);
        if ($token !== null) $values['cf-turnstile-response'] = $token;
        $client->request('POST', '/register', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.registration-response', 'Please complete the security check and try again.');
        self::assertSelectorExists('input[name="registration[handle]"][value="'.$values['registration']['handle'].'"]');
        self::assertSelectorExists('input[name="registration[email]"][value="'.$values['registration']['email'].'"]');
        $this->assertAccountCount(0);
        self::assertEmailCount(0);
        self::assertSame(0, $http->getRequestsCount());
    }

    public static function malformedTokens(): array
    {
        return ['missing' => [null], 'empty' => [''], 'array' => [['not', 'a', 'token']], 'oversized' => [str_repeat('t', 2049)], 'dummy' => ['XXXX.DUMMY.TOKEN.XXXX']];
    }

    #[DataProvider('failedResponses')]
    public function testRejectedOrUnavailableProviderCannotCreateAnAccountOrSendMail(string $failure, string $message): void
    {
        $response = match ($failure) {
            'timeout' => new MockResponse((static function (): \Generator { yield ''; })()),
            'wrong host' => $this->response(['hostname' => 'attacker.example']),
            'wrong action' => $this->response(['action' => 'login']),
            'expired' => $this->response(['challenge_ts' => gmdate('c', time() - 600)]),
            default => $this->response(['success' => false, 'error-codes' => ['invalid-input-response'], 'detail' => 'PRIVATE_PROVIDER_FAILURE']),
        };
        $http = new MockHttpClient($response);
        $client = $this->client($http);
        $values = $this->formValues($client);
        $values['cf-turnstile-response'] = $this->token();
        $client->request('POST', '/register', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.registration-response', $message);
        self::assertStringNotContainsString('PRIVATE_PROVIDER_FAILURE', $client->getResponse()->getContent());
        $this->assertAccountCount(0);
        self::assertEmailCount(0);
        self::assertSame(1, $http->getRequestsCount());
    }

    public static function failedResponses(): array
    {
        return [
            ['invalid', 'The security check could not be verified. Please try again.'],
            ['timeout', 'The security check is temporarily unavailable. Please try again later.'],
            ['wrong host', 'The security check could not be verified. Please try again.'],
            ['wrong action', 'The security check could not be verified. Please try again.'],
            ['expired', 'The security check expired or was already used. Please try again.'],
        ];
    }

    public function testReplayCannotCreateAnotherAccountEvenWhenTheProviderWouldAcceptIt(): void
    {
        $http = new MockHttpClient(fn (): MockResponse => $this->response());
        $client = $this->client($http);
        $token = $this->token();
        $first = $this->formValues($client);
        $first['cf-turnstile-response'] = $token;
        $client->request('POST', '/register', $first);
        self::assertResponseRedirects('/login');
        self::assertEmailCount(1);

        $second = $this->formValues($client);
        $second['cf-turnstile-response'] = $token;
        $client->request('POST', '/register', $second);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.registration-response', 'The security check expired or was already used. Please try again.');
        $this->assertAccountCount(1);
        self::assertEmailCount(0);
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testInvalidCsrfAndInvalidFormNeverContactTheProviderOrConsumeItsToken(): void
    {
        $http = new MockHttpClient($this->response());
        $client = $this->client($http);
        $values = $this->formValues($client);
        $values['cf-turnstile-response'] = $this->token();
        $invalidCsrf = $values;
        $invalidCsrf['registration']['_token'] = 'forged-token';
        $client->request('POST', '/register', $invalidCsrf);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $http->getRequestsCount());
        $this->assertAccountCount(0);
        self::assertEmailCount(0);

        $invalidForm = $values;
        $invalidForm['registration']['plainPassword'] = 'short';
        $client->request('POST', '/register', $invalidForm);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $http->getRequestsCount());
        $this->assertAccountCount(0);
        self::assertEmailCount(0);

        $client->request('POST', '/register', $values);
        self::assertResponseRedirects('/login');
        $this->assertAccountCount(1);
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testEnabledMissingConfigurationFailsClosed(): void
    {
        $this->setEnvironment('OPENPROFILE_TURNSTILE_SECRET_KEY', '');
        $http = new MockHttpClient();
        $client = $this->client($http);
        $values = $this->formValues($client);
        self::assertSelectorNotExists('[data-registration-turnstile]');
        self::assertSelectorTextContains('.registration-response', 'Registration is temporarily unavailable');
        $values['cf-turnstile-response'] = $this->token();
        $client->request('POST', '/register', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.registration-response', 'The security check is temporarily unavailable. Please try again later.');
        $this->assertAccountCount(0);
        self::assertEmailCount(0);
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testDisabledProtectionPreservesTheExistingRegistrationFlow(): void
    {
        $this->setEnvironment('OPENPROFILE_TURNSTILE_ENABLED', '0');
        $http = new MockHttpClient();
        $client = $this->client($http);
        $values = $this->formValues($client);
        self::assertSelectorNotExists('[data-registration-turnstile]');
        self::assertSelectorNotExists('#register-form button[type="submit"][disabled]');
        self::assertStringNotContainsString('challenges.cloudflare.com', $client->getResponse()->getContent());
        $client->request('POST', '/register', $values);

        self::assertResponseRedirects('/login');
        $this->assertAccountCount(1);
        self::assertEmailCount(1);
        self::assertSame(0, $http->getRequestsCount());
    }

    private function client(MockHttpClient $http): KernelBrowser
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::1']);
        $client->disableReboot();
        self::getContainer()->set('app.turnstile.http_client', $http);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        return $client;
    }

    private function formValues(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', '/register');
        self::assertResponseIsSuccessful();
        $identifier = 'challenge-'.bin2hex(random_bytes(6));
        return $crawler->filter('#register-form')->form([
            'registration[handle]' => $identifier,
            'registration[email]' => $identifier.'@example.org',
            'registration[plainPassword]' => 'Safe registration password 123',
        ])->getPhpValues();
    }

    private function assertAccountCount(int $expected): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([User::class, Profile::class, ProfileMembership::class] as $entity) {
            self::assertSame($expected, $em->getRepository($entity)->count([]));
        }
    }

    private function response(array $changes = []): MockResponse
    {
        return new MockResponse(json_encode(array_replace([
            'success' => true, 'hostname' => 'profiles.example', 'action' => 'register', 'challenge_ts' => gmdate('c'),
        ], $changes), JSON_THROW_ON_ERROR));
    }

    private function token(): string
    {
        return 'challenge-'.bin2hex(random_bytes(24));
    }

    private function setEnvironment(string $key, string $value): void
    {
        $_SERVER[$key] = $_ENV[$key] = $value;
        putenv($key.'='.$value);
    }
}
