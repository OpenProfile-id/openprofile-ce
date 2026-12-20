<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Native DNS with an explicit, fixed HTTPS resolver fallback for public website hostnames. */
class VerificationDnsResolver
{
    private ?VerificationDnsHttps $https = null;
    private string $transport = 'auto';
    private bool $usingHttps = false;
    private float $httpsDeadline = 0;

    public function __construct(?VerificationDnsHttps $https = null, #[Autowire('%env(OPENPROFILE_DNS_TRANSPORT)%')] string $transport = 'auto')
    {
        if (!in_array($transport, ['auto', 'native', 'https'], true)) throw new VerificationNetworkException('dns', 'invalid_transport');
        $this->https = $https;
        $this->transport = $transport;
    }

    public function transport(): string { return $this->transport; }

    /** @return list<string> */
    public function addresses(string $host): array
    {
        $records = $this->resolve($this->domain($host), DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) $addresses[] = $ip;
        }
        return array_values(array_unique($addresses));
    }

    /** @return list<array<string,mixed>> */
    protected function records(string $host, int $type): array
    {
        $records = [];
        // A combined native query discards all answers if any requested type
        // fails. Query required types separately and keep failing closed when
        // either address family fails; a missing AAAA record is an empty result,
        // not an error. Optional CNAME lookups cannot spoil a complete answer.
        foreach ([DNS_A, DNS_AAAA] as $wanted) {
            if (($type & $wanted) !== 0) {
                $answer = $this->query($host, $wanted);
                foreach ($answer as $record) {
                    // A later family failure must not discard a known unsafe
                    // native answer in favour of a public HTTPS answer.
                    $address = $record['ip'] ?? $record['ipv6'] ?? null;
                    if (is_string($address) && !VerificationSafeHttp::publicAddress($address)) {
                        throw new \InvalidArgumentException('Local, private and reserved network addresses cannot be verified.');
                    }
                    if (($record['type'] ?? null) === 'CNAME') {
                        try {
                            $target = VerificationDnsMessage::publicName((string) ($record['target'] ?? ''));
                            $this->domain($target);
                        } catch (\InvalidArgumentException) {
                            throw new VerificationNetworkException('dns', 'alias_invalid');
                        }
                    }
                }
                array_push($records, ...$answer);
            }
        }
        if ($records === [] && ($type & DNS_CNAME) !== 0) {
            $records = $this->query($host, DNS_CNAME);
        }
        return $records;
    }

    /** Native boundary, separate from alias following for deterministic tests.
     * @return list<array<string,mixed>>
     */
    protected function query(string $host, int $type): array
    {
        if ($this->usingHttps) {
            if ($this->https === null) throw new VerificationNetworkException('dns', 'https_unavailable');
            return $this->https->query($host, $type, $this->httpsDeadline - microtime(true));
        }
        return $this->nativeQuery($host, $type);
    }

    /** @return list<array<string,mixed>> */
    protected function nativeQuery(string $host, int $type): array
    {
        if (!function_exists('dns_get_record')) throw new VerificationNetworkException('dns', 'unavailable');
        // An absolute name avoids resolver search-suffix expansion.
        $records = @dns_get_record(rtrim($host, '.').'.', $type);
        if ($records === false) throw new VerificationNetworkException('dns', 'lookup_failed');
        return $records;
    }

    /** Never combine a successful native family with an HTTPS fallback family. */
    private function resolve(string $host, int $type): array
    {
        $this->usingHttps = $this->transport === 'https';
        $this->httpsDeadline = microtime(true) + 18;
        try {
            try {
                return $this->lookup($host, $type);
            } catch (VerificationNetworkException $error) {
                if ($this->transport !== 'auto' || $this->https === null
                    || !in_array($error->diagnostic(), ['dns.lookup_failed', 'dns.unavailable'], true)) throw $error;
                $this->usingHttps = true;
                $this->httpsDeadline = microtime(true) + 18;
                return $this->lookup($host, $type);
            }
        } finally {
            $this->usingHttps = false;
            $this->httpsDeadline = 0;
        }
    }

    /** Follow DNS aliases explicitly with a bounded query count and no HTTP. */
    private function lookup(string $host, int $type): array
    {
        $pending = [$host];
        $visited = [];
        $answers = [];
        while ($pending !== []) {
            $name = array_shift($pending);
            if (isset($visited[$name])) continue;
            if (count($visited) >= 8) throw new VerificationNetworkException('dns', 'alias_limit');
            $visited[$name] = true;
            foreach ($this->records($name, $type | DNS_CNAME) as $record) {
                if (($record['type'] ?? null) === 'CNAME') {
                    $target = strtolower(rtrim((string) ($record['target'] ?? ''), '.'));
                    try {
                        $target = $this->domain($target);
                    } catch (\InvalidArgumentException) {
                        throw new VerificationNetworkException('dns', 'alias_invalid');
                    }
                    if (!isset($visited[$target])) $pending[] = $target;
                } else {
                    $answers[] = $record;
                    if (count($answers) > 128) throw new VerificationNetworkException('dns', 'response_too_large');
                }
            }
        }
        return $answers;
    }

    public function domain(string $input): string
    {
        $domain = mb_strtolower(rtrim(trim($input), '.'));
        if (strlen($domain) > 1024 || $domain === '') throw new \InvalidArgumentException('Enter a domain such as example.com, without a URL or path.');
        if (preg_match('/[^\x00-\x7f]/', $domain)) {
            if (!function_exists('idn_to_ascii')) throw new \InvalidArgumentException('Enter this domain in its ASCII (punycode) form.');
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) throw new \InvalidArgumentException('Enter a valid domain.');
            $domain = strtolower($ascii);
        }
        if (strlen($domain) > 253 || !str_contains($domain, '.') || filter_var($domain, FILTER_VALIDATE_IP)
            || !preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/D', $domain)
            || preg_match('/\.(?:localhost|local|internal|test|invalid|example|onion|lan|home)\z/D', $domain)
            || str_ends_with($domain, '.home.arpa')
            || preg_match('/\.[0-9]+\z/D', $domain)) {
            throw new \InvalidArgumentException('Enter a public domain such as example.com, without a URL, port or path.');
        }
        return $domain;
    }
}
