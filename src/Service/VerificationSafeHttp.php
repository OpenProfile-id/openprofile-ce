<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Fetches untrusted website URLs without permitting requests to internal services. */
final class VerificationSafeHttp
{
    public const MAX_BYTES = 1048576;

    public function __construct(#[Autowire(service: 'app.verification.http_client')] private readonly HttpClientInterface $http, private readonly VerificationDnsResolver $dns) {}

    /** @return array{url:string,html:string} */
    public function html(string $input): array
    {
        $url = $this->normalizeUrl($input);
        for ($hop = 0; $hop <= 3; ++$hop) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            $addresses = $this->dns->addresses($host);
            if ($addresses === [] || count($addresses) > 64) throw new \InvalidArgumentException('The website must resolve to a public internet address.');
            // Reject mixed public/private answers instead of choosing a convenient
            // public answer, then pin the checked address against DNS rebinding.
            foreach ($addresses as $address) {
                if (!self::publicAddress($address)) throw new \InvalidArgumentException('Local, private and reserved network addresses cannot be verified.');
            }
            $response = null;
            try {
                $response = $this->http->request('GET', $url, [
                    'headers' => ['Accept' => 'text/html, application/xhtml+xml', 'Accept-Encoding' => 'identity', 'User-Agent' => 'OpenProfile/1.0 website verification'],
                    'resolve' => [$host => $addresses[0]],
                    'max_redirects' => 0, 'timeout' => 8, 'max_duration' => 12, 'buffer' => false,
                    'no_proxy' => '*', 'verify_peer' => true, 'verify_host' => true,
                ]);
                $status = $response->getStatusCode();
                $headers = $response->getHeaders(false);
                if (in_array($status, [301, 302, 303, 307, 308], true)) {
                    if ($hop === 3 || !isset($headers['location'][0])) throw new \InvalidArgumentException('The website has too many redirects or a missing redirect destination.');
                    $url = $this->normalizeUrl($this->redirectUrl($url, $headers['location'][0]));
                    continue;
                }
                if ($status === 429) throw new VerificationNetworkException('website', 'rate_limited');
                if ($status === 401 || $status === 403) throw new VerificationNetworkException('website', 'access_denied');
                if ($status === 408) throw new VerificationNetworkException('website', 'timeout');
                if ($status >= 500 || $status === 425) throw new VerificationNetworkException('website', 'unavailable');
                if ($status !== 200) throw new \InvalidArgumentException('The website must return an accessible HTML page (HTTP 200).');
                $type = strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0]));
                if (!in_array($type, ['text/html', 'application/xhtml+xml'], true)) throw new \InvalidArgumentException('The website must return an HTML page.');
                if (isset($headers['content-length'][0]) && (int) $headers['content-length'][0] > self::MAX_BYTES) throw new \InvalidArgumentException('The HTML page is larger than 1 MB.');
                return ['url' => $url, 'html' => $this->boundedBody($response)];
            } catch (TimeoutExceptionInterface) {
                throw new VerificationNetworkException('website', 'timeout');
            } catch (TransportExceptionInterface) {
                throw new VerificationNetworkException('website', 'request_failed');
            } finally {
                $response?->cancel();
            }
        }
        throw new \InvalidArgumentException('The website could not be checked.');
    }

    public function normalizeUrl(string $input): string
    {
        $url = trim($input);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) throw new \InvalidArgumentException('Enter a valid HTTPS website URL.');
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new \InvalidArgumentException('Use an HTTPS website URL without credentials or a custom port.');
        }
        $host = $this->dns->domain($parts['host']);
        $path = $parts['path'] ?? '/';
        if ($path === '') $path = '/';
        return 'https://'.$host.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    public static function publicAddress(string $address): bool
    {
        $bytes = @inet_pton($address);
        if ($bytes === false) return false;
        if (strlen($bytes) === 4) {
            foreach (['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'] as $range) {
                if (self::inRange($bytes, $range)) return false;
            }
            return true;
        }
        // Only global unicast IPv6; exclude transition and special-purpose ranges.
        if (!self::inRange($bytes, '2000::/3')) return false;
        foreach (['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'] as $range) {
            if (self::inRange($bytes, $range)) return false;
        }
        return true;
    }

    private static function inRange(string $bytes, string $range): bool
    {
        [$network, $prefix] = explode('/', $range);
        $networkBytes = inet_pton($network);
        if ($networkBytes === false || strlen($networkBytes) !== strlen($bytes)) return false;
        $whole = intdiv((int) $prefix, 8);
        $bits = (int) $prefix % 8;
        if (substr($bytes, 0, $whole) !== substr($networkBytes, 0, $whole)) return false;
        return $bits === 0 || (ord($bytes[$whole]) & (255 << (8 - $bits))) === (ord($networkBytes[$whole]) & (255 << (8 - $bits)));
    }

    private function boundedBody(ResponseInterface $response): string
    {
        $body = '';
        foreach ($this->http->stream($response, 8) as $chunk) {
            if ($chunk->isTimeout()) throw new VerificationNetworkException('website', 'timeout');
            $body .= $chunk->getContent();
            if (strlen($body) > self::MAX_BYTES) throw new \InvalidArgumentException('The HTML page is larger than 1 MB.');
        }
        return $body;
    }

    private function redirectUrl(string $base, string $location): string
    {
        if ($location === '' || strlen($location) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $location)) throw new \InvalidArgumentException('The website sent an invalid redirect.');
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $location)) return $location;
        if (str_starts_with($location, '//')) return 'https:'.$location;
        $parts = parse_url($base);
        $origin = 'https://'.$parts['host'];
        if (str_starts_with($location, '/')) return $origin.$location;
        $path = $parts['path'] ?? '/';
        if (str_starts_with($location, '?')) return $origin.$path.$location;
        if (str_starts_with($location, '#')) return $base;
        $parent = substr($path, 0, (int) strrpos($path, '/') + 1);
        $segments = [];
        foreach (explode('/', $parent.$location) as $segment) {
            if ($segment === '..') array_pop($segments);
            elseif ($segment !== '.') $segments[] = $segment;
        }
        return $origin.implode('/', $segments);
    }
}
