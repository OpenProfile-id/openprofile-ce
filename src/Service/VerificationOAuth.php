<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\ProfileVerification;
use App\Entity\User;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class VerificationOAuth
{
    private const SESSION_KEY = 'openprofile.verification.oauth';

    public function __construct(
        private readonly VerificationProviderConfig $config,
        private readonly VerificationOAuthHttp $http,
        private readonly LinkedInIdTokenValidator $linkedin,
        private readonly ProfileVerificationManager $proofs,
    ) {}

    public function start(Profile $profile, User $user, string $provider, SessionInterface $session): string
    {
        if (!$profile->isPerson()) throw new \InvalidArgumentException('Account connections are available for personal profiles.');
        if (!$this->config->available($provider)) throw new \InvalidArgumentException('The profile operator has not configured this account connection yet.');
        $state = bin2hex(random_bytes(32));
        $verifier = self::base64url(random_bytes(48));
        // LinkedIn's confidential authorization-code flow does not request the
        // optional OIDC nonce. Record that choice explicitly in server state;
        // a missing/malformed session value must never relax a legacy check.
        $nonce = $provider === 'linkedin' ? null : bin2hex(random_bytes(32));
        // One connection at a time; a new attempt invalidates the previous one.
        $pending = [
            'state' => $state, 'provider' => $provider, 'profileId' => $profile->getPublicId(),
            'userId' => (string) $user->getId(), 'verifier' => $verifier, 'nonce' => $nonce,
            'expiresAt' => time() + 600,
        ];
        if ($provider === 'linkedin') $pending['nonceMode'] = 'not_requested';
        $session->set(self::SESSION_KEY, $pending);
        $query = [
            'client_id' => $this->config->clientId($provider),
            'redirect_uri' => $this->config->callbackUrl($provider),
            'response_type' => 'code', 'state' => $state,
        ];
        if ($provider === 'github') {
            $query += ['scope' => '', 'code_challenge' => self::base64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256', 'prompt' => 'select_account'];
            $endpoint = 'https://github.com/login/oauth/authorize';
        } elseif ($provider === 'linkedin') {
            $query += ['scope' => 'openid profile'];
            $endpoint = 'https://www.linkedin.com/oauth/v2/authorization';
        } else {
            $query += ['scope' => '/authenticate'];
            $endpoint = 'https://orcid.org/oauth/authorize';
        }
        return $endpoint.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** Consume before code exchange so a callback cannot be replayed. @return array<string,mixed> */
    public function consumeState(string $provider, string $state, User $user, SessionInterface $session): array
    {
        $pending = $session->get(self::SESSION_KEY);
        if (!is_array($pending) || !is_string($pending['state'] ?? null) || $state === '' || strlen($state) > 128
            || !hash_equals($pending['state'], $state) || ($pending['provider'] ?? null) !== $provider) {
            throw new \InvalidArgumentException('This account connection is no longer active. Start again.');
        }
        $session->remove(self::SESSION_KEY);
        if (($pending['userId'] ?? null) !== (string) $user->getId() || ($pending['expiresAt'] ?? 0) <= time()
            || !is_string($pending['profileId'] ?? null) || !is_string($pending['verifier'] ?? null)) {
            throw new \InvalidArgumentException('This account connection expired or belongs to another session. Start again.');
        }
        self::expectedNonce($pending);
        return $pending;
    }

    /** @param array<string,mixed> $pending */
    public function complete(Profile $profile, string $provider, string $code, array $pending): ProfileVerification
    {
        if (!$profile->isPerson() || $profile->isDeleted() || ($pending['profileId'] ?? null) !== $profile->getPublicId()
            || ($pending['provider'] ?? null) !== $provider || !$this->config->available($provider)
            || $code === '' || strlen($code) > 4096 || preg_match('/[\x00-\x20\x7f]/', $code)) {
            throw new \InvalidArgumentException('This account connection could not be completed. Start again.');
        }
        $nonce = self::expectedNonce($pending);
        $body = [
            'grant_type' => 'authorization_code', 'client_id' => $this->config->clientId($provider),
            'client_secret' => $this->config->clientSecret($provider), 'redirect_uri' => $this->config->callbackUrl($provider), 'code' => $code,
        ];
        if ($provider === 'github') $body['code_verifier'] = $pending['verifier'];
        $endpoint = match ($provider) {
            'github' => 'https://github.com/login/oauth/access_token',
            'linkedin' => 'https://www.linkedin.com/oauth/v2/accessToken',
            'orcid' => 'https://orcid.org/oauth/token',
        };
        $tokens = $this->providerJson('token_exchange', 'POST', $endpoint, ['body' => $body]);
        $accessToken = $tokens['access_token'] ?? null;
        $tokenType = $tokens['token_type'] ?? null;
        if (!is_string($accessToken) || $accessToken === '' || strlen($accessToken) > 8192 || preg_match('/[\x00-\x20\x7f]/', $accessToken)
            || (array_key_exists('token_type', $tokens) && (!is_string($tokenType) || strtolower($tokenType) !== 'bearer'))) {
            throw new VerificationProviderException('token_exchange', 'invalid_response');
        }
        if ($provider === 'orcid') {
            $id = $tokens['orcid'] ?? null;
            $url = OrcidIdentifier::url($id);
            $scope = $tokens['scope'] ?? null;
            if ($url === null || !is_string($tokenType) || !is_string($scope)
                || !in_array('/authenticate', preg_split('/\s+/', trim($scope)), true)) {
                throw new VerificationProviderException('token_exchange', 'invalid_response');
            }
            // The confidential code exchange supplies the authenticated iD.
            // Do not fetch a record or retain access/refresh tokens or the name.
            return $this->proofs->upsertVerified($profile, 'orcid', $id, ['url' => $url], new \DateTimeImmutable('+180 days'));
        }
        if ($provider === 'github') {
            $account = $this->providerJson('provider_profile', 'GET', 'https://api.github.com/user', ['headers' => ['Authorization' => 'Bearer '.$accessToken, 'X-GitHub-Api-Version' => '2022-11-28']]);
            $id = $account['id'] ?? null;
            $login = $account['login'] ?? null;
            if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', (string) $id)
                || !is_string($login) || !preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,37}[a-zA-Z0-9])?\z/D', $login)
                || ($account['type'] ?? null) !== 'User' || ($account['html_url'] ?? null) !== 'https://github.com/'.$login) {
                throw new VerificationProviderException('provider_profile', 'invalid_response');
            }
            // Only a stable numeric ID binds the proof. Login is display-only;
            // email, repositories and names are neither requested nor imported.
            return $this->proofs->upsertVerified($profile, 'github', (string) $id, ['login' => $login, 'url' => $account['html_url']], new \DateTimeImmutable('+180 days'));
        }
        $idToken = $tokens['id_token'] ?? null;
        if (!is_string($idToken)) throw new VerificationProviderException('id_token', 'missing_id_token');
        $jwks = $this->providerJson('signing_keys', 'GET', 'https://www.linkedin.com/oauth/openid/jwks');
        try {
            $claims = $this->linkedin->validate($idToken, $jwks, $this->config->clientId('linkedin'), $nonce, $accessToken);
        } catch (LinkedInTokenValidationException $error) {
            throw new VerificationProviderException('id_token', $error->reason);
        } catch (\InvalidArgumentException) {
            throw new VerificationProviderException('id_token', 'invalid_id_token');
        }
        $account = $this->providerJson('provider_profile', 'GET', 'https://api.linkedin.com/v2/userinfo', ['headers' => ['Authorization' => 'Bearer '.$accessToken]]);
        if (!is_string($account['sub'] ?? null) || !hash_equals($claims['sub'], $account['sub'])) throw new VerificationProviderException('provider_profile', 'subject_mismatch');
        // OIDC provides no public LinkedIn profile URL. Never certify a manually
        // entered link or import the private name, photo, email or other claims.
        return $this->proofs->upsertVerified($profile, 'linkedin', $claims['sub'], [], new \DateTimeImmutable('+180 days'));
    }

    /** @param array<string,mixed> $pending */
    private static function expectedNonce(array $pending): ?string
    {
        if (array_key_exists('nonceMode', $pending)) {
            if (($pending['provider'] ?? null) !== 'linkedin' || $pending['nonceMode'] !== 'not_requested'
                || !array_key_exists('nonce', $pending) || $pending['nonce'] !== null) {
                throw new \InvalidArgumentException('This account connection has invalid session details. Start again.');
            }
            return null;
        }
        // Connections started before this change requested a nonce. They must
        // still validate that exact value; never fall back based on the token.
        if (!is_string($pending['nonce'] ?? null) || $pending['nonce'] === '') {
            throw new \InvalidArgumentException('This account connection has invalid session details. Start again.');
        }
        return $pending['nonce'];
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @param array<string,mixed> $options @return array<string,mixed> */
    private function providerJson(string $stage, string $method, string $url, array $options = []): array
    {
        try {
            return $this->http->json($method, $url, $options);
        } catch (VerificationProviderException $error) {
            throw new VerificationProviderException($stage, $error->reason);
        } catch (\RuntimeException|TransportExceptionInterface) {
            throw new VerificationProviderException($stage, 'request_failed');
        }
    }
}
