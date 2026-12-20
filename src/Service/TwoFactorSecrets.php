<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Domain-separated keys derived from the installation secret. No external service. */
final class TwoFactorSecrets
{
    private readonly string $encryptionKey;
    private readonly string $recoveryKey;

    public function __construct(#[Autowire('%kernel.secret%'), \SensitiveParameter] string $appSecret)
    {
        $this->encryptionKey = hash_hkdf('sha256', $appSecret, 32, 'openprofile/totp/encryption/v1');
        $this->recoveryKey = hash_hkdf('sha256', $appSecret, 32, 'openprofile/totp/recovery/v1');
    }

    public function encrypt(int $id, #[\SensitiveParameter] string $secret): string
    {
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, $iv, $tag, 'openprofile/totp/user/'.$id, 16);
        if ($cipher === false) throw new \RuntimeException('Two-factor encryption is unavailable.');
        return 'v1:'.base64_encode($iv.$tag.$cipher);
    }

    public function decrypt(int $id, #[\SensitiveParameter] string $encoded): string
    {
        $payload = str_starts_with($encoded, 'v1:') ? base64_decode(substr($encoded, 3), true) : false;
        if ($payload === false || strlen($payload) !== 60) throw new \RuntimeException('Invalid two-factor credential.');
        $secret = openssl_decrypt(substr($payload, 28), 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, substr($payload, 0, 12), substr($payload, 12, 16), 'openprofile/totp/user/'.$id);
        if (!is_string($secret) || !preg_match('/\A[A-Z2-7]{32}\z/D', $secret)) throw new \RuntimeException('Two-factor credential cannot be decrypted.');
        return $secret;
    }

    public function recoveryHash(int $id, #[\SensitiveParameter] string $code): ?string
    {
        if (strlen($code) > 40) return null;
        $normalized = strtoupper(str_replace(['-', ' '], '', trim($code)));
        if (!preg_match('/\A[0-9A-F]{24}\z/D', $normalized)) return null;
        return hash_hmac('sha256', $id.':'.$normalized, $this->recoveryKey);
    }

    /** @return array{codes: list<string>, hashes: list<string>} */
    public function recoveryCodes(int $id): array
    {
        $codes = []; $hashes = [];
        while (count($codes) < 10) {
            $code = implode('-', str_split(strtoupper(bin2hex(random_bytes(12))), 4));
            $hash = $this->recoveryHash($id, $code);
            if (in_array($hash, $hashes, true)) continue;
            $codes[] = $code; $hashes[] = $hash;
        }
        return ['codes' => $codes, 'hashes' => $hashes];
    }
}
