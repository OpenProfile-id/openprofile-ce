<?php

declare(strict_types=1);

// Idempotent CLI setup and optional layout update for the Google Wallet Generic Class.
// Install in bin/. This never prints credentials, JWTs, tokens or API response bodies.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const OP_GOOGLE_TOKEN = 'https://oauth2.googleapis.com/token';
const OP_GOOGLE_CLASS = 'https://walletobjects.googleapis.com/walletobjects/v1/genericClass';
const OP_GOOGLE_SCOPE = 'https://www.googleapis.com/auth/wallet_object.issuer';

final class SetupFailure extends RuntimeException {}

function setupCheck(bool $ok, string $label, string $code): void {
    if (!$ok) throw new SetupFailure($code.' — '.$label);
    echo '[OK] '.$label.PHP_EOL;
}
function setupEnv(string $name): string {
    return (string) ($_SERVER[$name] ?? $_ENV[$name] ?? (getenv($name) !== false ? getenv($name) : ''));
}
function setupB64(string $bytes): string {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}
function setupAssertion(#[SensitiveParameter] array $credentials, int $now): string {
    $email = $credentials['client_email'] ?? null;
    $pem = $credentials['private_key'] ?? null;
    if (($credentials['type'] ?? null) !== 'service_account' || !is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL) || !is_string($pem)) {
        throw new SetupFailure('CREDENTIALS_INVALID — Expected a Google service account JSON key.');
    }
    $key = @openssl_pkey_get_private($pem);
    $details = $key !== false ? openssl_pkey_get_details($key) : false;
    if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
        throw new SetupFailure('SIGNING_KEY_INVALID — Expected an RSA key of at least 2048 bits.');
    }
    $header = ['alg' => 'RS256', 'typ' => 'JWT'];
    if (is_string($credentials['private_key_id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $credentials['private_key_id'])) {
        $header['kid'] = $credentials['private_key_id'];
    }
    $claims = ['iss' => $email, 'scope' => OP_GOOGLE_SCOPE, 'aud' => OP_GOOGLE_TOKEN, 'iat' => $now, 'exp' => $now + 300];
    $message = setupB64(json_encode($header, JSON_THROW_ON_ERROR)).'.'.setupB64(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256)) throw new SetupFailure('JWT_SIGN_FAILED — Could not sign OAuth assertion.');
    return $message.'.'.setupB64($signature);
}
function setupJson(string $body): array {
    $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) throw new SetupFailure('RESPONSE_INVALID — Unexpected JSON response.');
    return $decoded;
}
function setupApiFailure(string $stage, int $status): never {
    $hint = match ($status) {
        400 => 'Request rejected. Check class/issuer ID and account configuration.',
        401 => 'Authorization rejected. Check service account key and system time.',
        403 => 'Permission denied. Check Wallet API activation and Developer access in the correct issuer account.',
        404 => 'Resource not found. Check issuer ID and access to the issuer.',
        429 => 'Rate limit reached. Retry later.',
        default => $status >= 500 ? 'Google API unavailable. Retry later.' : 'Unexpected response. Check Google Wallet configuration.',
    };
    throw new SetupFailure($stage.'_HTTP_'.$status.' — '.$hint);
}

