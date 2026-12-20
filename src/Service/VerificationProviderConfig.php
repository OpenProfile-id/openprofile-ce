<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class VerificationProviderConfig
{
    public function __construct(
        private readonly string $baseUrl,
        #[Autowire('%env(OPENPROFILE_GITHUB_CLIENT_ID)%')] private readonly string $githubClientId = '',
        #[Autowire('%env(OPENPROFILE_GITHUB_CLIENT_SECRET)%')] private readonly string $githubClientSecret = '',
        #[Autowire('%env(OPENPROFILE_LINKEDIN_CLIENT_ID)%')] private readonly string $linkedinClientId = '',
        #[Autowire('%env(OPENPROFILE_LINKEDIN_CLIENT_SECRET)%')] private readonly string $linkedinClientSecret = '',
        #[Autowire('%env(OPENPROFILE_ORCID_CLIENT_ID)%')] private readonly string $orcidClientId = '',
        #[Autowire('%env(OPENPROFILE_ORCID_CLIENT_SECRET)%')] private readonly string $orcidClientSecret = '',
    ) {}

    /** @return array<string,array{available:bool,reason:string}> */
    public function status(): array
    {
        $result = [];
        foreach (['github', 'linkedin', 'orcid'] as $provider) {
            $available = $this->available($provider);
            $result[$provider] = [
                'available' => $available,
                'reason' => $available ? '' : 'The profile operator has not configured this connection yet.',
            ];
        }
        return $result;
    }

    public function available(string $provider): bool
    {
        return in_array($provider, ['github', 'linkedin', 'orcid'], true)
            && $this->clientId($provider) !== '' && $this->clientSecret($provider) !== ''
            && $this->safeBaseUrl();
    }

    public function clientId(string $provider): string
    {
        return match ($provider) {
            'github' => trim($this->githubClientId),
            'linkedin' => trim($this->linkedinClientId),
            'orcid' => trim($this->orcidClientId),
            default => throw new \InvalidArgumentException('Unsupported account provider.'),
        };
    }

    public function clientSecret(string $provider): string
    {
        return match ($provider) {
            'github' => trim($this->githubClientSecret),
            'linkedin' => trim($this->linkedinClientSecret),
            'orcid' => trim($this->orcidClientSecret),
            default => throw new \InvalidArgumentException('Unsupported account provider.'),
        };
    }

    public function callbackUrl(string $provider): string
    {
        if (!in_array($provider, ['github', 'linkedin', 'orcid'], true) || !$this->safeBaseUrl()) {
            throw new \InvalidArgumentException('The operator must configure a valid HTTPS APP_BASE_URL.');
        }
        return rtrim($this->baseUrl, '/').'/verification/oauth/'.$provider.'/callback';
    }

    private function safeBaseUrl(): bool
    {
        $parts = parse_url($this->baseUrl);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment'])
            && (!isset($parts['path']) || in_array($parts['path'], ['', '/'], true));
    }
}
