<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ProfileVerificationManager;
use App\Service\VerificationDnsResolver;
use App\Service\VerificationNetworkException;
use App\Service\VerificationSafeHttp;
use App\Service\WebsiteVerification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class VerificationSafeHttpTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testOnlyPublicInternetAddressesAreAllowed(string $address, bool $public): void
    {
        self::assertSame($public, VerificationSafeHttp::publicAddress($address));
    }

    public static function addresses(): array
    {
        return array_map(static fn ($ip): array => [$ip, false], [
            '0.0.0.0', '10.2.3.4', '100.64.0.1', '127.1.2.3', '169.254.169.254', '172.20.1.1',
            '192.0.0.9', '192.0.2.1', '192.168.1.1', '192.88.99.1', '198.18.0.1', '198.51.100.1',
            '203.0.113.1', '224.0.0.1', '255.255.255.255', '::', '::1', '::ffff:127.0.0.1',
            'fc00::1', 'fe80::1', 'ff02::1', '64:ff9b::a00:1', '2001::1', '2001:db8::1', '2002:7f00:1::1', '3fff::1', 'not-an-ip',
        ]) + [100 => ['8.8.8.8', true], 101 => ['1.1.1.1', true], 102 => ['2606:4700:4700::1111', true], 103 => ['2001:4860:4860::8888', true]];
    }

    #[DataProvider('invalidUrls')]
    public function testUnsafeUrlFormsAreRejectedBeforeDns(string $url): void
    {
        $dns = new class extends VerificationDnsResolver { public function addresses(string $host): array { throw new \LogicException('Unsafe URLs must not reach DNS.'); } };
        $client = new VerificationSafeHttp(new MockHttpClient(), $dns);
        $this->expectException(\InvalidArgumentException::class);
        $client->html($url);
    }

    public static function invalidUrls(): array
    {
        return array_map(static fn ($url): array => [$url], [
            'http://example.org/', 'file:///etc/passwd', 'https://127.0.0.1/', 'https://[::1]/',
            'https://2130706433/', 'https://0177.0.0.1/', 'https://user@example.org/', 'https://user:pass@example.org/',
            'https://example.org:8443/', 'https://localhost/', 'https://host.local/', 'https://host.internal/',
            "https://example.org/\r\nHost:internal", 'https://example.org\\@internal/',
        ]);
    }

    public function testResolvedAddressIsPinnedAndNoProxyOrAutomaticRedirectIsUsed(): void
    {
        $dns = $this->resolver(['website.example.org' => ['8.8.8.8']]);
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://website.example.org/profile', $url);
            self::assertSame(['website.example.org' => '8.8.8.8'], $options['resolve']);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame('*', $options['no_proxy']);
            self::assertTrue($options['verify_peer']);
            self::assertTrue($options['verify_host']);
            return new MockResponse('<a href="https://profiles.example/alex" rel="me">Alex</a>', ['response_headers' => ['content-type: text/html']]);
        });
        $result = (new VerificationSafeHttp($http, $dns))->html('https://website.example.org/profile#fragment');
        self::assertSame('https://website.example.org/profile', $result['url']);
        self::assertStringContainsString('rel="me"', $result['html']);
    }

    public function testPrivateAddressInAnyDnsAnswerRejectsWholeRequest(): void
    {
        $http = new MockHttpClient(function (): never { throw new \LogicException('Mixed DNS answers must not be fetched.'); });
        $dns = $this->resolver(['example.org' => ['8.8.8.8', '10.0.0.1']]);
        $this->expectException(\InvalidArgumentException::class);
        (new VerificationSafeHttp($http, $dns))->html('https://example.org');
    }

    public function testRedirectDestinationIsRevalidatedBeforeNextFetch(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;
            self::assertSame(1, $calls);
            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: https://internal.example.org/secret']]);
        });
        $dns = $this->resolver(['example.org' => ['8.8.8.8'], 'internal.example.org' => ['169.254.169.254']]);
        $this->expectException(\InvalidArgumentException::class);
        (new VerificationSafeHttp($http, $dns))->html('https://example.org');
    }

    public function testRelativeRedirectsAndResponseBodyLimit(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function (string $method, string $url) use (&$calls): MockResponse {
            if (++$calls === 1) return new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: ../profile']]);
            self::assertSame('https://example.org/profile', $url);
            return new MockResponse(str_repeat('x', VerificationSafeHttp::MAX_BYTES + 1), ['response_headers' => ['content-type: text/html']]);
        });
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('larger than 1 MB');
        (new VerificationSafeHttp($http, $this->resolver(['example.org' => ['8.8.8.8']])))->html('https://example.org/a/start');
    }

    #[DataProvider('unavailableResponses')]
    public function testWebsiteOutagesHaveSafeSpecificDiagnostics(int $status, string $diagnostic): void
    {
        $response = new MockResponse('PRIVATE_PAGE_ERROR_BODY', ['http_code' => $status]);
        $http = $this->recordingClient($response);
        try {
            (new VerificationSafeHttp($http, $this->resolver(['example.org' => ['8.8.8.8']])))->html('https://example.org/private-query?token=PRIVATE_QUERY');
            self::fail('Unavailable websites must not create evidence.');
        } catch (VerificationNetworkException $error) {
            self::assertSame($diagnostic, $error->diagnostic());
            self::assertStringNotContainsString('PRIVATE_', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertTrue($http->lastResponse?->getInfo('canceled'));
        }
    }

    public static function unavailableResponses(): array
    {
        return [
            [401, 'website.access_denied'], [403, 'website.access_denied'],
            [408, 'website.timeout'], [425, 'website.unavailable'],
            [429, 'website.rate_limited'], [500, 'website.unavailable'], [503, 'website.unavailable'],
        ];
    }

    public function testTransportFailureWhileStartingRequestIsSanitized(): void
    {
        foreach ([new TransportException('PRIVATE_TRANSPORT_ERROR'), new TimeoutException('PRIVATE_TIMEOUT_ERROR')] as $failure) {
            $http = new MockHttpClient(static function () use ($failure): never { throw $failure; });
            try {
                (new VerificationSafeHttp($http, $this->resolver(['example.org' => ['8.8.8.8']])))->html('https://example.org');
                self::fail('A failed request cannot produce website evidence.');
            } catch (VerificationNetworkException $error) {
                self::assertSame($failure instanceof TimeoutException ? 'website.timeout' : 'website.request_failed', $error->diagnostic());
                self::assertStringNotContainsString('PRIVATE_', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
    }

    public function testTransportFailureWhileReadingHeadersIsSanitized(): void
    {
        $response = new MockResponse('', ['error' => 'PRIVATE_CERTIFICATE_DETAILS']);
        $http = $this->recordingClient($response);
        try {
            (new VerificationSafeHttp($http, $this->resolver(['example.org' => ['8.8.8.8']])))->html('https://example.org');
            self::fail('A TLS failure cannot produce website evidence.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('website.request_failed', $error->diagnostic());
            self::assertStringNotContainsString('PRIVATE_', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertTrue($http->lastResponse?->getInfo('canceled'));
        }
    }

    public function testBodyTimeoutIsSanitizedAndCancelsResponse(): void
    {
        $body = static function (): \Generator { yield '<html>'; yield ''; yield '</html>'; };
        $response = new MockResponse($body(), ['response_headers' => ['content-type: text/html']]);
        $http = $this->recordingClient($response);
        try {
            (new VerificationSafeHttp($http, $this->resolver(['example.org' => ['8.8.8.8']])))->html('https://example.org');
            self::fail('An incomplete page cannot produce website evidence.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('website.timeout', $error->diagnostic());
            self::assertTrue($http->lastResponse?->getInfo('canceled'));
        }
    }

    public function testBacklinkMustBeActualHtmlLinkWithExactProfileAddress(): void
    {
        // Parsing does not access the manager; keep this a network-free unit test.
        $proofs = (new \ReflectionClass(ProfileVerificationManager::class))->newInstanceWithoutConstructor();
        $service = new WebsiteVerification(new VerificationSafeHttp(new MockHttpClient(), new VerificationDnsResolver()), $proofs, 'https://profiles.example');
        $expected = 'https://profiles.example/alex';
        foreach (['<a rel="external me" href="'.$expected.'">Alex</a>', '<link href="'.$expected.'/" rel="ME">'] as $html) self::assertTrue($service->hasBacklink($html, $expected));
        foreach ([
            '<a href="'.$expected.'">Alex</a>', '<a rel="notme" href="'.$expected.'">Alex</a>',
            '<a rel="me" href="'.$expected.'?forged=1">Alex</a>', '<a rel="me" href="https://profiles.example.evil.org/alex">Alex</a>',
            '<script>const text = \'<a rel="me" href="'.$expected.'">Alex</a>\';</script>',
            '<!-- <a rel="me" href="'.$expected.'">Alex</a> -->', '<iframe src="'.$expected.'" rel="me"></iframe>',
            '<base href="https://profiles.example"><a rel="me" href="/alex">Alex</a>',
            '<template><a rel="me" href="'.$expected.'">Alex</a></template>',
            '<template><link rel="me" href="'.$expected.'"></template>',
            '<object><a rel="me" href="'.$expected.'">Alex</a></object>',
            '<textarea><a rel="me" href="'.$expected.'">Alex</a></textarea>',
        ] as $html) self::assertFalse($service->hasBacklink($html, $expected), $html);
    }

    public function testDomainNormalizationDoesNotAcceptUrlsPortsOrWildcardClaims(): void
    {
        $dns = new VerificationDnsResolver();
        self::assertSame('example.org', $dns->domain(' EXAMPLE.ORG. '));
        foreach (['*.example.org', 'https://example.org', 'example.org/path', 'example.org:443', '127.0.0.1', '-bad.example.org'] as $domain) {
            try { $dns->domain($domain); self::fail('Invalid domain accepted: '.$domain); }
            catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
    }

    public function testDnsAliasesAreFollowedWithABoundedQueryCount(): void
    {
        $dns = new class extends VerificationDnsResolver {
            public array $queries = [];
            protected function records(string $host, int $type): array
            {
                $this->queries[] = $host;
                return match ($host) {
                    'site.example.org' => [['type' => 'CNAME', 'target' => 'edge.example.net.']],
                    'edge.example.net' => [['type' => 'A', 'ip' => '8.8.8.8'], ['type' => 'AAAA', 'ipv6' => '2606:4700:4700::1111']],
                    default => [['type' => 'CNAME', 'target' => 'next.'.$host]],
                };
            }
        };
        self::assertSame(['8.8.8.8', '2606:4700:4700::1111'], $dns->addresses('site.example.org'));
        self::assertCount(2, $dns->queries);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too many DNS aliases');
        $dns->addresses('loop.example.org');
    }

    private function recordingClient(MockResponse $response): MockHttpClient
    {
        return new class($response) extends MockHttpClient {
            public ?ResponseInterface $lastResponse = null;
            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return $this->lastResponse = parent::request($method, $url, $options);
            }
        };
    }

    private function resolver(array $answers): VerificationDnsResolver
    {
        return new class($answers) extends VerificationDnsResolver {
            public function __construct(private array $answers) {}
            public function addresses(string $host): array { return $this->answers[$host] ?? []; }
        };
    }
}