/** Request callback returns [HTTP status, bounded response body]. Never logs request options. */
function setupClass(#[SensitiveParameter] array $credentials, string $classId, callable $request, bool $applyLayout = false): string {
    $assertion = setupAssertion($credentials, time());
    echo '[OK] Service account RSA key and OAuth assertion'.PHP_EOL;
    [$status, $body] = $request('POST', OP_GOOGLE_TOKEN, ['body' => [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion,
    ]]);
    unset($assertion);
    if ($status !== 200) setupApiFailure('OAUTH', $status);
    $token = setupJson($body)['access_token'] ?? null;
    unset($body);
    if (!is_string($token) || $token === '' || strlen($token) > 8192 || preg_match('/[^\x21-\x7e]/', $token)) {
        throw new SetupFailure('OAUTH_TOKEN_INVALID — Google did not return a usable access token.');
    }
    echo '[OK] Google OAuth access token obtained (not printed)'.PHP_EOL;
    $auth = ['auth_bearer' => $token];
    $resource = OP_GOOGLE_CLASS.'/'.rawurlencode($classId);
    $override = App\Service\GoogleWalletPass::cardTemplateOverride();
    [$status, $body] = $request('GET', $resource, $auth);
    $created = false;
    if ($status === 404) {
        echo '[OK] Class does not exist yet; creating configured Generic Pass Class with OpenProfile layout'.PHP_EOL;
        [$status] = $request('POST', OP_GOOGLE_CLASS, $auth + ['json' => [
            'id' => $classId, 'classTemplateInfo' => ['cardTemplateOverride' => $override],
        ]]);
        if (!in_array($status, [200, 201, 409], true)) setupApiFailure('CLASS_CREATE', $status);
        $created = $status !== 409;
        [$status, $body] = $request('GET', $resource, $auth);
    }
    if ($status !== 200) setupApiFailure('CLASS_LOOKUP', $status);
    $existing = setupJson($body);
    setupCheck(($existing['id'] ?? null) === $classId, 'Generic Pass Class matches configured ID', 'CLASS_ID_MISMATCH');
    if ($created) {
        setupCheck(setupLayoutMatches($existing, $override), 'OpenProfile front layout verified', 'CLASS_LAYOUT_MISMATCH');
        return 'CLASS_CREATED';
    }
    if (!$applyLayout) return 'CLASS_ALREADY_EXISTS';
    if (setupLayoutMatches($existing, $override)) return 'CLASS_LAYOUT_ALREADY_CURRENT';

    // Explicit operator action: replace just the front card template. PATCH
    // leaves other class properties intact; retain any sibling template settings.
    $template = $existing['classTemplateInfo'] ?? [];
    if (!is_array($template)) throw new SetupFailure('CLASS_TEMPLATE_INVALID — Unexpected existing template.');
    $template['cardTemplateOverride'] = $override;
    echo '[OK] Updating the front layout of the configured class'.PHP_EOL;
    [$status] = $request('PATCH', $resource, $auth + ['json' => ['classTemplateInfo' => $template]]);
    if ($status !== 200) setupApiFailure('CLASS_LAYOUT_UPDATE', $status);
    [$status, $body] = $request('GET', $resource, $auth);
    if ($status !== 200) setupApiFailure('CLASS_LAYOUT_VERIFY', $status);
    $updated = setupJson($body);
    setupCheck(($updated['id'] ?? null) === $classId, 'Updated class matches configured ID', 'CLASS_ID_MISMATCH');
    setupCheck(setupLayoutMatches($updated, $override), 'OpenProfile front layout verified', 'CLASS_LAYOUT_MISMATCH');
    return 'CLASS_LAYOUT_UPDATED';
}

/** JSON object key order is irrelevant; row order and selectors must match. */
function setupLayoutMatches(array $class, array $expected): bool {
    $actual = $class['classTemplateInfo']['cardTemplateOverride'] ?? null;
    return is_array($actual) && $actual == $expected;
}

