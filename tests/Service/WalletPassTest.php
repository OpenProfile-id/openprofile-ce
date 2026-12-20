<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Profile;
use App\Enum\ProfileType;
use App\Service\AppleWalletPass;
use App\Service\GoogleWalletPass;
use App\Service\GoogleWalletPassException;
use App\Service\WalletPassConfig;
use App\Service\WalletPassData;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WalletPassTest extends TestCase
{
    private string $dir;
    private string $project;
    private const BASE = 'https://profiles.example';

    protected function setUp(): void
    {
        $this->project = dirname(__DIR__, 2);
        $this->dir = sys_get_temp_dir().'/op-wallet-test-'.bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) @unlink($file);
        @rmdir($this->dir);
    }

    private function profile(): Profile
    {
        $profile = new Profile('per_wallet_test', ProfileType::Person, 'nora-winter');
        $profile->setPublishedData(['firstName' => 'Nora', 'lastName' => 'Winter', 'jobTitle' => 'Lead Designer', 'organization' => 'Studio Morgen', 'emails' => [['address' => 'PUBLIC_EMAIL_CANARY']], 'photo' => 'PUBLIC_PHOTO_CANARY', 'bio' => 'PUBLIC_BIO_CANARY']);
        $profile->setDraftData(['firstName' => 'PRIVATE_DRAFT_CANARY', 'jobTitle' => 'UNPUBLISHED_ROLE_CANARY', 'emails' => [['address' => 'PRIVATE_EMAIL_CANARY']]]);
        return $profile;
    }

    public function testPublishedAllowlistAndPermanentLink(): void
    {
        $profile = $this->profile();
        $data = new WalletPassData(self::BASE, 'OpenProfile');
        $card = $data->forProfile($profile);
        self::assertSame(['id' => 'per_wallet_test', 'name' => 'Nora Winter', 'role' => 'Lead Designer', 'company' => 'Studio Morgen', 'url' => self::BASE.'/id/per_wallet_test', 'profileUrl' => self::BASE.'/nora-winter', 'brand' => 'OpenProfile'], $card);
        $profile->setHandle('nora-renamed');
        self::assertSame($card['url'], $data->forProfile($profile)['url']);
        self::assertSame(self::BASE.'/nora-renamed', $data->forProfile($profile)['profileUrl']);
        $profile->setPublishedData(['firstName' => 'Nora']);
        self::assertSame('', $data->forProfile($profile)['role']);
        self::assertSame('', $data->forProfile($profile)['company']);
        $profile->setPublishedData(null);
        self::assertNull($data->forProfile($profile));
        $profile->softDelete();
        self::assertNull($data->forProfile($profile));
    }

    public function testOrganizationUsesPublishedTaglineAndNoPersonFields(): void
    {
        $profile = new Profile('org_wallet_test', ProfileType::Organization, 'studio-morgen');
        $profile->setPublishedData(['name' => 'Studio Morgen', 'tagline' => 'Design studio', 'organization' => 'UNRELATED_CANARY']);
        $card = (new WalletPassData(self::BASE, 'OpenProfile'))->forProfile($profile);
        self::assertSame('Studio Morgen', $card['name']);
        self::assertSame('Design studio', $card['role']);
        self::assertSame('', $card['company']);
        self::assertSame(self::BASE.'/id/org_wallet_test', $card['url']);
        self::assertSame(self::BASE.'/studio-morgen', $card['profileUrl']);
    }

    public function testDisabledAndUnsafeConfiguration(): void
    {
        self::assertSame(['apple' => false, 'google' => false], (new WalletPassConfig(self::BASE, $this->project))->status());
        self::assertFalse((new WalletPassConfig(self::BASE, $this->project, appleEnabled: true))->available('apple'));
        self::assertFalse((new WalletPassConfig(self::BASE, $this->project, googleEnabled: true, googleIssuerId: '123', googleClassId: '123.test', googleServiceAccount: $this->project.'/public/assets/favicon.svg'))->available('google'));
        file_put_contents($this->dir.'/credentials.json', '{}');
        foreach (['http://profiles.example', 'https://user@profiles.example', 'https://profiles.example/?bad=1'] as $base) {
            self::assertFalse((new WalletPassConfig($base, $this->project, googleEnabled: true, googleIssuerId: '123', googleClassId: '123.test', googleServiceAccount: $this->dir.'/credentials.json'))->available('google'));
        }
        self::assertFalse((new WalletPassConfig(self::BASE, $this->project, googleEnabled: true, googleIssuerId: '123', googleClassId: '456.test', googleServiceAccount: $this->dir.'/credentials.json'))->available('google'));
    }

    public function testApplePassDocumentUsesStableSerialAndQr(): void
    {
        $card = (new WalletPassData(self::BASE, 'OpenProfile'))->forProfile($this->profile());
        $doc = (new AppleWalletPass(new WalletPassConfig(self::BASE, $this->project), $this->project))->document($card, 'pass.id.openprofile.test', 'TESTTEAM01');
        self::assertSame('per_wallet_test', $doc['serialNumber']);
        self::assertSame('PKBarcodeFormatQR', $doc['barcodes'][0]['format']);
        self::assertSame($card['url'], $doc['barcodes'][0]['message']);
        self::assertSame('profiles.example/nora-winter', $doc['barcodes'][0]['altText']);
        self::assertSame($card['profileUrl'], $doc['generic']['backFields'][0]['value']);
        self::assertSame(['PKDataDetectorTypeLink'], $doc['generic']['backFields'][0]['dataDetectorTypes']);
        self::assertSame($card['url'], $doc['generic']['backFields'][1]['value']);
        self::assertSame('Nora Winter', $doc['generic']['primaryFields'][0]['value']);
        self::assertArrayNotHasKey('webServiceURL', $doc);
        self::assertStringNotContainsString('CANARY', json_encode($doc));
    }

    public function testApplePassDisplayAddressFollowsRenameAndPreservesBasePath(): void
    {
        $profile = $this->profile();
        $base = self::BASE.'/profiles/';
        $data = new WalletPassData($base, 'OpenProfile');
        $apple = new AppleWalletPass(new WalletPassConfig($base, $this->project), $this->project);
        $before = $apple->document($data->forProfile($profile), 'pass.id.openprofile.test', 'TESTTEAM01');
        $profile->setHandle('nora-renamed');
        $card = $data->forProfile($profile);
        $after = $apple->document($card, 'pass.id.openprofile.test', 'TESTTEAM01');
        self::assertSame($before['serialNumber'], $after['serialNumber']);
        self::assertSame($before['barcodes'][0]['message'], $after['barcodes'][0]['message']);
        self::assertSame(self::BASE.'/profiles/id/per_wallet_test', $after['barcodes'][0]['message']);
        self::assertSame('profiles.example/profiles/nora-renamed', $after['barcodes'][0]['altText']);
        self::assertSame(self::BASE.'/profiles/nora-renamed', $after['generic']['backFields'][0]['value']);
        // A card can supply a permanent URL without a separate profileUrl.
        unset($card['profileUrl']);
        $legacy = $apple->document($card, 'pass.id.openprofile.test', 'TESTTEAM01');
        self::assertSame('profiles.example/profiles/id/per_wallet_test', $legacy['barcodes'][0]['altText']);
        self::assertSame($card['url'], $legacy['generic']['backFields'][0]['value']);
        self::assertCount(2, $legacy['generic']['backFields']);
    }

    public function testGoogleCreatesObjectAndSignsSmallSaveLink(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $file = $this->dir.'/service-account.json';
        file_put_contents($file, json_encode(['type' => 'service_account', 'client_email' => 'issuer@example.iam.gserviceaccount.com', 'private_key' => $pem, 'private_key_id' => 'test-key']));
        $config = new WalletPassConfig(self::BASE, $this->project, googleEnabled: true, googleIssuerId: '123', googleClassId: '123.businesscard', googleServiceAccount: $file);
        $card = (new WalletPassData(self::BASE, 'OpenProfile'))->forProfile($this->profile());
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = [$method, $url, $options];
            return match (count($seen)) {
                1 => new MockResponse('{"access_token":"TEST_ACCESS_TOKEN"}'),
                2 => new MockResponse('{}', ['http_code' => 409]),
                3 => new MockResponse('{}'),
                default => throw new \RuntimeException('Unexpected request'),
            };
        });
        $service = new GoogleWalletPass($config, self::BASE, $http);
        $link = $service->issue($card);
        self::assertCount(3, $seen);
        self::assertSame('https://oauth2.googleapis.com/token', $seen[0][1]);
        parse_str($seen[0][2]['body'], $body);
        $claim = $this->verifiedClaims($body['assertion'], $key);
        self::assertSame('https://www.googleapis.com/auth/wallet_object.issuer', $claim['scope']);
        self::assertSame('https://oauth2.googleapis.com/token', $claim['aud']);
        self::assertSame('POST', $seen[1][0]);
        self::assertSame('PUT', $seen[2][0]);
        self::assertStringEndsWith('/123.openprofile_per_wallet_test', $seen[2][1]);
        $object = json_decode($seen[1][2]['body'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('123.businesscard', $object['classId']);
        self::assertSame('Nora Winter', $object['header']['defaultValue']['value']);
        self::assertSame($card['url'], $object['barcode']['value']);
        self::assertSame('profiles.example/nora-winter', $object['barcode']['alternateText']);
        self::assertSame($object, json_decode($seen[2][2]['body'], true, 16, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('CANARY', json_encode($object));
        self::assertSame(0, $seen[0][2]['max_redirects']);
        self::assertTrue($seen[0][2]['verify_peer']);
        self::assertStringStartsWith('https://pay.google.com/gp/v/save/', $link);
        $jwt = substr($link, strlen('https://pay.google.com/gp/v/save/'));
        self::assertLessThanOrEqual(1800, strlen($jwt));
        $save = $this->verifiedClaims($jwt, $key);
        self::assertSame('savetowallet', $save['typ']);
        self::assertSame('google', $save['aud']);
        self::assertSame([['id' => '123.openprofile_per_wallet_test', 'classId' => '123.businesscard']], $save['payload']['genericObjects']);
        self::assertStringNotContainsString('TEST_ACCESS_TOKEN', json_encode($save));
    }

    public function testGoogleFrontLayoutAndReadableAddressFollowPublication(): void
    {
        $base = self::BASE.'/profiles/';
        $profile = $this->profile();
        $data = new WalletPassData($base, 'OpenProfile');
        $service = new GoogleWalletPass(new WalletPassConfig($base, $this->project), $base, new MockHttpClient());
        $before = $service->document($data->forProfile($profile), '123', '123.businesscard');
        $row = GoogleWalletPass::cardTemplateOverride()['cardRowTemplateInfos'][0]['twoItems'];
        self::assertSame("object.textModulesData['role']", $row['startItem']['firstValue']['fields'][0]['fieldPath']);
        self::assertSame("object.textModulesData['company']", $row['endItem']['firstValue']['fields'][0]['fieldPath']);
        self::assertSame(['role', 'company'], array_column($before['textModulesData'], 'id'));
        self::assertSame('profiles.example/profiles/nora-winter', $before['barcode']['alternateText']);
        $profile->setHandle('nora-renamed');
        $profile->setPublishedData(['firstName' => 'Nora']);
        $card = $data->forProfile($profile);
        $after = $service->document($card, '123', '123.businesscard');
        self::assertSame($before['id'], $after['id']);
        self::assertSame($before['barcode']['value'], $after['barcode']['value']);
        self::assertSame('profiles.example/profiles/nora-renamed', $after['barcode']['alternateText']);
        self::assertSame([], $after['textModulesData']);
        self::assertSame($card['url'], $after['linksModuleData']['uris'][0]['uri']);
        unset($card['profileUrl']);
        self::assertSame('profiles.example/profiles/id/per_wallet_test', $service->document($card, '123', '123.businesscard')['barcode']['alternateText']);
    }

    public function testGoogleLogoIsOmittedOnlyForKnownLocalHosts(): void
    {
        $card = (new WalletPassData(self::BASE, 'OpenProfile'))->forProfile($this->profile());
        foreach (['https://openprofile-ce.ddev.site', 'https://localhost', 'https://profiles.example', 'https://127.0.0.1'] as $base) {
            $service = new GoogleWalletPass(new WalletPassConfig($base, $this->project), $base, new MockHttpClient());
            $object = $service->document($card, '123', '123.businesscard');
            self::assertArrayNotHasKey('logo', $object);
            self::assertSame($card['url'], $object['barcode']['value']);
        }
        $base = 'https://profiles.example.com';
        $service = new GoogleWalletPass(new WalletPassConfig($base, $this->project), $base, new MockHttpClient());
        self::assertSame($base.'/assets/wallet-pass/google-logo.png', $service->document($card, '123', '123.businesscard')['logo']['sourceUri']['uri']);
    }

    public function testGoogleFailuresExposeOnlySafeStageAndStatus(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $file = $this->dir.'/service-account.json';
        file_put_contents($file, json_encode(['type' => 'service_account', 'client_email' => 'issuer@example.iam.gserviceaccount.com', 'private_key' => $pem]));
        $config = new WalletPassConfig(self::BASE, $this->project, googleEnabled: true, googleIssuerId: '123', googleClassId: '123.businesscard', googleServiceAccount: $file);
        $card = (new WalletPassData(self::BASE, 'OpenProfile'))->forProfile($this->profile());
        $cases = [
            [[new MockResponse('{"error":"invalid_grant","error_description":"SECRET_CANARY"}', ['http_code' => 400])], 'google.oauth.http_400.invalid_grant'],
            [[new MockResponse('{"access_token":"SECRET_CANARY"}'), new MockResponse('{"error":{"message":"Invalid logo SECRET_CANARY"}}', ['http_code' => 400])], 'google.object_create.http_400.image_mentioned'],
            [[new MockResponse('{"access_token":"SECRET_CANARY"}'), new MockResponse('{}', ['http_code' => 409]), new MockResponse('{}', ['http_code' => 403])], 'google.object_update.http_403'],
            [[new MockResponse('{"access_token":"SECRET_CANARY"}'), new MockResponse('{"error":{"message":"Class not approved SECRET_CANARY"}}', ['http_code' => 400])], 'google.object_create.http_400.approval_mentioned'],
        ];
        foreach ($cases as [$responses, $expected]) {
            $service = new GoogleWalletPass($config, self::BASE, new MockHttpClient($responses));
            try {
                $service->issue($card);
                self::fail('A failed provider response must not create a save link.');
            } catch (GoogleWalletPassException $e) {
                self::assertSame($expected, $e->reference);
                self::assertStringNotContainsString('SECRET_CANARY', $e->getMessage().$e->reference);
                self::assertNull($e->getPrevious());
            }
        }
    }

    private function verifiedClaims(string $jwt, \OpenSSLAsymmetricKey $key): array
    {
        [$h, $p, $s] = explode('.', $jwt);
        $public = openssl_pkey_get_details($key)['key'];
        self::assertSame(1, openssl_verify($h.'.'.$p, base64_decode(strtr($s, '-_', '+/')), $public, OPENSSL_ALGO_SHA256));
        return json_decode(base64_decode(strtr($p, '-_', '+/')), true, 16, JSON_THROW_ON_ERROR);
    }
}
