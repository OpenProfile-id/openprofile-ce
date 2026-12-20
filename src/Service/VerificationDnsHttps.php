<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Fixed RFC 8484 resolver: only a public name and record type leave this service. */
final class VerificationDnsHttps
{
    public const ENDPOINT = 'https://cloudflare-dns.com/dns-query';
    public const BOOTSTRAP_ADDRESS = '1.1.1.1';

    public function __construct(#[Autowire(service: 'app.verification.http_client')] private readonly HttpClientInterface $http) {}

    /** @return list<array<string,mixed>> */
    public function query(string $host, int $type, float $remainingSeconds = 12): array
    {
        $question = VerificationDnsMessage::question($host, $type);
        if ($remainingSeconds <= 0) throw new VerificationNetworkException('dns', 'https_unavailable');
        $response = null;
        try {
            $response = $this->http->request('POST', self::ENDPOINT, [
                'headers' => ['Accept' => 'application/dns-message', 'Content-Type' => 'application/dns-message', 'Accept-Encoding' => 'identity', 'User-Agent' => 'OpenProfile/1.0 DNS verification'],
                'body' => $question,
                // Bootstrap does not depend on the failing native DNS lookup.
                'resolve' => ['cloudflare-dns.com' => self::BOOTSTRAP_ADDRESS],
                'max_redirects' => 0, 'timeout' => min(5, $remainingSeconds), 'max_duration' => min(12, $remainingSeconds), 'buffer' => false,
                'no_proxy' => '*', 'verify_peer' => true, 'verify_host' => true,
            ]);
            if ($response->getStatusCode() !== 200) throw new VerificationNetworkException('dns', 'https_unavailable');
            $headers = $response->getHeaders(false);
            $contentType = strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0]));
            if ($contentType !== 'application/dns-message') throw new VerificationNetworkException('dns', 'https_invalid_response');
            if (isset($headers['content-length'][0]) && (int) $headers['content-length'][0] > VerificationDnsMessage::MAX_BYTES) throw new VerificationNetworkException('dns', 'response_too_large');
            $body = '';
            foreach ($this->http->stream($response, min(5, $remainingSeconds)) as $chunk) {
                if ($chunk->isTimeout()) throw new VerificationNetworkException('dns', 'https_unavailable');
                $body .= $chunk->getContent();
                if (strlen($body) > VerificationDnsMessage::MAX_BYTES) throw new VerificationNetworkException('dns', 'response_too_large');
            }
            return VerificationDnsMessage::records($body, $host, $type);
        } catch (TransportExceptionInterface) {
            throw new VerificationNetworkException('dns', 'https_unavailable');
        } finally {
            $response?->cancel();
        }
    }
}
