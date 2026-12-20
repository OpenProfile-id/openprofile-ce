<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\VerificationDnsHttps;
use App\Service\VerificationDnsMessage;
use App\Service\VerificationDnsResolver;
use App\Service\VerificationNetworkException;
use App\Service\VerificationSafeHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class VerificationDnsFallbackTest extends TestCase
{
    public function testWholeLookupIsRetriedWithoutMergingSuccessfulNativeAddressFamilies(): void
    {
        $http = $this->httpsClient([
            ['example.org', DNS_A, [[1, inet_pton('8.8.8.8')]]],
            ['example.org', DNS_AAAA, [[28, inet_pton('2606:4700:4700::1111')]]],
        ]);
        $dns = $this->resolver($http, 'auto', static fn (string $host, int $type): array => $type === DNS_A
            ? [['type' => 'A', 'ip' => '9.9.9.9']] : throw new VerificationNetworkException('dns', 'lookup_failed'));
        self::assertSame(['8.8.8.8', '2606:4700:4700::1111'], $dns->addresses('example.org'));
        self::assertSame([['example.org', DNS_A], ['example.org', DNS_AAAA]], $dns->queries);
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testTemporaryNativeFailureCanCompleteThroughHttpsWithAliases(): void
    {
        $http = $this->httpsClient([
            ['website.example.org', DNS_A, [[5, VerificationDnsMessageTest::encodeName('edge.example.net')]]],
            ['website.example.org', DNS_AAAA, [[5, VerificationDnsMessageTest::encodeName('edge.example.net')]]],
            ['edge.example.net', DNS_A, [[1, inet_pton('8.8.8.8')]]],
            ['edge.example.net', DNS_AAAA, []],
        ]);
        $dns = $this->resolver($http, 'auto', static fn (): array => throw new VerificationNetworkException('dns', 'lookup_failed'));
        self::assertSame(['8.8.8.8'], $dns->addresses('website.example.org'));
        self::assertCount(1, $dns->queries);
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testFallbackAddressIsPinnedForTheWebsiteRequest(): void
    {
        $doh = $this->httpsClient([
            ['alongwithfriends.com', DNS_A, [[1, inet_pton('8.8.8.8')]]],
            ['alongwithfriends.com', DNS_AAAA, []],
        ]);
        $dns = $this->resolver($doh, 'auto', static fn (): array => throw new VerificationNetworkException('dns', 'unavailable'));
        $website = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertSame('https://alongwithfriends.com/', $url);
            self::assertSame(['alongwithfriends.com' => '8.8.8.8'], $options['resolve']);
            return new MockResponse('<a rel="me" href="https://profiles.example/alex">Alex</a>', ['response_headers' => ['content-type: text/html']]);
        });
        self::assertStringContainsString('rel="me"', (new VerificationSafeHttp($website, $dns))->html('https://alongwithfriends.com/')['html']);
        self::assertSame(1, $website->getRequestsCount());
    }

    public function testSuccessfulEmptyNativeRecordsDoNotTriggerFallback(): void
    {
        $http = $this->httpsClient([]);
        $dns = $this->resolver($http, 'auto', static fn (): array => []);
        self::assertSame([], $dns->addresses('example.org'));
        self::assertCount(3, $dns->queries); // A, AAAA and optional CNAME.
        self::assertSame(0, $http->getRequestsCount());
    }

    #[DataProvider('unsafeNativeAnswers')]
    public function testKnownUnsafeNativeAnswerCannotBeDiscardedByALaterFamilyFailure(array $answer, string $exceptionClass): void
    {
        $http = $this->httpsClient([]);
        $dns = $this->resolver($http, 'auto', static fn (string $host, int $type): array => $type === DNS_A
            ? [$answer] : throw new VerificationNetworkException('dns', 'lookup_failed'));
        try {
            $dns->addresses('example.org');
            self::fail('Unsafe native partial answers cannot be replaced by fallback answers.');
        } catch (\InvalidArgumentException|VerificationNetworkException $error) {
            self::assertInstanceOf($exceptionClass, $error);
            self::assertCount(1, $dns->queries);
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    public static function unsafeNativeAnswers(): array
    {
        return [
            [['type' => 'A', 'ip' => '169.254.169.254'], \InvalidArgumentException::class],
            [['type' => 'CNAME', 'target' => 'private.internal'], VerificationNetworkException::class],
            [['type' => 'CNAME', 'target' => 'router.lan'], VerificationNetworkException::class],
        ];
    }

    public function testPrivateHttpsFamilyRejectsTheWebsiteBeforeAnyFetch(): void
    {
        $doh = $this->httpsClient([
            ['example.org', DNS_A, [[1, inet_pton('8.8.8.8')]]],
            ['example.org', DNS_AAAA, [[28, inet_pton('::1')]]],
        ]);
        $dns = $this->resolver($doh, 'auto', static fn (): array => throw new VerificationNetworkException('dns', 'lookup_failed'));
        $website = $this->httpsClient([]);
        try {
            (new VerificationSafeHttp($website, $dns))->html('https://example.org');
            self::fail('A private answer in either family must block fetching.');
        } catch (\InvalidArgumentException) {
            self::assertSame(2, $doh->getRequestsCount());
            self::assertSame(0, $website->getRequestsCount());
        }
    }

    public function testNativeModeNeverUsesHttpsAndHttpsModeNeverUsesNative(): void
    {
        $http = $this->httpsClient([]);
        $native = $this->resolver($http, 'native', static fn (): array => throw new VerificationNetworkException('dns', 'lookup_failed'));
        try {
            $native->addresses('example.org');
            self::fail('Native mode preserves native failure.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('dns.lookup_failed', $error->diagnostic());
            self::assertSame(0, $http->getRequestsCount());
        }
        $http = $this->httpsClient([['example.org', DNS_A, [[1, inet_pton('8.8.8.8')]]], ['example.org', DNS_AAAA, []]]);
        $https = $this->resolver($http, 'https', static fn (): array => throw new \LogicException('HTTPS mode must not use native DNS.'));
        self::assertSame(['8.8.8.8'], $https->addresses('example.org'));
        self::assertSame([], $https->queries);
    }

    public function testHttpsNxdomainRemainsEmptyAndServfailRemainsAnError(): void
    {
        $http = $this->httpsClient([
            ['example.org', DNS_A, [], 0x8183],
            ['example.org', DNS_AAAA, [], 0x8183],
            ['example.org', DNS_CNAME, [], 0x8183],
        ]);
        $dns = $this->resolver($http, 'auto', static fn (): array => throw new VerificationNetworkException('dns', 'lookup_failed'));
        self::assertSame([], $dns->addresses('example.org'));
        self::assertSame(3, $http->getRequestsCount());
        $http = $this->httpsClient([['example.org', DNS_A, [], 0x8182]]);
        $dns = $this->resolver($http, 'auto', static fn (): array => throw new VerificationNetworkException('dns', 'lookup_failed'));
        try {
            $dns->addresses('example.org');
            self::fail('SERVFAIL cannot count as a successful negative answer.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('dns.https_rejected', $error->diagnostic());
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testPrivateAliasIsRejectedBeforeAnotherQueryInBothTransports(): void
    {
        foreach (['native', 'https'] as $mode) {
            $http = $this->httpsClient($mode === 'https' ? [['example.org', DNS_A, [[5, VerificationDnsMessageTest::encodeName('secret.private.local')]]]] : []);
            $dns = $this->resolver($http, $mode, static fn (): array => [['type' => 'CNAME', 'target' => 'secret.private.local']]);
            try {
                $dns->addresses('example.org');
                self::fail('Internal aliases cannot be queried.');
            } catch (VerificationNetworkException $error) {
                self::assertSame('dns.alias_invalid', $error->diagnostic());
                self::assertCount($mode === 'native' ? 1 : 0, $dns->queries);
                self::assertSame($mode === 'https' ? 1 : 0, $http->getRequestsCount());
            }
        }
    }


    public function testInvalidModesAndPrivateDomainsAreRejected(): void
    {
        try {
            new VerificationDnsResolver(null, 'arbitrary-endpoint');
            self::fail('Unknown transport modes cannot silently select a resolver.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('dns.invalid_transport', $error->diagnostic());
        }
        $http = $this->httpsClient([]);
        $dns = $this->resolver($http, 'auto', static fn (): array => throw new \LogicException('No private names may reach DNS.'));
        foreach (['router.lan', 'printer.home', 'private.home.arpa'] as $name) {
            try {
                $dns->addresses($name);
                self::fail('Private names must never reach a DNS resolver.');
            } catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
        self::assertSame([], $dns->queries);
        self::assertSame(0, $http->getRequestsCount());
    }

    private function httpsClient(array $queries): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$queries): MockResponse {
            self::assertNotEmpty($queries, 'Unexpected HTTPS request.');
            $expected = array_shift($queries);
            self::assertSame(VerificationDnsMessage::question($expected[0], $expected[1]), $options['body']);
            return new MockResponse(VerificationDnsMessageTest::packet($expected[0], $expected[1], $expected[2], $expected[3] ?? 0x8180), ['response_headers' => ['content-type: application/dns-message']]);
        });
    }

    private function resolver(MockHttpClient $http, string $mode, \Closure $native): VerificationDnsResolver
    {
        return new class(new VerificationDnsHttps($http), $mode, $native) extends VerificationDnsResolver {
            public array $queries = [];
            public function __construct(VerificationDnsHttps $https, string $mode, private readonly \Closure $native)
            {
                parent::__construct($https, $mode);
            }
            protected function nativeQuery(string $host, int $type): array
            {
                $this->queries[] = [$host, $type];
                return ($this->native)($host, $type);
            }
        };
    }
}
