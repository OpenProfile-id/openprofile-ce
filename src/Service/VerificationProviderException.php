<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Fixed operator diagnostics only; never wraps a raw provider exception. */
#[Exclude]
final class VerificationProviderException extends \RuntimeException
{
    public function __construct(public readonly string $stage, public readonly string $reason)
    {
        parent::__construct('The account provider could not complete this connection.');
    }

    /** Translate only documented error identifiers, never provider descriptions. */
    public static function providerReason(mixed $error): ?string
    {
        return is_string($error) ? match ($error) {
            'invalid_client', 'invalid_client_id', 'invalid_client_secret', 'incorrect_client_credentials' => 'invalid_client',
            'invalid_grant', 'bad_verification_code' => 'invalid_grant',
            'invalid_redirect_uri', 'redirect_uri_mismatch' => 'redirect_mismatch',
            'invalid_scope', 'insufficient_scope' => 'invalid_scope',
            'unauthorized_client', 'access_denied' => 'access_denied',
            'temporarily_unavailable', 'server_error' => 'provider_unavailable',
            'invalid_request' => 'invalid_request',
            default => null,
        } : null;
    }

    /** Safe to include in a callback URL: both parts are fixed application codes. */
    public static function diagnostic(string $stage, ?string $reason): ?string
    {
        $stages = ['state', 'profile_access', 'authorization', 'provider', 'token_exchange', 'signing_keys', 'id_token', 'provider_profile'];
        $reasons = [
            'state_rejected', 'account_already_bound', 'access_denied', 'validation_failed', 'request_failed',
            'authorization_rejected', 'invalid_response', 'invalid_client', 'invalid_grant', 'redirect_mismatch',
            'invalid_scope', 'provider_unavailable', 'invalid_request', 'request_rejected', 'rate_limited',
            'missing_id_token', 'subject_mismatch', 'invalid_id_token', 'malformed_token', 'invalid_context',
            'unsupported_signature', 'invalid_signing_keys', 'signing_key_not_found', 'invalid_signing_key',
            'invalid_signature', 'issuer_mismatch', 'invalid_subject', 'invalid_timestamps', 'nonce_missing',
            'nonce_mismatch', 'audience_mismatch', 'access_token_mismatch',
        ];
        return in_array($stage, $stages, true) && in_array($reason, $reasons, true) ? $stage.'.'.$reason : null;
    }
}
