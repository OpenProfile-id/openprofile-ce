<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Issue an ordinary Generic pass after the user explicitly requests it.
 * REST creation keeps the Save JWT short, even with non-ASCII names.
 */
final class GoogleWalletPass
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const OBJECT_URL = 'https://walletobjects.googleapis.com/walletobjects/v1/genericObject';
    private const SAVE_URL = 'https://pay.google.com/gp/v/save/';
    private const SCOPE = 'https://www.googleapis.com/auth/wallet_object.issuer';

    public function __construct(
        private readonly WalletPassConfig $config,
        private readonly string $baseUrl,
        #[Autowire(service: 'app.wallet_pass.http_client')] private readonly HttpClientInterface $http,
    ) {}

    /** Class-level layout. References existing public object fields by their stable IDs. */
    public static function cardTemplateOverride(): array
    {
        $item = static fn (string $id): array => ['firstValue' => ['fields' => [
            ['fieldPath' => "object.textModulesData['".$id."']"],
        ]]];
        return ['cardRowTemplateInfos' => [['twoItems' => [
            'startItem' => $item('role'), 'endItem' => $item('company'),
        ]]]];
    }

    /** The configured class is provisioned once by the operator. */
    public function document(array $card, string $issuerId, string $classId): array
    {
        $text = [];
        if ($card['role'] !== '') $text[] = ['id' => 'role', 'header' => 'Role', 'body' => $card['role']];
        if ($card['company'] !== '') $text[] = ['id' => 'company', 'header' => 'Organization', 'body' => $card['company']];
        $object = [
            'id' => $issuerId.'.openprofile_'.$card['id'], 'classId' => $classId,
            'state' => 'ACTIVE',
            'cardTitle' => self::localized($card['brand']), 'header' => self::localized($card['name']),
            'hexBackgroundColor' => '#242422',
            // Keep the QR destination permanent; display the readable username URL.
            'barcode' => ['type' => 'QR_CODE', 'value' => $card['url'],
                'alternateText' => preg_replace('~^https?://~i', '', $card['profileUrl'] ?? $card['url'])],
            'textModulesData' => $text,
            'linksModuleData' => ['uris' => [['id' => 'profile', 'uri' => $card['url'], 'description' => 'View current profile']]],
        ];
        // Google's servers cannot fetch artwork on local DDEV/test hosts. The
        // logo is optional; the wallet displays the initial of cardTitle instead.
        if (!$this->localArtworkHost()) {
            $object['logo'] = ['sourceUri' => ['uri' => rtrim($this->baseUrl, '/').'/assets/wallet-pass/google-logo.png'],
                'contentDescription' => self::localized('OpenProfile logo')];
        }
        return $object;
    }

    private function localArtworkHost(): bool
    {
        $host = strtolower(rtrim((string) parse_url($this->baseUrl, PHP_URL_HOST), '.'));
        if ($host === 'localhost') return true;
        foreach (['.ddev.site', '.localhost', '.local', '.test', '.invalid', '.example'] as $suffix) {
            if (str_ends_with($host, $suffix)) return true;
        }
        $ip = trim($host, '[]');
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** No Google user account connection; the issuer service account signs the object link. */
    public function issue(array $card): string
    {
        try { $config = $this->config->google(); }
        catch (\Throwable) { throw new GoogleWalletPassException('google.configuration.invalid'); }
        try { $credentials = json_decode((string) @file_get_contents($config['credentials']), true, 16, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new GoogleWalletPassException('google.credentials.invalid'); }
        if (!is_array($credentials) || ($credentials['type'] ?? '') !== 'service_account'
            || !is_string($credentials['client_email'] ?? null) || !filter_var($credentials['client_email'], FILTER_VALIDATE_EMAIL)
            || !is_string($credentials['private_key'] ?? null)) throw new GoogleWalletPassException('google.credentials.invalid');
        $email = $credentials['client_email'];
        $key = @openssl_pkey_get_private($credentials['private_key']);
        if ($key === false || ($details = openssl_pkey_get_details($key)) === false
            || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) throw new GoogleWalletPassException('google.credentials.key_invalid');
        $kid = is_string($credentials['private_key_id'] ?? null) ? $credentials['private_key_id'] : null;
        $now = time();
        $assertion = self::sign(['iss' => $email, 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 300], $key, $kid);
        [$status, $body] = $this->request('oauth', 'POST', self::TOKEN_URL, ['body' => ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion]]);
        if ($status !== 200) throw GoogleWalletPassException::http('oauth', $status, $body);
        try { $token = json_decode($body, true, 16, JSON_THROW_ON_ERROR)['access_token'] ?? null; }
        catch (\Throwable) { throw new GoogleWalletPassException('google.oauth.invalid_response'); }
        if (!is_string($token) || $token === '' || strlen($token) > 8192 || preg_match('/[^\x21-\x7e]/', $token)) throw new GoogleWalletPassException('google.oauth.invalid_response');

        $object = $this->document($card, $config['issuerId'], $config['classId']);
        $options = ['auth_bearer' => $token, 'json' => $object];
        $stage = 'object_create';
        [$status, $body] = $this->request($stage, 'POST', self::OBJECT_URL, $options);
        if ($status === 409) {
            // Explicit reissue refreshes the same object; it does not allocate
            // a new object for every click. PUT also removes old optional text.
            $stage = 'object_update';
            [$status, $body] = $this->request($stage, 'PUT', self::OBJECT_URL.'/'.rawurlencode($object['id']), $options);
        }
        if (!in_array($status, [200, 201], true)) throw GoogleWalletPassException::http($stage, $status, $body);

        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        $jwt = self::sign(['iss' => $email, 'aud' => 'google', 'typ' => 'savetowallet', 'iat' => time(),
            'origins' => [$host], 'payload' => ['genericObjects' => [['id' => $object['id'], 'classId' => $object['classId']]]]], $key, $kid);
        if (strlen($jwt) > 1800) throw new GoogleWalletPassException('google.save_link.too_long');
        return self::SAVE_URL.$jwt;
    }

    /** Fixed endpoints, bounded responses, no redirects and no provider body logging. */
    private function request(string $stage, string $method, string $url, #[\SensitiveParameter] array $options): array
    {
        $response = null;
        $status = null;
        try {
            $response = $this->http->request($method, $url, $options + [
                'headers' => ['Accept' => 'application/json', 'User-Agent' => 'OpenProfile Wallet Pass'],
                'max_redirects' => 0, 'timeout' => 10, 'max_duration' => 20, 'buffer' => false,
                'no_proxy' => '*', 'verify_peer' => true, 'verify_host' => true,
            ]);
            $status = $response->getStatusCode();
            // Preserve the status even if reading an error body fails. A 409
            // is expected on reissue and needs no body at all.
            if ($status === 409) return [$status, ''];
            $body = '';
            foreach ($this->http->stream($response, 10) as $chunk) {
                if ($chunk->isTimeout()) throw new GoogleWalletPassException('google.'.$stage.'.timeout');
                if ($chunk->isFirst() || $chunk->isLast()) continue;
                $body .= $chunk->getContent();
                if (strlen($body) > 65536) throw new GoogleWalletPassException('google.'.$stage.'.response_too_large');
            }
            return [$status, $body];
        } catch (\Throwable $failure) {
            if ($status !== null && !in_array($status, [200, 201], true)) return [$status, ''];
            if ($failure instanceof GoogleWalletPassException) throw $failure;
            throw new GoogleWalletPassException('google.'.$stage.'.transport');
        } finally {
            if ($response !== null) $response->cancel();
        }
    }

    private static function localized(string $value): array { return ['defaultValue' => ['language' => 'en-US', 'value' => $value]]; }

    /** RS256 is implemented using OpenSSL, not custom cryptography. */
    private static function sign(#[\SensitiveParameter] array $claims, #[\SensitiveParameter] \OpenSSLAsymmetricKey $key, ?string $kid): string
    {
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        if ($kid !== null && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $kid)) $header['kid'] = $kid;
        $message = self::base64url(json_encode($header, JSON_THROW_ON_ERROR)).'.'.self::base64url(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        if (!openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256)) throw new GoogleWalletPassException('google.signing.failed');
        return $message.'.'.self::base64url($signature);
    }

    private static function base64url(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
}