function setupMain(array $arguments): void {
    if ($arguments !== [] && $arguments !== ['--apply-layout']) {
        throw new SetupFailure('USAGE — php bin/google-wallet-setup.php [--apply-layout]');
    }
    $applyLayout = $arguments === ['--apply-layout'];
    $root = dirname(__DIR__);
    echo 'OpenProfile Google Wallet class setup (no credentials or tokens printed)'.PHP_EOL;
    setupCheck(is_file($root.'/vendor/autoload.php') && is_file($root.'/src/Service/GoogleWalletPass.php') && is_file($root.'/.env'), 'Project and Composer autoload', 'PROJECT_OR_AUTOLOAD_MISSING');
    require_once $root.'/vendor/autoload.php';
    try { (new Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env'); }
    catch (Throwable) { throw new SetupFailure('ENV_LOAD_FAILED — Check .env.local syntax.'); }
    $issuer = setupEnv('OPENPROFILE_GOOGLE_WALLET_ISSUER_ID');
    $class = setupEnv('OPENPROFILE_GOOGLE_WALLET_CLASS_ID');
    $enabled = filter_var(setupEnv('OPENPROFILE_GOOGLE_WALLET_ENABLED'), FILTER_VALIDATE_BOOLEAN);
    $base = setupEnv('APP_BASE_URL');
    setupCheck($enabled, 'Google Wallet enabled', 'GOOGLE_DISABLED');
    setupCheck(preg_match('/^[0-9]{1,30}$/D', $issuer) === 1, 'Issuer ID syntax', 'ISSUER_ID_INVALID');
    setupCheck(preg_match('/^'.preg_quote($issuer, '/').'\.[A-Za-z0-9_.-]{1,120}$/D', $class) === 1, 'Class ID matches issuer', 'CLASS_ID_INVALID');
    $config = new App\Service\WalletPassConfig($base, $root, googleEnabled: $enabled, googleIssuerId: $issuer,
        googleClassId: $class, googleServiceAccount: setupEnv('OPENPROFILE_GOOGLE_WALLET_SERVICE_ACCOUNT'));
    setupCheck($config->available('google'), 'OpenProfile provider configuration and private key path', 'PROVIDER_CONFIG_INVALID');
    setupCheck(function_exists('openssl_sign'), 'PHP OpenSSL available', 'OPENSSL_MISSING');
    $file = $config->google()['credentials'];
    $raw = @file_get_contents($file, false, null, 0, 1048577);
    if (!is_string($raw) || strlen($raw) > 1048576) throw new SetupFailure('CREDENTIALS_READ_FAILED — Check file access.');
    try { $credentials = setupJson($raw); }
    catch (Throwable) { throw new SetupFailure('CREDENTIALS_JSON_INVALID — Check downloaded JSON key file.'); }
    unset($raw);
    echo 'Class ID: '.$class.PHP_EOL;
    $http = Symfony\Component\HttpClient\HttpClient::create();
    $request = static function (string $method, string $url, #[SensitiveParameter] array $options) use ($http): array {
        // Fixed Google endpoints only. No redirects, no profiler, no token/body logging.
        $response = $http->request($method, $url, $options + [
            'headers' => ['Accept' => 'application/json', 'User-Agent' => 'OpenProfile Wallet setup'],
            'max_redirects' => 0, 'timeout' => 10, 'max_duration' => 20, 'buffer' => false,
            'no_proxy' => '*', 'verify_peer' => true, 'verify_host' => true,
        ]);
        try {
            $status = $response->getStatusCode();
            if (!in_array($status, [200, 201], true)) return [$status, ''];
            $body = '';
            foreach ($http->stream($response, 10) as $chunk) {
                if ($chunk->isTimeout()) throw new SetupFailure('HTTP_TIMEOUT — Google response timed out.');
                $body .= $chunk->getContent();
                if (strlen($body) > 65536) throw new SetupFailure('HTTP_RESPONSE_TOO_LARGE — Unexpected response.');
            }
            return [$status, $body];
        } finally { $response->cancel(); }
    };
    $result = setupClass($credentials, $class, $request, $applyLayout);
    unset($credentials);
    echo 'RESULT: '.$result.PHP_EOL;
    echo 'Class setup complete. Publishing access and real-device pass acceptance are separate checks.'.PHP_EOL;
}

// Allow local unit tests to load functions without executing setup.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    ini_set('zend.exception_ignore_args', '1');
    error_reporting(0);
    try { setupMain(array_slice($_SERVER['argv'] ?? [], 1)); }
    catch (SetupFailure $e) { echo '[FAIL] '.$e->getMessage().PHP_EOL; exit(1); }
    catch (Throwable) { echo '[FAIL] SETUP_RUNTIME_ERROR — Network, TLS or unexpected runtime failure (no sensitive details printed).'.PHP_EOL; exit(1); }
}
