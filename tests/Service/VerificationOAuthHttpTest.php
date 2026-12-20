<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\VerificationOAuthHttp;
use App\Service\VerificationProviderException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class VerificationOAuthHttpTest extends TestCase
{
    private const LINKEDIN_TOKEN = 'https://www.linkedin.com/oauth/v2/accessToken';

    public function testValidJsonIsReturnedWithSecureTransportOptions(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame(self::LINKEDIN_TOKEN, $url);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame('*', $options['no_proxy']);
            self::assertTrue($options['verify_peer']);
            self::assertTrue($options['verify_host']);
            self::assertStringContainsString('grant_type=authorization_code', $options['body']);
            return new MockResponse('{"access_token":"PRIVATE_VALID_TOKEN","token_type":"Bearer"}');
        });
        $result = (new VerificationOAuthHttp($http))->json('POST', self::LINKEDIN_TOKEN, ['body' => ['grant_type' => 'authorization_code']]);
        self::assertSame(['access_token' => 'PRIVATE_VALID_TOKEN', 'token_type' => 'Bearer'], $result);
    }

    #[DataProvider('failedResponses')]
    public function testProviderFailuresExposeOnlyFixedReasons(int $status, string $body, string $reason, string $url = self::LINKEDIN_TOKEN): void
    {
        $http = new MockHttpClient(new MockResponse($body, ['http_code' => $status]));
        $this->assertFailure(new VerificationOAuthHttp($http), $reason, $url);
    }

    public static function failedResponses(): array
    {
        return [
            'invalid client 401' => [401, '{"error":"invalid_client","error_description":"PRIVATE_CLIENT_SECRET"}', 'invalid_client'],
            'invalid grant 400' => [400, '{"error":"invalid_grant","error_description":"PRIVATE_CODE"}', 'invalid_grant'],
            'rate limit 429' => [429, '{"message":"PRIVATE_RATE_LIMIT_DETAILS"}', 'rate_limited'],
            'unknown error 400' => [400, '{"error":"PRIVATE_RAW_ERROR","error_description":"PRIVATE_SECRET"}', 'request_rejected'],
            'HTML 503' => [503, '<html>PRIVATE_PROVIDER_ERROR</html>', 'provider_unavailable'],
            'GitHub error in HTTP 200' => [200, '{"error":"bad_verification_code","error_description":"PRIVATE_CODE"}', 'invalid_grant', 'https://github.com/login/oauth/access_token'],
            'malformed HTTP 200' => [200, '{"PRIVATE_BROKEN_JSON":', 'invalid_response'],
            'JSON list HTTP 200' => [200, '[{"private":"PRIVATE_PROFILE"}]', 'invalid_response'],
            'unknown access failure 403' => [403, '{"message":"PRIVATE_ACCESS_DETAILS"}', 'access_denied'],
            'non-string error' => [400, '{"error":{"secret":"PRIVATE_SECRET"}}', 'request_rejected'],
        ];
    }

    public function testOversizedResponseIsRejectedWithoutRetainingItsBody(): void
    {
        $body = '{"private":"'.str_repeat('x', 131072).'"}';
        $http = new MockHttpClient(new MockResponse($body));
        $this->assertFailure(new VerificationOAuthHttp($http), 'invalid_response');
    }

    public function testRedirectIsNotFollowedAndCannotReceiveCredentials(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            ++$calls;
            self::assertSame(1, $calls);
            self::assertSame(self::LINKEDIN_TOKEN, $url);
            self::assertSame(0, $options['max_redirects']);
            return new MockResponse('PRIVATE_REDIRECT_BODY', [
                'http_code' => 302,
                'response_headers' => ['location: https://untrusted.example/collect'],
            ]);
        });
        $this->assertFailure(new VerificationOAuthHttp($http), 'request_rejected');
        self::assertSame(1, $calls);
    }

    public function testUnsupportedEndpointIsRejectedBeforeSendingCredentials(): void
    {
        $http = new MockHttpClient(function (): never { throw new \LogicException('Unlisted endpoints must not be fetched.'); });
        $this->expectException(\InvalidArgumentException::class);
        (new VerificationOAuthHttp($http))->json('POST', 'https://untrusted.example/token', ['body' => ['client_secret' => 'PRIVATE_SECRET']]);
    }

    public function testDiagnosticAllowlistRejectsUnknownValuesAndNull(): void
    {
        self::assertSame('id_token.issuer_mismatch', VerificationProviderException::diagnostic('id_token', 'issuer_mismatch'));
        self::assertSame('token_exchange.invalid_client', VerificationProviderException::diagnostic('token_exchange', 'invalid_client'));
        self::assertNull(VerificationProviderException::diagnostic('PRIVATE_STAGE', 'issuer_mismatch'));
        self::assertNull(VerificationProviderException::diagnostic('id_token', 'PRIVATE_REASON'));
        self::assertNull(VerificationProviderException::diagnostic('id_token', null));
        self::assertNull(VerificationProviderException::diagnostic('provider_http', 'invalid_client'));
        self::assertNull(VerificationProviderException::providerReason(null));
        self::assertNull(VerificationProviderException::providerReason(['error' => 'invalid_client']));
        self::assertNull(VerificationProviderException::providerReason('PRIVATE_PROVIDER_ERROR'));
    }

    private function assertFailure(VerificationOAuthHttp $http, string $reason, string $url = self::LINKEDIN_TOKEN): void
    {
        try {
            $http->json('POST', $url, ['body' => ['client_secret' => 'PRIVATE_CLIENT_SECRET']]);
            self::fail('Provider failure accepted as a successful response.');
        } catch (VerificationProviderException $error) {
            self::assertSame('provider_http', $error->stage);
            self::assertSame($reason, $error->reason);
            self::assertSame('The account provider could not complete this connection.', $error->getMessage());
            self::assertStringNotContainsString('PRIVATE_', $error->getMessage().$error->stage.$error->reason);
            self::assertNull($error->getPrevious());
        }
    }
}
