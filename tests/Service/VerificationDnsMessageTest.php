<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\VerificationDnsMessage;
use App\Service\VerificationNetworkException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VerificationDnsMessageTest extends TestCase
{
    public function testOfficialRfc8484ExampleAndItsCompressedVariantAreDecoded(): void
    {
        // Cloudflare's documented www.example.com A wire-format response.
        $hex = '00008180000100010000000003777777076578616d706c6503636f6d000001000103777777076578616d706c6503636f6d0000010001000000800004c0000201';
        $records = VerificationDnsMessage::records(hex2bin($hex), 'www.example.com', DNS_A);
        self::assertSame('192.0.2.1', $records[0]['ip']);
        self::assertSame('www.example.com', $records[0]['host']);
        $compressed = self::packet('www.example.com', DNS_A, [[1, inet_pton('8.8.8.8')]]);
        self::assertSame('8.8.8.8', VerificationDnsMessage::records($compressed, 'www.example.com', DNS_A)[0]['ip']);
        self::assertSame(hex2bin('00000100000100000000000003777777076578616d706c6503636f6d0000010001'), VerificationDnsMessage::question('www.example.com', DNS_A));
    }

    public function testRetiredTxtQueriesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VerificationDnsMessage::question('_openprofile.example.org', DNS_TXT);
    }

    public function testOnlyTheRequestedOwnerAndTypeCanSupplyEvidence(): void
    {
        $message = self::packet('website.example.org', DNS_A, [
            [1, inet_pton('9.9.9.9'), 'unrelated.example.org'],
            [5, self::encodeName('edge.example.net')],
            [1, inet_pton('8.8.8.8'), 'edge.example.net'],
        ]);
        $rows = VerificationDnsMessage::records($message, 'website.example.org', DNS_A);
        self::assertCount(1, $rows);
        self::assertSame('CNAME', $rows[0]['type']);
        self::assertSame('edge.example.net', $rows[0]['target']);
    }

    public function testNxdomainAndNodataAreEmptyButServerFailureIsNot(): void
    {
        self::assertSame([], VerificationDnsMessage::records(self::packet('example.org', DNS_A, [], 0x8183), 'example.org', DNS_A));
        self::assertSame([], VerificationDnsMessage::records(self::packet('example.org', DNS_A, []), 'example.org', DNS_A));
        $this->expectException(VerificationNetworkException::class);
        $this->expectExceptionMessage('could not resolve');
        VerificationDnsMessage::records(self::packet('example.org', DNS_A, [], 0x8182), 'example.org', DNS_A);
    }

    #[DataProvider('malformedMessages')]
    public function testMalformedOrUnboundRepliesAreRejected(string $message, string $host, int $type): void
    {
        try {
            VerificationDnsMessage::records($message, $host, $type);
            self::fail('An invalid DNS response was accepted.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('dns.https_invalid_response', $error->diagnostic());
            self::assertNull($error->getPrevious());
        }
    }

    public static function malformedMessages(): array
    {
        $valid = self::packet('example.org', DNS_A, [[1, inet_pton('8.8.8.8')]]);
        $questionEnd = strlen(self::encodeName('example.org')) + 16;
        return [
            'short header' => ['PRIVATE', 'example.org', DNS_A],
            'wrong transaction' => ["\0\1".substr($valid, 2), 'example.org', DNS_A],
            'wrong question' => [$valid, 'another.example.org', DNS_A],
            'wrong type' => [$valid, 'example.org', DNS_AAAA],
            'not response' => [self::packet('example.org', DNS_A, [], 0x0100), 'example.org', DNS_A],
            'truncated bit' => [self::packet('example.org', DNS_A, [], 0x8380), 'example.org', DNS_A],
            'checking disabled' => [self::packet('example.org', DNS_A, [], 0x8190), 'example.org', DNS_A],
            'invalid ipv4 size' => [self::packet('example.org', DNS_A, [[1, 'bad']]), 'example.org', DNS_A],
            'invalid ipv6 size' => [self::packet('example.org', DNS_AAAA, [[28, 'bad']]), 'example.org', DNS_AAAA],
            'trailing garbage' => [$valid.'PRIVATE', 'example.org', DNS_A],
            'truncated record' => [substr($valid, 0, -1), 'example.org', DNS_A],
            'compression pointer to header' => [substr_replace($valid, "\xc0\x00", $questionEnd, 2), 'example.org', DNS_A],
            'compression self pointer' => [substr_replace($valid, pack('n', 0xc000 | $questionEnd), $questionEnd, 2), 'example.org', DNS_A],
            'forward compression pointer' => [substr_replace($valid, pack('n', 0xc000 | ($questionEnd + 2)), $questionEnd, 2), 'example.org', DNS_A],
            'cname length mismatch' => [self::packet('example.org', DNS_A, [[5, self::encodeName('target.example.org').'x']]), 'example.org', DNS_A],
        ];
    }

    public function testExtendedRcodeCannotMasqueradeAsSuccess(): void
    {
        $message = self::packet('example.org', DNS_A, []);
        $message = substr_replace($message, pack('n', 1), 10, 2)."\0".pack('nnNn', 41, 4096, 0x01000000, 0);
        try {
            VerificationDnsMessage::records($message, 'example.org', DNS_A);
            self::fail('Extended DNS error was accepted.');
        } catch (VerificationNetworkException $error) {
            self::assertSame('dns.https_rejected', $error->diagnostic());
        }
    }

    public function testResponseRecordAndByteLimitsAreEnforced(): void
    {
        $this->expectException(VerificationNetworkException::class);
        VerificationDnsMessage::records(self::packet('example.org', DNS_A, array_fill(0, 129, [1, inet_pton('8.8.8.8')])), 'example.org', DNS_A);
    }

    #[DataProvider('nonPublicNames')]
    public function testPrivateAndMalformedNamesAreRejectedBeforeDns(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VerificationDnsMessage::question($name, DNS_A);
    }

    public static function nonPublicNames(): array
    {
        return array_map(static fn (string $name): array => [$name], ['localhost', 'corp.internal', 'box.local', 'private.home.arpa', 'example.test', '127.0.0.1', '_secret.host.local', 'double..example.org', 'trailing.example.org..', 'https://example.org', 'user@example.org', str_repeat('a', 64).'.example.org', 'PRIVATE_QUERY example.org']);
    }

    /** Independent fixture encoder; records accept [wire type, bytes, optional owner]. */
    public static function packet(string $host, int $type, array $records, int $flags = 0x8180): string
    {
        $wire = match ($type) { DNS_A => 1, DNS_AAAA => 28, DNS_CNAME => 5 };
        $body = pack('nnnnnn', 0, $flags, 1, count($records), 0, 0).self::encodeName($host).pack('nn', $wire, 1);
        foreach ($records as $row) $body .= (isset($row[2]) ? self::encodeName($row[2]) : "\xc0\x0c").pack('nnNn', $row[0], 1, 60, strlen($row[1])).$row[1];
        return $body;
    }

    public static function encodeName(string $host): string
    {
        return implode('', array_map(static fn (string $part): string => chr(strlen($part)).$part, explode('.', $host)))."\0";
    }
}
