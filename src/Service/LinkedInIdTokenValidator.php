<?php

declare(strict_types=1);

namespace App\Service;

/** RS256 OIDC verification using OpenSSL and the provider's fixed JWKS endpoint. */
final class LinkedInIdTokenValidator
{
    // LinkedIn's live discovery issuer and its documented legacy issuer.
    // Compare exact values; do not normalize or accept arbitrary LinkedIn paths.
    private const ISSUERS = ['https://www.linkedin.com/oauth', 'https://www.linkedin.com'];

    /**
     * Null means the server explicitly did not request a nonce for this code flow.
     * A nonempty string always requires a matching claim, including legacy flows.
     * @param array<string,mixed> $jwks @return array<string,mixed>
     */
    public function validate(string $jwt, array $jwks, string $clientId, ?string $nonce, string $accessToken, ?int $now = null): array
    {
        $now ??= time();
        if (strlen($jwt) > 32768) throw new LinkedInTokenValidationException('malformed_token');
        if ($nonce === '' || $clientId === '') throw new LinkedInTokenValidationException('invalid_context');
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) throw new LinkedInTokenValidationException('malformed_token');
        $header = $this->object($parts[0]);
        $claims = $this->object($parts[1]);
        if (($header['alg'] ?? null) !== 'RS256' || !is_string($header['kid'] ?? null) || strlen($header['kid']) > 256 || isset($header['crit'])) {
            throw new LinkedInTokenValidationException('unsupported_signature');
        }
        $keys = $jwks['keys'] ?? [];
        if (!is_array($keys) || count($keys) > 32) throw new LinkedInTokenValidationException('invalid_signing_keys');
        $matching = array_values(array_filter($keys, static fn ($key): bool => is_array($key) && ($key['kid'] ?? null) === $header['kid']));
        if (count($matching) !== 1) throw new LinkedInTokenValidationException('signing_key_not_found');
        $key = $matching[0];
        if (($key['kty'] ?? null) !== 'RSA' || (isset($key['use']) && $key['use'] !== 'sig')
            || (isset($key['alg']) && $key['alg'] !== 'RS256')
            || (isset($key['key_ops']) && (!is_array($key['key_ops']) || !in_array('verify', $key['key_ops'], true)))) {
            throw new LinkedInTokenValidationException('invalid_signing_key');
        }
        $signature = $this->decode($parts[2]);
        $pem = $this->rsaPem($key);
        if (openssl_verify($parts[0].'.'.$parts[1], $signature, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            throw new LinkedInTokenValidationException('invalid_signature');
        }
        if (!in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            throw new LinkedInTokenValidationException('issuer_mismatch');
        }
        if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255) {
            throw new LinkedInTokenValidationException('invalid_subject');
        }
        if (!is_int($claims['iat'] ?? null) || $claims['iat'] > $now + 60 || $claims['iat'] < $now - 900
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= $now || $claims['exp'] <= $claims['iat']
            || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > $now + 60))) {
            throw new LinkedInTokenValidationException('invalid_timestamps');
        }
        // A nonce-bearing token must belong to a flow that requested it.
        if ($nonce === null && array_key_exists('nonce', $claims)) {
            throw new LinkedInTokenValidationException('nonce_mismatch');
        }
        if ($nonce !== null) {
            if (!is_string($claims['nonce'] ?? null) || $claims['nonce'] === '') {
                throw new LinkedInTokenValidationException('nonce_missing');
            }
            if (!hash_equals($nonce, $claims['nonce'])) {
                throw new LinkedInTokenValidationException('nonce_mismatch');
            }
        }
        $audience = $claims['aud'] ?? null;
        $audiences = is_string($audience) ? [$audience] : $audience;
        if (!is_array($audiences) || !in_array($clientId, $audiences, true)
            || (count($audiences) > 1 && ($claims['azp'] ?? null) !== $clientId)
            || (isset($claims['azp']) && $claims['azp'] !== $clientId)) {
            throw new LinkedInTokenValidationException('audience_mismatch');
        }
        if (isset($claims['at_hash'])) {
            $expected = rtrim(strtr(base64_encode(substr(hash('sha256', $accessToken, true), 0, 16)), '+/', '-_'), '=');
            if (!is_string($claims['at_hash']) || !hash_equals($expected, $claims['at_hash'])) throw new LinkedInTokenValidationException('access_token_mismatch');
        }
        return $claims;
    }

    /** @return array<string,mixed> */
    private function object(string $encoded): array
    {
        try {
            $decoded = $this->decode($encoded);
            $value = json_decode($decoded, true, 12, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (!is_array($value) || !str_starts_with(ltrim($decoded), '{')) throw new LinkedInTokenValidationException('malformed_token');
            return $value;
        } catch (\JsonException) {
            throw new LinkedInTokenValidationException('malformed_token');
        }
    }

    private function decode(string $value, string $reason = 'malformed_token'): string
    {
        if ($value === '' || strlen($value) > 32768 || !preg_match('/\A[A-Za-z0-9_-]+\z/D', $value) || strlen($value) % 4 === 1) throw new LinkedInTokenValidationException($reason);
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) throw new LinkedInTokenValidationException($reason);
        return $decoded;
    }

    /** @param array<string,mixed> $key */
    private function rsaPem(array $key): string
    {
        if (!is_string($key['n'] ?? null) || !is_string($key['e'] ?? null)) throw new LinkedInTokenValidationException('invalid_signing_key');
        $modulus = $this->decode($key['n'], 'invalid_signing_key');
        $exponent = $this->decode($key['e'], 'invalid_signing_key');
        if (strlen($modulus) < 256 || strlen($modulus) > 1024 || strlen($exponent) > 8) throw new LinkedInTokenValidationException('invalid_signing_key');
        $rsa = $this->der(0x30, $this->integer($modulus).$this->integer($exponent));
        // SubjectPublicKeyInfo with rsaEncryption OID and NULL parameters.
        $spki = $this->der(0x30, hex2bin('300d06092a864886f70d0101010500').$this->der(0x03, "\0".$rsa));
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private function integer(string $value): string
    {
        $value = ltrim($value, "\0");
        if ($value === '') $value = "\0";
        if ((ord($value[0]) & 0x80) !== 0) $value = "\0".$value;
        return $this->der(0x02, $value);
    }

    private function der(int $tag, string $body): string
    {
        $length = strlen($body);
        if ($length < 128) return chr($tag).chr($length).$body;
        $bytes = '';
        do { $bytes = chr($length & 255).$bytes; $length >>= 8; } while ($length > 0);
        return chr($tag).chr(0x80 | strlen($bytes)).$bytes.$body;
    }
}
