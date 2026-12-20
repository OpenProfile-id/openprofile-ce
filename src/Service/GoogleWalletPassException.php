<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Fixed diagnostic references only. Never include a raw provider message or token. */
#[Exclude]
final class GoogleWalletPassException extends \RuntimeException
{
    public readonly string $reference;

    public function __construct(string $reference)
    {
        $this->reference = preg_match('/^google\.[a-z0-9_.]{1,80}$/D', $reference) === 1 ? $reference : 'google.unexpected';
        parent::__construct('Google Wallet issuance failed.');
    }

    public static function http(string $stage, int $status, #[\SensitiveParameter] string $body): self
    {
        if (!in_array($stage, ['oauth', 'object_create', 'object_update'], true) || $status < 100 || $status > 599) {
            return new self('google.unexpected');
        }
        $reference = 'google.'.$stage.'.http_'.$status;
        // Only a fixed classification can leave this method. A provider may
        // echo user data, so never put its actual message into the UI or log.
        $error = json_decode($body, true, 16);
        if (!is_array($error)) return new self($reference);
        if ($stage === 'oauth') {
            $reason = $error['error'] ?? null;
            if (is_string($reason) && in_array($reason, ['invalid_grant', 'invalid_client', 'invalid_scope', 'unauthorized_client', 'access_denied'], true)) $reference .= '.'.$reason;
        } else {
            $message = $error['error']['message'] ?? null;
            if (is_string($message)) {
                $reason = match (true) {
                    preg_match('/not approved|approval|review status|publishing access/i', $message) === 1 => 'approval_mentioned',
                    preg_match('/\b(?:logo|image|sourceUri|heroImage)\b/i', $message) === 1 => 'image_mentioned',
                    preg_match('/\b(?:classId|class id|pass class|object class)\b/i', $message) === 1 => 'class_mentioned',
                    preg_match('/\b(?:object id|resource id)\b/i', $message) === 1 => 'id_mentioned',
                    preg_match('/\b(?:url|uri)\b/i', $message) === 1 => 'url_mentioned',
                    default => null,
                };
                if ($reason !== null) $reference .= '.'.$reason;
            }
        }
        return new self($reference);
    }
}
