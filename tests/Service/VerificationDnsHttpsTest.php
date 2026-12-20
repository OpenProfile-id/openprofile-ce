<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\VerificationDnsHttps;
use App\Service\VerificationDnsMessage;
use App\Service\VerificationNetworkException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class VerificationDnsHttpsTest extends TestCase
{
    public function testFixedResolverIsBootstrappedOverVerifiedTlsWithOnlyTheDnsQuestion(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://cloudflare-dns.com/dns-query', $url);
            self::assertSame(['cloudflare-dns.com' => '1.1.1.1'], $options['resolve']);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame('*', $options['no_proxy']);
            self::assertTrue($options['verify_peer']);
            self::assertTrue($options['verify_host']);
            self::assertFalse($options['buffer']);
            self::assertSame(2.5, $options['timeout']);
            self::assertSame(2.5, $options['max_duration']);
            self::assertContains('Accept: application/dns-message', $options['normalized_headers']['accept']);
            self::assertContains('Content-Type: application/dns-message', $options['normalized_headers']['content-type']);
            self::assertSame(VerificationDnsMessage::question('website.example.org', DNS_A), $options['body']);
            self::assertStringNotContainsString('secret-value', $options['body']);
            return self::response(VerificationDnsMessageTest::packet('website.example.org', DNS_A, [[1, inet_pton('8.8.8.8')]]));
        });
        $records = (new VerificationDnsHttps($http))->query('website.example.org', DNS_A, 2.5);
        self::assertSame('8.8.8.8', $records[0]['ip']);
        self::assertSame(1, $http->getRequestsCount());
    }

    #[DataProvider('failedResponses')]
    public function testHttpFailuresDoNotBecomeDnsEvidence(int $status, string $contentType, string $body, string $diagnostic): void
    {
        $http = $this->recordingClient(new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type: '.$contentType, 'location: https://untrusted.example.org'] ]));
        try {
            (new VerificationDnsHttps($http))->query('example.org', DNS_A);
            self::fail('An unavailable or malformed DNS response must fail closed.');
        } catch (VerificationNetworkException $error) {
            self::assertSame($diagnostic, $error->diagnostic());
            self::assertStringNotContainsString('PRIVATE_', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertSame(1, $http->getRequestsCount());
            self::assertTrue($http->lastResponse?->getInfo('canceled'));
        }
    }

    public static function failedResponses(): array
    {
        return [
            [302, 'application/dns-message', 'PRIVATE_BODY', 'dns.https_unavailable'],
            [429, 'application/dns-message', 'PRIVATE_BODY', 'dns.https_unavailable'],
            [503, 'application/dns-message', 'PRIVATE_BODY', 'dns.https_unavailable'],
            [200, 'text/html', 'PRIVATE_BODY', 'dns.https_invalid_response'],
            [200, 'application/dns-message', 'PRIVATE_BODY', 'dns.https_invalid_response'],
            [200, 'application/dns-message', VerificationDnsMessageTest::packet('example.org', DNS_A, [], 0x8182), 'dns.https_rejected'],
        ];
    }

    public function testDeclaredAndStreamedBodyLimitsCancelTheResponse(): void
    {
        foreach ([
            new MockResponse(str_repeat('x', 65536), ['response_headers' => ['content-type: application/dns-message', 'content-length: 65536']]),
            self::response(str_repeat('x', 65536)),
        ] as $response) {
            $http = $this->recordingClient($response);
            try {
                (new VerificationDnsHttps($http))->query('example.org', DNS_A);
                self::fail('Oversized DNS responses must be stopped.');
            } catch (VerificationNetworkException $error) {
                self::assertSame('dns.response_too_large', $error->diagnostic());
                self::assertTrue($http->lastResponse?->getInfo('canceled'));
            }
        }
    }

    public function testTransportErrorsWhileStartingReadingHeadersAndReadingBodyAreSanitized(): void
    {
        $body = static function (): \Generator { yield 'partial'; yield new TransportException('PRIVATE_STREAM_DETAILS'); };
        foreach ([
            new MockHttpClient(static function (): never { throw new TransportException('PRIVATE_REQUEST_DETAILS'); }),
            $this->recordingClient(new MockResponse('', ['error' => 'PRIVATE_CERTIFICATE_DETAILS'])),
            $this->recordingClient(new MockResponse($body(), ['response_headers' => ['content-type: application/dns-message']])),
        ] as $http) {
            try {
                (new VerificationDnsHttps($http))->query('example.org', DNS_A);
                self::fail('Failed transport must not create evidence.');
            } catch (VerificationNetworkException $error) {
                self::assertSame('dns.https_unavailable', $error->diagnostic());
                self::assertStringNotContainsString('PRIVATE_', $error->getMessage());
                self::assertNull($error->getPrevious());
                if (isset($http->lastResponse)) self::assertTrue($http->lastResponse->getInfo('canceled'));
            }
        }
    }

    public function testExpiredBudgetAndPrivateNamesNeverStartHttp(): void
    {
        $http = new MockHttpClient(static function (): never { throw new \LogicException('No HTTP should be started.'); });
        try {
            (new VerificationDnsHttps($http))->query('example.org', DNS_A, 0);
            self::fail('An expired query budget must stop.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('dns.https_unavailable', $error->diagnostic());
        }
        foreach (['box.local', 'corp.internal', 'router.lan', 'printer.home', '_openprofile.secret.home.arpa'] as $name) {
            try {
                (new VerificationDnsHttps($http))->query($name, DNS_A);
                self::fail('Private names must never leave the server.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        try {
            (new VerificationDnsHttps($http))->query('_openprofile.example.org', DNS_TXT);
            self::fail('Retired TXT requests must not reach HTTP.');
        } catch (\InvalidArgumentException) { self::assertTrue(true); }
        self::assertSame(0, $http->getRequestsCount());
    }

    private static function response(string $body): MockResponse
    {
        return new MockResponse($body, ['response_headers' => ['content-type: application/dns-message']]);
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
}
