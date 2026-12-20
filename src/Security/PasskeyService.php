<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Passkey;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

final class PasskeyService
{
    public const MAX_KEYS = 10;
    private const SESSION_KEY = '_openprofile_passkey';
    private const TIMEOUT = 120;

    private readonly string $origin;
    private readonly string $rpId;
    private readonly CeremonyStepManagerFactory $steps;
    private readonly SerializerInterface $serializer;

    public function __construct(
        string $baseUrl,
        private readonly string $instanceName,
        private readonly EntityManagerInterface $em,
        private readonly TwoFactorSession $securityState,
    ) {
        // Only the configured origin may issue challenges or use these credentials.
        $this->origin = rtrim($baseUrl, '/');
        $this->rpId = (string) parse_url($baseUrl, PHP_URL_HOST);
        $this->steps = new CeremonyStepManagerFactory();
        $this->steps->setAllowedOrigins([$this->origin]);
        $this->serializer = (new WebauthnSerializerFactory(new AttestationStatementSupportManager()))->create();
    }

    public function accepts(Request $request): bool
    {
        return $this->rpId !== '' && $request->isSecure()
            && $request->getSchemeAndHttpHost() === $this->origin
            && $request->headers->get('Origin') === $this->origin;
    }

    public function beginLogin(SessionInterface $session): string
    {
        // No allow-list or email lookup. The authenticator chooses a discoverable credential.
        return $this->issue($session, new PublicKeyCredentialRequestOptions(
            random_bytes(32), $this->rpId, userVerification: 'required', timeout: self::TIMEOUT * 1000,
        ));
    }

    public function beginRegistration(SessionInterface $session, User $user, string $label): string
    {
        $keys = $this->em->getRepository(Passkey::class)->findBy(['user' => $user]);
        if (count($keys) >= self::MAX_KEYS) throw new \LengthException();
        $exclude = [];
        $handle = null;
        foreach ($keys as $key) {
            $record = $this->record($key);
            $handle ??= $record->userHandle;
            $exclude[] = $record->getPublicKeyCredentialDescriptor();
        }
        // Keep the handle opaque and stable across devices and email changes.
        $options = new PublicKeyCredentialCreationOptions(
            new PublicKeyCredentialRpEntity($this->instanceName, $this->rpId),
            new PublicKeyCredentialUserEntity($user->getEmail(), $handle ?? random_bytes(32), $user->getEmail()),
            random_bytes(32),
            [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)],
            new AuthenticatorSelectionCriteria(userVerification: 'required', residentKey: 'required'),
            attestation: 'none', excludeCredentials: $exclude, timeout: self::TIMEOUT * 1000,
        );
        return $this->issue($session, $options, $user, $label);
    }

    public function finishRegistration(SessionInterface $session, User $user, string $json): ?Passkey
    {
        $pending = $this->consume($session, $user);
        if ($pending === null) return null;
        $options = $this->serializer->deserialize($pending['options'], PublicKeyCredentialCreationOptions::class, 'json');
        try {
            $credential = $this->parseCredential($json);
            if (!$credential->response instanceof AuthenticatorAttestationResponse) return null;
            $record = (new AuthenticatorAttestationResponseValidator($this->steps->creationCeremony()))
                ->check($credential->response, $options, $this->rpId);
            if (!hash_equals($record->publicKeyCredentialId, $credential->rawId)) return null;
        } catch (\Throwable) {
            // Invalid CBOR, client data and attestation details must never reach the client or logs.
            return null;
        }

        $keys = $this->em->getRepository(Passkey::class);
        if ($keys->count(['user' => $user]) >= self::MAX_KEYS || $keys->find(Passkey::idFor($credential->rawId))) return null;
        return new Passkey($user, $pending['label'], $credential->rawId, $this->serializer->serialize($record, 'json'));
    }

    public function finishLogin(SessionInterface $session, string $json): ?User
    {
        $pending = $this->consume($session);
        if ($pending === null) return null;
        $options = $this->serializer->deserialize($pending['options'], PublicKeyCredentialRequestOptions::class, 'json');
        try {
            $credential = $this->parseCredential($json);
        } catch (\Throwable) {
            return null;
        }
        if (!$credential->response instanceof AuthenticatorAssertionResponse) return null;
        $key = $this->em->find(Passkey::class, Passkey::idFor($credential->rawId));
        if (!$key || $key->getUser()->isSuspended() || !$key->getUser()->isVerified()) return null;

        $record = $this->record($key);
        if (!hash_equals($record->publicKeyCredentialId, $credential->rawId)) return null;
        try {
            // A null preselected user requires a matching, nonempty userHandle in the assertion.
            $record = (new AuthenticatorAssertionResponseValidator($this->steps->requestCeremony()))
                ->check($record, $credential->response, $options, $this->rpId, null);
        } catch (\Throwable) {
            return null;
        }
        $key->markUsed($this->serializer->serialize($record, 'json'));
        $this->em->flush();
        return $key->getUser();
    }

    private function record(Passkey $key): CredentialRecord
    {
        return $this->serializer->deserialize($key->credential(), CredentialRecord::class, 'json');
    }

    private function parseCredential(string $json): PublicKeyCredential
    {
        if ($json === '' || strlen($json) > 65536) throw new \InvalidArgumentException();
        $credential = $this->serializer->deserialize($json, PublicKeyCredential::class, 'json');
        if ($credential->rawId === '' || strlen($credential->rawId) > 1023
            || $credential->response->clientDataJSON->origin !== $this->origin
            || $credential->response->clientDataJSON->crossOrigin) {
            throw new \InvalidArgumentException();
        }
        return $credential;
    }

    private function issue(SessionInterface $session, PublicKeyCredentialOptions $options, ?User $user = null, ?string $label = null): string
    {
        $json = $this->serializer->serialize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
        $session->set(self::SESSION_KEY, [
            'options' => $json, 'expires' => time() + self::TIMEOUT, 'label' => $label,
            'binding' => $user ? $this->securityState->binding($user) : null,
        ]);
        return $json;
    }

    /** @return array{options: string, label: ?string}|null */
    private function consume(SessionInterface $session, ?User $user = null): ?array
    {
        // Consume before parsing even a malformed response. Each attempt gets one challenge.
        $pending = $session->remove(self::SESSION_KEY);
        if (!is_array($pending) || $pending['expires'] <= time()) return null;
        $binding = $user ? $this->securityState->binding($user) : null;
        return $pending['binding'] === $binding ? $pending : null;
    }
}
