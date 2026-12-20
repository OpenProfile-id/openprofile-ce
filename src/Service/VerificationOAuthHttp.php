<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Fixed provider endpoints only; access tokens never follow redirects. */
final class VerificationOAuthHttp
{
    private const ENDPOINTS = [
        'https://github.com/login/oauth/access_token',
        'https://api.github.com/user',
        'https://www.linkedin.com/oauth/v2/accessToken',
        'https://www.linkedin.com/oauth/openid/jwks',
        'https://api.linkedin.com/v2/userinfo',
        'https://orcid.org/oauth/token',
    ];

    public function __construct(#[Autowire(service: 'app.verification.http_client')] private readonly HttpClientInterface $http) {}

    /** @param array<string,mixed> $options @return array<string,mixed> */
    public function json(string $method, string $url, array $options = []): array
    {
        if (!in_array($url, self::ENDPOINTS, true)) throw new \InvalidArgumentException('Unsupported account provider endpoint.');
        $options['headers'] = array_merge(['Accept' => 'application/json', 'User-Agent' => 'OpenProfile account connection'], $options['headers'] ?? []);
        $response = $this->http->request($method, $url, $options + [
            'max_redirects' => 0, 'timeout' => 10, 'max_duration' => 15, 'buffer' => false,
            'no_proxy' => '*', 'verify_peer' => true, 'verify_host' => true,
        ]);
        try {
            $status = $response->getStatusCode();
            // Read a bounded error body only to recognize fixed OAuth error codes.
            // Neither the body nor error_description is retained or logged.
            if ($status >= 300 && $status < 400) throw new VerificationProviderException('provider_http', 'request_rejected');
            $body = '';
            foreach ($this->http->stream($response, 10) as $chunk) {
                if ($chunk->isTimeout()) throw new VerificationProviderException('provider_http', 'request_failed');
                $body .= $chunk->getContent();
                if (strlen($body) > 131072) throw new VerificationProviderException('provider_http', 'invalid_response');
            }
            try {
                $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException) {
                $data = null;
            }
            if ($status !== 200 || is_array($data) && array_key_exists('error', $data)) {
                $reason = VerificationProviderException::providerReason(is_array($data) ? ($data['error'] ?? null) : null)
                    ?? match (true) {
                        $status === 429 => 'rate_limited',
                        $status >= 500 => 'provider_unavailable',
                        $status === 401 || $status === 403 => 'access_denied',
                        default => 'request_rejected',
                    };
                throw new VerificationProviderException('provider_http', $reason);
            }
            if (!is_array($data) || !str_starts_with(ltrim($body), '{')) throw new VerificationProviderException('provider_http', 'invalid_response');
            return $data;
        } finally {
            $response->cancel();
        }
    }
}
