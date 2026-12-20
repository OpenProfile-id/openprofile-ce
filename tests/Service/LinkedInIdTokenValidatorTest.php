<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\LinkedInIdTokenValidator;
use App\Service\LinkedInTokenValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LinkedInIdTokenValidatorTest extends TestCase
{
    private static \OpenSSLAsymmetricKey $key;
    private static array $jwks;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) throw new \RuntimeException('Cannot create test RSA key.');
        self::$key = $key;
        $details = openssl_pkey_get_details($key);
        self::$jwks = ['keys' => [['kid' => 'test-key', 'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'n' => self::b64($details['rsa']['n']), 'e' => self::b64($details['rsa']['e'])]]];
    }

    public function testValidSignatureAudienceIssuerNonceAndTokenHash(): void
    {
        $claims = $this->claims() + ['at_hash' => self::b64(substr(hash('sha256', 'access-token', true), 0, 16))];
        $result = (new LinkedInIdTokenValidator())->validate($this->sign($claims), self::$jwks, 'client-id', 'nonce', 'access-token', 1000000);
        self::assertSame('stable-pairwise-subject', $result['sub']);
    }

    #[DataProvider('supportedIssuers')]
    public function testLiveDiscoveryAndDocumentedLegacyIssuersAreAccepted(string $issuer): void
    {
        $claims = array_replace($this->claims(), ['iss' => $issuer]);
        $result = (new LinkedInIdTokenValidator())->validate($this->sign($claims), self::$jwks, 'client-id', 'nonce', 'access-token', 1000000);
        self::assertSame($issuer, $result['iss']);
    }

    public static function supportedIssuers(): array
    {
        return [
            'live discovery' => ['https://www.linkedin.com/oauth'],
            'documented legacy' => ['https://www.linkedin.com'],
        ];
    }

    #[DataProvider('supportedIssuers')]
    public function testAuthorizationCodeTokenWithoutNonceRequiresExplicitNotRequestedContext(string $issuer): void
    {
        $claims = array_replace($this->claims(), ['iss' => $issuer]);
        unset($claims['nonce']);
        $token = $this->sign($claims);
        $result = (new LinkedInIdTokenValidator())->validate($token, self::$jwks, 'client-id', null, 'access-token', 1000000);
        self::assertSame('stable-pairwise-subject', $result['sub']);
        self::assertArrayNotHasKey('nonce', $result);
        $this->assertRejected($token, self::$jwks, 'nonce_missing', 'nonce');
        $this->assertRejected($token, self::$jwks, 'invalid_context', '');
    }

    #[DataProvider('invalidNonceFreeClaims')]
    public function testNonceFreeCodeFlowStillRejectsInvalidTokenClaims(array $replacement, string $reason): void
    {
        $claims = array_replace($this->claims(), $replacement);
        unset($claims['nonce']);
        $this->assertRejected($this->sign($claims), self::$jwks, $reason, null);
    }

    public static function invalidNonceFreeClaims(): array
    {
        return [
            'wrong issuer' => [['iss' => 'https://evil.example'], 'issuer_mismatch'],
            'wrong audience' => [['aud' => 'another-client'], 'audience_mismatch'],
            'wrong authorized party' => [['aud' => ['client-id'], 'azp' => 'another-client'], 'audience_mismatch'],
            'expired' => [['exp' => 999999], 'invalid_timestamps'],
            'future issued-at' => [['iat' => 1000061], 'invalid_timestamps'],
            'empty subject' => [['sub' => ''], 'invalid_subject'],
            'wrong access token' => [['at_hash' => 'wrong'], 'access_token_mismatch'],
        ];
    }

    public function testNonceFreeCodeFlowStillRequiresAValidSignature(): void
    {
        $claims = $this->claims();
        unset($claims['nonce']);
        $pieces = explode('.', $this->sign($claims));
        $signature = base64_decode(strtr($pieces[2], '-_', '+/'));
        $signature[0] = chr(ord($signature[0]) ^ 1);
        $this->assertRejected($pieces[0].'.'.$pieces[1].'.'.self::b64($signature), self::$jwks, 'invalid_signature', null);
        $this->assertRejected(self::b64('{"alg":"none","kid":"test-key"}').'.'.$pieces[1].'.eA', self::$jwks, 'unsupported_signature', null);
    }

    public function testNonceFreeCodeFlowRejectsAnUnrequestedNonceClaim(): void
    {
        foreach (['unsolicited-nonce', null, '', 42, ['nonce']] as $value) {
            $claims = array_replace($this->claims(), ['nonce' => $value]);
            $this->assertRejected($this->sign($claims), self::$jwks, 'nonce_mismatch', null);
        }
    }

    #[DataProvider('invalidClaims')]
    public function testInvalidClaimsCannotAuthenticate(array $replacement, string $reason): void
    {
        $claims = array_replace($this->claims(), $replacement);
        $this->assertRejected($this->sign($claims), self::$jwks, $reason);
    }

    public static function invalidClaims(): array
    {
        return [
            'other origin' => [['iss' => 'https://evil.example'], 'issuer_mismatch'],
            'deceptive suffix' => [['iss' => 'https://www.linkedin.com.evil.example/oauth'], 'issuer_mismatch'],
            'trailing slash' => [['iss' => 'https://www.linkedin.com/oauth/'], 'issuer_mismatch'],
            'extra path' => [['iss' => 'https://www.linkedin.com/oauth/other'], 'issuer_mismatch'],
            'insecure origin' => [['iss' => 'http://www.linkedin.com/oauth'], 'issuer_mismatch'],
            'bare domain' => [['iss' => 'https://linkedin.com/oauth'], 'issuer_mismatch'],
            'wrong audience' => [['aud' => 'another-client'], 'audience_mismatch'],
            'ambiguous audience' => [['aud' => ['client-id', 'other']], 'audience_mismatch'],
            'wrong authorized party' => [['aud' => ['client-id'], 'azp' => 'another-client'], 'audience_mismatch'],
            'wrong nonce' => [['nonce' => 'wrong'], 'nonce_mismatch'],
            'null nonce' => [['nonce' => null], 'nonce_missing'],
            'empty nonce' => [['nonce' => ''], 'nonce_missing'],
            'empty subject' => [['sub' => ''], 'invalid_subject'],
            'long subject' => [['sub' => str_repeat('x', 256)], 'invalid_subject'],
            'expired' => [['exp' => 999999], 'invalid_timestamps'],
            'expiry string' => [['exp' => '1000600'], 'invalid_timestamps'],
            'future issued-at' => [['iat' => 1000061], 'invalid_timestamps'],
            'old issued-at' => [['iat' => 999000], 'invalid_timestamps'],
            'null issued-at' => [['iat' => null], 'invalid_timestamps'],
            'not yet valid' => [['nbf' => 1000061], 'invalid_timestamps'],
            'wrong access token' => [['at_hash' => 'wrong'], 'access_token_mismatch'],
        ];
    }

    public function testMissingNonceIsStillRejectedForTheCurrentIssuer(): void
    {
        $claims = $this->claims();
        unset($claims['nonce']);
        $this->assertRejected($this->sign($claims), self::$jwks, 'nonce_missing');
    }

    public function testMalformedTokenHasOnlyAFixedDiagnostic(): void
    {
        $this->assertRejected('PRIVATE_PROVIDER_TOKEN.not-json.signature', self::$jwks, 'malformed_token');
    }

    public function testWrongSignatureAndNoneAlgorithmAreRejected(): void
    {
        $token = $this->sign($this->claims());
        $pieces = explode('.', $token);
        $signature = base64_decode(strtr($pieces[2], '-_', '+/'));
        $signature[0] = chr(ord($signature[0]) ^ 1);
        $this->assertRejected($pieces[0].'.'.$pieces[1].'.'.self::b64($signature), self::$jwks, 'invalid_signature');
        $this->assertRejected(self::b64('{"alg":"none","kid":"test-key"}').'.'.$pieces[1].'.eA', self::$jwks, 'unsupported_signature');
    }

    public function testDuplicateOrWrongSigningKeyCannotBeChosen(): void
    {
        foreach ([['keys' => []], ['keys' => [self::$jwks['keys'][0], self::$jwks['keys'][0]]]] as $jwks) {
            $this->assertRejected($this->sign($this->claims()), $jwks, 'signing_key_not_found');
        }
        $this->assertRejected($this->sign($this->claims()), ['keys' => [array_replace(self::$jwks['keys'][0], ['use' => 'enc'])]], 'invalid_signing_key');
        $this->assertRejected($this->sign($this->claims()), ['keys' => 'PRIVATE_INVALID_KEYS'], 'invalid_signing_keys');
    }

    private function assertRejected(string $token, array $jwks, string $reason, ?string $nonce = 'nonce'): void
    {
        try {
            (new LinkedInIdTokenValidator())->validate($token, $jwks, 'client-id', $nonce, 'access-token', 1000000);
            self::fail('Invalid JWT accepted.');
        } catch (LinkedInTokenValidationException $error) {
            self::assertSame($reason, $error->reason);
            self::assertSame('LinkedIn authentication token could not be verified.', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    private function claims(): array
    {
        return ['iss' => 'https://www.linkedin.com/oauth', 'sub' => 'stable-pairwise-subject', 'aud' => 'client-id', 'nonce' => 'nonce', 'iat' => 1000000, 'exp' => 1000600];
    }

    private function sign(array $claims): string
    {
        $body = self::b64('{"alg":"RS256","kid":"test-key"}').'.'.self::b64(json_encode($claims, JSON_THROW_ON_ERROR));
        openssl_sign($body, $signature, self::$key, OPENSSL_ALGO_SHA256);
        return $body.'.'.self::b64($signature);
    }

    private static function b64(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
}
