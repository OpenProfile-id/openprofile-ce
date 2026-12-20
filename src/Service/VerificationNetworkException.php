<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Fixed diagnostics only: never carries a response, URL, DNS answer or chained exception. */
#[Exclude]
final class VerificationNetworkException extends \RuntimeException
{
    private const MESSAGES = [
        'dns.lookup_failed' => 'The server could not read the domain\'s DNS records. Try again; if it repeats, ask the profile operator to check the server\'s DNS resolver.',
        'dns.unavailable' => 'DNS lookups are unavailable on this server. Ask the profile operator to enable DNS support.',
        'dns.alias_limit' => 'The domain has too many DNS aliases to check.',
        'dns.alias_invalid' => 'The domain returned an invalid DNS alias.',
        'dns.response_too_large' => 'The domain returned too many DNS records to check.',
        'dns.https_unavailable' => 'The DNS records could not be read over HTTPS. Ask the profile operator to check access to the configured public DNS resolver.',
        'dns.https_invalid_response' => 'The public DNS resolver returned an incomplete or invalid response. Try again; if it repeats, contact the profile operator.',
        'dns.https_rejected' => 'The public DNS resolver could not resolve this name. Check the domain’s DNS configuration and try again.',
        'dns.invalid_transport' => 'The DNS transport configuration is invalid. Ask the profile operator to select auto, native or https.',
        'website.request_failed' => 'The website could not be reached securely. Check that the page is publicly accessible over HTTPS and try again.',
        'website.timeout' => 'The website took too long to respond. Try again later.',
        'website.unavailable' => 'The website is temporarily unavailable. Try again later.',
        'website.rate_limited' => 'The website is limiting verification requests. Wait a little and try again.',
        'website.access_denied' => 'The website blocked the verification request. Allow access to the page for OpenProfile and try again.',
        'verification.request_failed' => 'This confirmation could not be checked. Try again; if it repeats, contact the profile operator.',
    ];

    public readonly string $stage;
    public readonly string $reason;

    public function __construct(string $stage, string $reason)
    {
        if (!isset(self::MESSAGES[$stage.'.'.$reason])) {
            $stage = 'verification';
            $reason = 'request_failed';
        }
        $this->stage = $stage;
        $this->reason = $reason;
        parent::__construct(self::MESSAGES[$this->diagnostic()]);
    }

    public function diagnostic(): string
    {
        return $this->stage.'.'.$this->reason;
    }
}
