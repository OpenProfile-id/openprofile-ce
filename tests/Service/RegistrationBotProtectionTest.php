<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\RegistrationBotProtection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class RegistrationBotProtectionTest extends TestCase
{
    private const SITE_KEY = '0x4AAAAAAAAPUBLIC12345';
    private const SECRET_KEY = '0x4AAAAAAASECRET12345';

    public function testDisabledProtectionDoesNotExposeAWidgetOrContactTheProvider(): void
    {
        $http = new MockHttpClient();
        $service = $this->service($http, enabled: false);
        self::assertFalse($service->isEnabled());
        self::assertSame(['enabled' => false, 'ready' => false, 'siteKey' => '', 'action' => 'register'], $service->view());
        self::assertNull($service->validate(null, $this->request()));
        self::assertSame(0, $http->getRequestsCount());
    }

    #[DataProvider('invalidConfigurations')]
    public function testEnabledInvalidConfigurationsFailClosed(string $siteKey, string $secretKey, string $baseUrl): void
    {
        $http = new MockHttpClient();
        $service = $this->service($http, siteKey: $siteKey, secretKey: $secretKey, baseUrl: $baseUrl);
        self::assertTrue($service->isEnabled());
        self::assertFalse($service->view()['ready']);
        self::assertSame('', $service->view()['siteKey']);
        self::assertSame('The security check is temporarily unavailable. Please try again later.', $service->validate('one-use-token', $this->request()));
        self::assertSame(0, $http->getRequestsCount());
    }

    public static function invalidConfigurations(): array
    {
        return [
            'no public key' => ['', self::SECRET_KEY, 'https://profiles.example'],
            'no secret' => [self::SITE_KEY, '', 'https://profiles.example'],
            'test public key' => ['1x00000000000000000000AA', self::SECRET_KEY, 'https://profiles.example'],
            'test secret' => [self::SITE_KEY, '1x0000000000000000000000000000000AA', 'https://profiles.example'],
            'failing test secret' => [self::SITE_KEY, '2x0000000000000000000000000000000AA', 'https://profiles.example'],
            'no configured origin' => [self::SITE_KEY, self::SECRET_KEY, ''],
            'origin with username' => [self::SITE_KEY, self::SECRET_KEY, 'https://user@profiles.example'],
            'origin with credentials' => [self::SITE_KEY, self::SECRET_KEY, 'https://user:password@profiles.example'],
            'non-http origin' => [self::SITE_KEY, self::SECRET_KEY, 'ftp://profiles.example'],
        ];
    }

    public function testValidChallengeUsesOnlyTheFixedEndpointAndRequiredCredentials(): void
    {
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = [$method, $url, $options];
            return $this->success();
        });
        $service = $this->service($http, baseUrl: 'https://profiles.example:8443/openprofile/');
        self::assertSame(['enabled' => true, 'ready' => true, 'siteKey' => self::SITE_KEY, 'action' => 'register'], $service->view());
        self::assertNull($service->validate('PRIVATE_VALID_TOKEN', $this->request('attacker.example')));
        [$method, $url, $options] = $seen;
        self::assertSame('POST', $method);
        self::assertSame('https://challenges.cloudflare.com/turnstile/v0/siteverify', $url);
        parse_str($options['body'], $body);
        self::assertSame(['secret' => self::SECRET_KEY, 'response' => 'PRIVATE_VALID_TOKEN'], $body);
        self::assertSame(0, $options['max_redirects']);
        self::assertSame('*', $options['no_proxy']);
        self::assertTrue($options['verify_peer']);
        self::assertTrue($options['verify_host']);
        self::assertFalse($options['buffer']);
        self::assertLessThanOrEqual(10, $options['timeout']);
        self::assertLessThanOrEqual(15, $options['max_duration']);
        self::assertStringNotContainsString(self::SECRET_KEY, json_encode($service->view()));
    }

    #[DataProvider('invalidTokens')]
    public function testMalformedInputsNeverReachCloudflare(mixed $token): void
    {
        $http = new MockHttpClient();
        self::assertSame('Please complete the security check and try again.', $this->service($http)->validate($token, $this->request()));
        self::assertSame(0, $http->getRequestsCount());
    }

    public static function invalidTokens(): array
    {
        return [
            'missing' => [null], 'empty' => [''], 'array' => [['token']], 'number' => [123],
            'long' => [str_repeat('t', 2049)], 'whitespace' => [' token '], 'control' => ["token\nvalue"],
            'binary' => ["token\x00value"], 'non-ASCII' => ['tokén'], 'public dummy token' => ['XXXX.DUMMY.TOKEN.XXXX'],
        ];
    }

    #[DataProvider('rejectedResponses')]
    public function testProviderFailuresNeverExposeProviderDetails(int $status, string $body): void
    {
        $http = new MockHttpClient(new MockResponse($body, ['http_code' => $status]));
        $error = $this->service($http)->validate('PRIVATE_VALID_TOKEN', $this->request());
        self::assertIsString($error);
        self::assertNotSame('', $error);
        self::assertStringNotContainsString('PRIVATE', $error);
        self::assertStringNotContainsString(self::SECRET_KEY, $error);
        self::assertSame(1, $http->getRequestsCount());
    }

    public static function rejectedResponses(): array
    {
        $valid = ['success' => true, 'hostname' => 'profiles.example', 'action' => 'register', 'challenge_ts' => gmdate('c')];
        $json = static fn (array $changes): string => json_encode(array_replace($valid, $changes), JSON_THROW_ON_ERROR);
        return [
            'explicit rejection' => [200, '{"success":false,"error-codes":["invalid-input-response"],"details":"PRIVATE_PROVIDER_DETAILS"}'],
            'truthy string' => [200, $json(['success' => 'true'])],
            'wrong hostname' => [200, $json(['hostname' => 'attacker.example'])],
            'missing hostname' => [200, $json(['hostname' => null])],
            'wrong action' => [200, $json(['action' => 'login'])],
            'missing action' => [200, $json(['action' => null])],
            'missing timestamp' => [200, $json(['challenge_ts' => null])],
            'non-date timestamp' => [200, $json(['challenge_ts' => 'now'])],
            'stale timestamp' => [200, $json(['challenge_ts' => gmdate('c', time() - 600)])],
            'future timestamp' => [200, $json(['challenge_ts' => gmdate('c', time() + 600)])],
            'provider expiry' => [200, '{"success":false,"error-codes":["timeout-or-duplicate"]}'],
            'invalid secret' => [200, '{"success":false,"error-codes":["invalid-input-secret"]}'],
            'malformed errors' => [200, '{"success":false,"error-codes":[{"PRIVATE":"DETAILS"}]}'],
            'redirect' => [302, 'PRIVATE_REDIRECT'],
            'unavailable' => [503, 'PRIVATE_OUTAGE'],
            'bad JSON' => [200, '{PRIVATE_BAD_JSON'],
            'list response' => [200, '[{"success":true}]'],
            'null response' => [200, 'null'],
            'oversized body' => [200, str_repeat('PRIVATE', 3000)],
        ];
    }

    public function testReplayIsReservedLocallyBeforeTheProviderCanAcceptItTwice(): void
    {
        $http = new MockHttpClient(fn (): MockResponse => $this->success());
        $storage = new InMemoryStorage();
        $first = $this->service($http, storage: $storage);
        $second = $this->service($http, storage: $storage);
        self::assertNull($first->validate('one-use-token', $this->request()));
        self::assertSame('The security check expired or was already used. Please try again.', $second->validate('one-use-token', $this->request(ip: '192.0.2.2')));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testNetworkFailureRequiresAFreshTokenAndDoesNotExposeTheException(): void
    {
        $http = new MockHttpClient(new MockResponse((static function (): \Generator {
            yield new \RuntimeException('PRIVATE_TRANSPORT_SECRET');
        })()));
        $service = $this->service($http);
        self::assertSame('The security check is temporarily unavailable. Please try again later.', $service->validate('failed-token', $this->request()));
        self::assertSame('The security check expired or was already used. Please try again.', $service->validate('failed-token', $this->request()));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testProviderTimeoutFailsClosed(): void
    {
        $http = new MockHttpClient(new MockResponse((static function (): \Generator { yield ''; })()));
        self::assertSame('The security check is temporarily unavailable. Please try again later.', $this->service($http)->validate('timeout-token', $this->request()));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testAttemptLimitStopsRequestsBeforeNewTokenEntriesAndAllowsAnotherClient(): void
    {
        $http = new MockHttpClient(fn (): MockResponse => $this->success());
        $service = $this->service($http);
        for ($i = 0; $i < 30; ++$i) self::assertNull($service->validate('token-'.$i, $this->request()));
        self::assertSame('Too many security checks. Please wait 15 minutes before trying again.', $service->validate('token-30', $this->request()));
        self::assertSame(30, $http->getRequestsCount());
        self::assertNull($service->validate('token-30', $this->request(ip: '192.0.2.2')));
        self::assertSame(31, $http->getRequestsCount());
    }

    private function service(MockHttpClient $http, bool $enabled = true, string $siteKey = self::SITE_KEY, string $secretKey = self::SECRET_KEY, string $baseUrl = 'https://profiles.example', ?InMemoryStorage $storage = null): RegistrationBotProtection
    {
        $storage ??= new InMemoryStorage();
        $locks = new LockFactory(new FlockStore());
        return new RegistrationBotProtection($enabled, $siteKey, $secretKey, $baseUrl, $http,
            new RateLimiterFactory(['id' => 'challenge-ip', 'policy' => 'fixed_window', 'limit' => 30, 'interval' => '15 minutes'], $storage, $locks),
            new RateLimiterFactory(['id' => 'challenge-token', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '10 minutes'], $storage, $locks),
        );
    }

    private function request(string $host = 'profiles.example', string $ip = '192.0.2.1'): Request
    {
        return Request::create('https://'.$host.'/register', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
    }

    private function success(): MockResponse
    {
        return new MockResponse(json_encode(['success' => true, 'hostname' => 'profiles.example', 'action' => 'register', 'challenge_ts' => gmdate('c')], JSON_THROW_ON_ERROR));
    }
}
