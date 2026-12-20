<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\ProfileVerification;

final class WebsiteVerification
{
    public function __construct(private readonly VerificationSafeHttp $http, private readonly ProfileVerificationManager $proofs, private readonly string $baseUrl) {}

    public function profileUrl(Profile $profile): string
    {
        return rtrim($this->baseUrl, '/').'/'.$profile->getHandle();
    }

    /** Saved editor rows are the only user-selectable verification targets.
     * Listing them performs no DNS or HTTP requests and includes private rows.
     * @return list<array{id:string,label:string,url:string,public:bool,checkable:bool,reason:string}>
     */
    public function savedLinks(Profile $profile): array
    {
        $draft = $profile->getDraftData();
        $rows = ProfileStateSanitizer::linkRows($draft['links'] ?? null);
        $counts = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) $counts[$row['id']] = ($counts[$row['id']] ?? 0) + 1;
        }
        $links = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) continue;
            $id = is_string($row['id'] ?? null) && preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $row['id']) ? $row['id'] : '';
            $label = is_string($row['label'] ?? null) ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $row['label'])), 0, 50) : '';
            $url = is_string($row['url'] ?? null) ? trim($row['url']) : '';
            $reason = '';
            if ($id === '' || ($counts[$id] ?? 0) !== 1) $reason = 'Save this link again in Edit profile before checking it.';
            elseif (PublicProfileProofs::websiteUrl($url) === null) $reason = 'Use a public HTTPS page without credentials, a custom port or a fragment. Update this link in Edit profile.';
            elseif (strtolower((string) parse_url($url, PHP_URL_HOST)) === strtolower((string) parse_url($this->baseUrl, PHP_URL_HOST))) $reason = 'Choose a website outside this OpenProfile instance.';
            $links[] = ['id' => $id, 'label' => $label !== '' ? $label : 'Link '.($index + 1), 'url' => mb_substr($url, 0, 2048), 'public' => ($row['public'] ?? false) === true, 'checkable' => $reason === '', 'reason' => $reason];
        }
        return $links;
    }

    public function checkSavedLink(Profile $profile, string $linkId): ProfileVerification
    {
        if ($profile->isDeleted()) throw new \InvalidArgumentException('This profile is not available.');
        if ($linkId !== '') foreach ($this->savedLinks($profile) as $link) {
            if ($link['id'] !== $linkId) continue;
            if (!$link['checkable']) throw new \InvalidArgumentException($link['reason']);
            // Resolve at the time of the request. Browser URLs, other profiles'
            // rows and a removed link's old address cannot authorize a check.
            return $this->check($profile, $link['url']);
        }
        throw new \InvalidArgumentException('This saved profile link is no longer available. Save your links in Edit profile, then refresh this page.');
    }

    public function check(Profile $profile, string $input, bool $automatic = false): ProfileVerification
    {
        if ($profile->isDeleted()) throw new \InvalidArgumentException('This profile is not available.');
        $expected = $this->profileUrl($profile);
        $url = $this->http->normalizeUrl($input);
        $this->assertExternal($url);
        $result = $this->http->html($url);
        // A redirect proves the final page. It must not turn a self-link on this
        // OpenProfile instance into evidence of control over another website.
        $this->assertExternal($result['url']);
        if (!$this->hasBacklink($result['html'], $expected)) {
            throw new \InvalidArgumentException('No matching rel="me" link was found in the page HTML. Add a link to '.$expected.' and try again.');
        }
        $details = ['url' => $result['url'], 'profileUrl' => $expected];
        if ($automatic) $details['renewal'] = 'renewed';
        return $this->proofs->upsertVerified($profile, 'website', $result['url'], $details, new \DateTimeImmutable('+30 days'));
    }

    public function hasBacklink(string $html, string $profileUrl): bool
    {
        if (strlen($html) > VerificationSafeHttp::MAX_BYTES) return false;
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            // Never enable DTD loading or entity expansion. LIBXML_NONET also
            // prevents the HTML parser from performing its own network access.
            if (!$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return false;
            $xpath = new \DOMXPath($document);
            // Template contents and embedded/raw-text contexts do not establish
            // a backlink from the containing page, even if libxml exposes an
            // apparent <a> or <link> element inside them.
            $nodes = $xpath->query('//*[self::a or self::link][@href and @rel and not(ancestor::template or ancestor::script or ancestor::style or ancestor::iframe or ancestor::object or ancestor::embed or ancestor::textarea or ancestor::title)]');
            if ($nodes === false) return false;
            foreach ($nodes as $node) {
                if (!$node instanceof \DOMElement) continue;
                $rels = preg_split('/\s+/', strtolower(trim($node->getAttribute('rel')))) ?: [];
                if (!in_array('me', $rels, true)) continue;
                // Absolute exact URL, with an optional trailing slash. No
                // fragments, queries, lookalike domains, or document base URL.
                $href = trim($node->getAttribute('href'));
                if (in_array($href, [$profileUrl, rtrim($profileUrl, '/').'/'], true)) return true;
            }
            return false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function assertExternal(string $url): void
    {
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) === strtolower((string) parse_url($this->baseUrl, PHP_URL_HOST))) {
            throw new \InvalidArgumentException('Use a website outside this OpenProfile instance.');
        }
    }
}
