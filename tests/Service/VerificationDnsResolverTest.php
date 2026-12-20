<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\VerificationDnsResolver;
use App\Service\VerificationNetworkException;
use App\Service\VerificationSafeHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

final class VerificationDnsResolverTest extends TestCase
{
    public function testDirectAddressesDoNotDependOnOptionalCnameLookups(): void
    {
        $dns = new class extends VerificationDnsResolver {
            public array $queries = [];
            protected function query(string $host, int $type): array
            {
                $this->queries[] = [$host, $type];
                return match ($type) {
                    DNS_A => [['type' => 'A', 'ip' => '8.8.8.8']],
                    DNS_AAAA => [],
                    default => throw new VerificationNetworkException('dns', 'lookup_failed'),
                };
            }
        };
        self::assertSame(['8.8.8.8'], $dns->addresses('example.org'));
        self::assertSame([['example.org', DNS_A], ['example.org', DNS_AAAA]], $dns->queries);
    }

    #[DataProvider('addressTypes')]
    public function testRequiredLookupFailureNeverUsesTheOtherFamilyAsFallback(int $failedType): void
    {
        $dns = new class($failedType) extends VerificationDnsResolver {
            public function __construct(private int $failedType) {}
            protected function query(string $host, int $type): array
            {
                if ($type === $this->failedType) throw new VerificationNetworkException('dns', 'lookup_failed');
                return $type === DNS_A ? [['type' => 'A', 'ip' => '8.8.8.8']] : [['type' => 'AAAA', 'ipv6' => '2606:4700:4700::1111']];
            }
        };
        $http = new MockHttpClient(static function (): never { throw new \LogicException('A partial DNS result must not reach HTTP.'); });
        try {
            (new VerificationSafeHttp($http, $dns))->html('https://example.org');
            self::fail('Unresolved address families must fail closed.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('dns.lookup_failed', $error->diagnostic());
        }
    }

    public static function addressTypes(): array
    {
        return [[DNS_A], [DNS_AAAA]];
    }

    public function testEmptyResultsFollowAliasesWithSeparateQueryTypes(): void
    {
        $dns = new class extends VerificationDnsResolver {
            public array $queries = [];
            protected function query(string $host, int $type): array
            {
                $this->queries[] = [$host, $type];
                return match ([$host, $type]) {
                    ['example.org', DNS_CNAME] => [['type' => 'CNAME', 'target' => 'edge.example.net.']],
                    ['edge.example.net', DNS_A] => [['type' => 'A', 'ip' => '8.8.8.8']],
                    ['edge.example.net', DNS_AAAA] => [['type' => 'AAAA', 'ipv6' => '2606:4700:4700::1111']],
                    default => [],
                };
            }
        };
        self::assertSame(['8.8.8.8', '2606:4700:4700::1111'], $dns->addresses('example.org'));
        self::assertCount(5, $dns->queries);
        foreach ($dns->queries as [, $type]) self::assertContains($type, [DNS_A, DNS_AAAA, DNS_CNAME]);
    }

    public function testBothRequiredAddressFamiliesAreCheckedForPrivateAnswers(): void
    {
        $dns = new class extends VerificationDnsResolver {
            protected function query(string $host, int $type): array
            {
                return match ($type) {
                    DNS_A => [['type' => 'A', 'ip' => '8.8.8.8']],
                    DNS_AAAA => [['type' => 'AAAA', 'ipv6' => '::1']],
                    default => [],
                };
            }
        };
        $http = new MockHttpClient(static function (): never { throw new \LogicException('Mixed public/private answers must not reach HTTP.'); });
        $this->expectException(\InvalidArgumentException::class);
        (new VerificationSafeHttp($http, $dns))->html('https://example.org');
    }

    public function testAliasBudgetBoundsTheNumberOfIndividualQueries(): void
    {
        $dns = new class extends VerificationDnsResolver {
            public int $calls = 0;
            protected function query(string $host, int $type): array
            {
                ++$this->calls;
                return $type === DNS_CNAME ? [['type' => 'CNAME', 'target' => 'next.'.$host]] : [];
            }
        };
        try {
            $dns->addresses('example.org');
            self::fail('An unbounded alias chain must be rejected.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('dns.alias_limit', $error->diagnostic());
            self::assertSame(24, $dns->calls);
        }
    }

    public function testMalformedAliasAndOversizedAnswersHaveFixedDiagnostics(): void
    {
        $dns = new class extends VerificationDnsResolver {
            protected function query(string $host, int $type): array
            {
                if ($host === 'large.example.org' && $type === DNS_A) return array_fill(0, 129, ['type' => 'A', 'ip' => '8.8.8.8']);
                return $type === DNS_CNAME ? [['type' => 'CNAME', 'target' => 'PRIVATE_RAW_ALIAS']] : [];
            }
        };
        foreach (['bad.example.org' => 'dns.alias_invalid', 'large.example.org' => 'dns.response_too_large'] as $host => $diagnostic) {
            try {
                $dns->addresses($host);
                self::fail('Invalid DNS responses must fail closed.');
            } catch (VerificationNetworkException $error) {
                self::assertSame($diagnostic, $error->diagnostic());
                self::assertStringNotContainsString('PRIVATE_', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
    }

    public function testUnknownDiagnosticsCannotLeakArbitraryText(): void
    {
        $error = new VerificationNetworkException('PRIVATE_STAGE', 'PRIVATE_REASON');
        self::assertSame('verification.request_failed', $error->diagnostic());
        self::assertStringNotContainsString('PRIVATE_', $error->getMessage());
        self::assertNull($error->getPrevious());
    }
}
