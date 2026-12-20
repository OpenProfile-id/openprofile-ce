<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Registration challenges are validated before any account is created. */
final class RegistrationBotProtection
{
    private const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    private const ACTION = 'register';
    private const MAX_RESPONSE_BYTES = 16384;
    private const REQUIRED = 'Please complete the security check and try again.';
    private const REJECTED = 'The security check could not be verified. Please try again.';
    private const EXPIRED = 'The security check expired or was already used. Please try again.';
    private const UNAVAILABLE = 'The security check is temporarily unavailable. Please try again later.';
    private const RATE_LIMITED = 'Too many security checks. Please wait 15 minutes before trying again.';

    private readonly string $expectedHostname;

    public function __construct(
        #[Autowire('%env(bool:OPENPROFILE_TURNSTILE_ENABLED)%')] private readonly bool $enabled,
        #[Autowire('%env(OPENPROFILE_TURNSTILE_SITE_KEY)%')] private readonly string $siteKey,
        #[Autowire('%env(OPENPROFILE_TURNSTILE_SECRET_KEY)%'), \SensitiveParameter] private readonly string $secretKey,
        string $baseUrl,
        #[Autowire(service: 'app.turnstile.http_client')] private readonly HttpClientInterface $http,
        #[Autowire(service: 'limiter.registration_challenge_ip')] private readonly RateLimiterFactory $attempts,
        #[Autowire(service: 'limiter.registration_challenge_token')] private readonly RateLimiterFactory $tokens,
    ) {
        $parts = parse_url($baseUrl);
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? strtolower(rtrim($parts['host'], '.')) : '';
        $this->expectedHostname = is_array($parts)
            && in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            && !isset($parts['user']) && !isset($parts['pass'])
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            ? $host : '';
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** @return array{enabled:bool,ready:bool,siteKey:string,action:string} */
    public function view(): array
    {
        $ready = $this->enabled && $this->isConfigured();
        return ['enabled' => $this->enabled, 'ready' => $ready, 'siteKey' => $ready ? $this->siteKey : '', 'action' => self::ACTION];
    }

    /** Null means accepted. All failures use fixed, non-sensitive UI messages. */
    public function validate(#[\SensitiveParameter] mixed $token, Request $request): ?string
    {
        if (!$this->enabled) return null;
        if (!$this->isConfigured()) return self::UNAVAILABLE;

        try {
            // Bound rejected attempts before allocating per-token storage or
            // making requests. Only a hash of the trusted client IP is used.
            $ipKey = 'ip:'.hash('sha256', $request->getClientIp() ?? 'unknown');
            if (!$this->attempts->create($ipKey)->consume()->isAccepted()) return self::RATE_LIMITED;

            if (!is_string($token) || $token === '' || strlen($token) > 2048
                || preg_match('/[^\x21-\x7e]/', $token) || str_contains($token, 'DUMMY.TOKEN')) {
                return self::REQUIRED;
            }

            // Symfony's limiter uses the configured shared lock/cache. Reserve
            // before HTTP so concurrent or sequential replays never reach the
            // provider twice. Failed requests need a freshly generated token.
            if (!$this->tokens->create('token:'.hash('sha256', $token))->consume()->isAccepted()) return self::EXPIRED;

            $response = $this->http->request('POST', self::ENDPOINT, [
                'headers' => ['Accept' => 'application/json', 'User-Agent' => 'OpenProfile registration security'],
                'body' => ['secret' => $this->secretKey, 'response' => $token],
                'max_redirects' => 0, 'timeout' => 5, 'max_duration' => 10, 'buffer' => false,
                'no_proxy' => '*', 'verify_peer' => true, 'verify_host' => true,
            ]);
            try {
                if ($response->getStatusCode() !== 200) return self::UNAVAILABLE;
                $body = '';
                foreach ($this->http->stream($response, 5) as $chunk) {
                    if ($chunk->isTimeout()) return self::UNAVAILABLE;
                    $body .= $chunk->getContent();
                    if (strlen($body) > self::MAX_RESPONSE_BYTES) return self::UNAVAILABLE;
                }
                $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                if (!is_array($data) || !str_starts_with(ltrim($body), '{')) return self::UNAVAILABLE;
                if (($data['success'] ?? null) !== true) {
                    $errors = is_array($data['error-codes'] ?? null) ? $data['error-codes'] : [];
                    if (in_array('timeout-or-duplicate', $errors, true)) return self::EXPIRED;
                    if (array_intersect(['missing-input-secret', 'invalid-input-secret', 'internal-error'], array_filter($errors, 'is_string'))) return self::UNAVAILABLE;
                    return self::REJECTED;
                }
                if (!is_string($data['hostname'] ?? null)
                    || strtolower(rtrim($data['hostname'], '.')) !== $this->expectedHostname
                    || ($data['action'] ?? null) !== self::ACTION) {
                    return self::REJECTED;
                }
                if (!$this->isFresh($data['challenge_ts'] ?? null)) return self::EXPIRED;
                return null;
            } finally {
                $response->cancel();
            }
        } catch (\Throwable) {
            // Neither the request body, provider response nor exception is
            // logged; each can contain credentials or one-use tokens.
            return self::UNAVAILABLE;
        }
    }

    private function isConfigured(): bool
    {
        return $this->expectedHostname !== '' && $this->validKey($this->siteKey) && $this->validKey($this->secretKey);
    }

    private function validKey(#[\SensitiveParameter] string $key): bool
    {
        // Cloudflare's public test credentials intentionally accept dummy
        // traffic; they must never enable a production registration gate.
        return preg_match('/\A[A-Za-z0-9_-]{10,200}\z/D', $key) === 1
            && preg_match('/\A[123]x0{10,}[A-Za-z0-9]+\z/D', $key) !== 1;
    }

    private function isFresh(mixed $timestamp): bool
    {
        if (!is_string($timestamp)
            || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})\z/D', $timestamp) !== 1) return false;
        try {
            $issued = new \DateTimeImmutable($timestamp);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) return false;
        } catch (\Exception) {
            return false;
        }
        $age = time() - $issued->getTimestamp();
        // Turnstile enforces its own five-minute expiry; allow 30 seconds of
        // clock skew here while rejecting stale or implausibly future replies.
        return $age >= -30 && $age <= 330;
    }
}
