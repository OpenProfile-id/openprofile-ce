<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\GoogleWalletPass;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/bin/google-wallet-setup.php';

final class GoogleWalletSetupTest extends TestCase
{
    private const ID = '123.businesscard';

    /** Test the real CLI logic, with no external network or credentials. */
    public function testExplicitLayoutPatchPreservesOtherClassSettingsAndIsIdempotent(): void
    {
        $initial = ['id' => self::ID, 'enableSmartTap' => false,
            'classTemplateInfo' => ['listTemplateOverride' => ['firstRowOption' => ['fieldOption' => ['fields' => [['fieldPath' => 'object.header']]]]]]];
        $current = $initial;
        $seen = [];
        $request = function (string $method, string $url, array $options) use (&$current, &$seen): array {
            $seen[] = [$method, $url];
            if ($url === \OP_GOOGLE_TOKEN) return [200, '{"access_token":"TEST_ACCESS_TOKEN"}'];
            self::assertSame(\OP_GOOGLE_CLASS.'/'.self::ID, $url);
            self::assertSame('TEST_ACCESS_TOKEN', $options['auth_bearer']);
            if ($method === 'PATCH') {
                self::assertSame(['classTemplateInfo'], array_keys($options['json']));
                $current['classTemplateInfo'] = $options['json']['classTemplateInfo'];
            } else self::assertSame('GET', $method);
            return [200, json_encode($current, JSON_THROW_ON_ERROR)];
        };
        $credentials = $this->credentials();
        ob_start();
        try {
            self::assertSame('CLASS_ALREADY_EXISTS', \setupClass($credentials, self::ID, $request));
            self::assertSame($initial, $current);
            self::assertSame(['POST', 'GET'], array_column($seen, 0));
            $seen = [];
            self::assertSame('CLASS_LAYOUT_UPDATED', \setupClass($credentials, self::ID, $request, true));
            self::assertSame(['POST', 'GET', 'PATCH', 'GET'], array_column($seen, 0));
            self::assertSame($initial['classTemplateInfo']['listTemplateOverride'], $current['classTemplateInfo']['listTemplateOverride']);
            self::assertSame($initial['enableSmartTap'], $current['enableSmartTap']);
            self::assertSame(GoogleWalletPass::cardTemplateOverride(), $current['classTemplateInfo']['cardTemplateOverride']);
            $seen = [];
            self::assertSame('CLASS_LAYOUT_ALREADY_CURRENT', \setupClass($credentials, self::ID, $request, true));
            self::assertSame(['POST', 'GET'], array_column($seen, 0));
        } finally { ob_end_clean(); }
    }

    public function testNewClassIncludesTemplateAndFailedPatchDoesNotReportSuccess(): void
    {
        $credentials = $this->credentials();
        $current = null;
        $request = function (string $method, string $url, array $options) use (&$current): array {
            if ($url === \OP_GOOGLE_TOKEN) return [200, '{"access_token":"TEST_ACCESS_TOKEN"}'];
            if ($method === 'POST') {
                self::assertSame(\OP_GOOGLE_CLASS, $url);
                $current = $options['json'];
                return [201, ''];
            }
            if ($method === 'PATCH') return [403, 'PRIVATE_PROVIDER_BODY'];
            return $current === null ? [404, ''] : [200, json_encode($current, JSON_THROW_ON_ERROR)];
        };
        ob_start();
        try {
            self::assertSame('CLASS_CREATED', \setupClass($credentials, self::ID, $request));
            self::assertSame(GoogleWalletPass::cardTemplateOverride(), $current['classTemplateInfo']['cardTemplateOverride']);
            $current = ['id' => self::ID];
            try {
                \setupClass($credentials, self::ID, $request, true);
                self::fail('A failed update must not report success.');
            } catch (\SetupFailure $e) {
                self::assertStringContainsString('CLASS_LAYOUT_UPDATE_HTTP_403', $e->getMessage());
                self::assertStringNotContainsString('PRIVATE_PROVIDER_BODY', $e->getMessage());
            }
        } finally { ob_end_clean(); }
    }

    private function credentials(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));
        return ['type' => 'service_account', 'client_email' => 'issuer@example.iam.gserviceaccount.com', 'private_key' => $pem];
    }
}
