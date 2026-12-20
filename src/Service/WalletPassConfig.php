<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Operator-controlled configuration. No credentials enter the workspace bootstrap. */
final class WalletPassConfig
{
    public function __construct(
        private readonly string $baseUrl,
        #[Autowire(param: 'kernel.project_dir')] private readonly string $projectDir,
        #[Autowire('%env(bool:OPENPROFILE_APPLE_WALLET_ENABLED)%')] private readonly bool $appleEnabled = false,
        #[Autowire('%env(OPENPROFILE_APPLE_WALLET_PASS_TYPE_ID)%')] private readonly string $applePassTypeId = '',
        #[Autowire('%env(OPENPROFILE_APPLE_WALLET_TEAM_ID)%')] private readonly string $appleTeamId = '',
        #[Autowire('%env(OPENPROFILE_APPLE_WALLET_CERTIFICATE)%')] private readonly string $appleCertificate = '',
        #[Autowire('%env(OPENPROFILE_APPLE_WALLET_CERTIFICATE_PASSWORD)%')] #[\SensitiveParameter] private readonly string $appleCertificatePassword = '',
        #[Autowire('%env(OPENPROFILE_APPLE_WALLET_WWDR)%')] private readonly string $appleWwdr = '',
        #[Autowire('%env(bool:OPENPROFILE_GOOGLE_WALLET_ENABLED)%')] private readonly bool $googleEnabled = false,
        #[Autowire('%env(OPENPROFILE_GOOGLE_WALLET_ISSUER_ID)%')] private readonly string $googleIssuerId = '',
        #[Autowire('%env(OPENPROFILE_GOOGLE_WALLET_CLASS_ID)%')] private readonly string $googleClassId = '',
        #[Autowire('%env(OPENPROFILE_GOOGLE_WALLET_SERVICE_ACCOUNT)%')] private readonly string $googleServiceAccount = '',
    ) {}

    /** Configuration readiness, not a certificate/issuer validation against Apple or Google. */
    public function available(string $provider): bool
    {
        if (!$this->safeBaseUrl()) return false;
        return match ($provider) {
            'apple' => $this->appleEnabled
                && preg_match('/^pass\.[A-Za-z0-9.-]{1,150}$/D', $this->applePassTypeId) === 1
                && preg_match('/^[A-Z0-9]{10}$/D', $this->appleTeamId) === 1
                && $this->secretPath($this->appleCertificate) !== null
                && $this->secretPath($this->appleWwdr) !== null
                && function_exists('openssl_cms_sign') && (class_exists(\ZipArchive::class) || class_exists(\PharData::class)),
            'google' => $this->googleEnabled
                && preg_match('/^[0-9]{1,30}$/D', $this->googleIssuerId) === 1
                && preg_match('/^'.preg_quote($this->googleIssuerId, '/').'\.[A-Za-z0-9_.-]{1,120}$/D', $this->googleClassId) === 1
                && $this->secretPath($this->googleServiceAccount) !== null,
            default => false,
        };
    }

    /** @return array{apple:bool,google:bool} */
    public function status(): array { return ['apple' => $this->available('apple'), 'google' => $this->available('google')]; }

    public function apple(): array
    {
        if (!$this->available('apple')) throw new \RuntimeException('Apple Wallet is not configured.');
        return ['passTypeId' => $this->applePassTypeId, 'teamId' => $this->appleTeamId,
            'certificate' => $this->secretPath($this->appleCertificate), 'password' => $this->appleCertificatePassword,
            'wwdr' => $this->secretPath($this->appleWwdr)];
    }

    public function google(): array
    {
        if (!$this->available('google')) throw new \RuntimeException('Google Wallet is not configured.');
        return ['issuerId' => $this->googleIssuerId, 'classId' => $this->googleClassId,
            'credentials' => $this->secretPath($this->googleServiceAccount)];
    }

    private function safeBaseUrl(): bool
    {
        $parts = parse_url($this->baseUrl);
        return filter_var($this->baseUrl, FILTER_VALIDATE_URL) !== false && is_array($parts)
            && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment']) && !preg_match('/[\x00-\x20\x7f]/', $this->baseUrl);
    }

    private function secretPath(string $file): ?string
    {
        if ($file === '' || !str_starts_with($file, '/')) return null;
        $path = realpath($file);
        $public = realpath($this->projectDir.'/public');
        if ($path === false || $public === false || !is_file($path) || !is_readable($path)
            || str_starts_with($path, $public.'/') || filesize($path) > 1024 * 1024) return null;
        return $path;
    }
}
