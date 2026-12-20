<?php

declare(strict_types=1);

namespace App\Service;

/** Presentation allowlist, applied after server-owned evidence is resolved. */
final class PublicProfileProofs
{
    public const LABELS = [
        'github' => 'GitHub',
        'linkedin' => 'LinkedIn',
        'orcid' => 'ORCID',
        'website' => 'Website confirmed',
    ];

    /** @param array<string,mixed> $payload @return list<array<string,mixed>> */
    public static function read(array $payload): array
    {
        $result = [];
        $now = new \DateTimeImmutable();
        foreach (array_slice(is_array($payload['proofs'] ?? null) ? $payload['proofs'] : [], 0, 128) as $row) {
            if (!is_array($row) || (array_key_exists('public', $row) && $row['public'] !== true) || (array_key_exists('status', $row) && $row['status'] !== 'verified')) continue;
            $kind = $row['kind'] ?? null;
            if (!is_string($kind) || !isset(self::LABELS[$kind])) continue;
            $checked = self::date($row['verifiedAt'] ?? null);
            $expires = self::date($row['expiresAt'] ?? null);
            if (!$checked || !$expires || $expires <= $now || $expires <= $checked || $checked > $now->modify('+2 minutes')) continue;
            $subject = self::text($row['subject'] ?? '', 2048);
            if ($kind === 'linkedin') $subject = 'LinkedIn account';
            if ($subject === '') continue;
            $proof = [
                'id' => self::text($row['id'] ?? '', 64),
                'kind' => $kind,
                'label' => self::LABELS[$kind],
                'subject' => $subject,
                'verifiedAt' => $checked->format(DATE_ATOM),
                'expiresAt' => $expires->format(DATE_ATOM),
            ];
            $url = $kind === 'linkedin' ? null : self::url($row['url'] ?? null);
            if ($kind === 'orcid') {
                $url = OrcidIdentifier::url($row['subject'] ?? null);
                if ($url === null || ($row['url'] ?? null) !== $url) continue;
            }
            if ($kind === 'website') {
                $url = self::websiteUrl($row['url'] ?? null);
                if ($url === null || $url !== self::websiteUrl($subject)) continue;
            }
            if ($url !== null) $proof['url'] = $url;
            if ($kind === 'linkedin' && ($row['profileLinkSource'] ?? null) === 'self_published') {
                $profileLink = self::linkedInProfileUrl($row['profileLink'] ?? null);
                if ($profileLink !== null) {
                    $proof['profileLink'] = $profileLink;
                    $proof['profileLinkSource'] = 'self_published';
                }
            }
            $result[] = $proof;
        }
        return $result;
    }

    /** Derived only from the displayed public links and live server evidence.
     * @param array<string,mixed> $payload
     * @return array<string,array<string,mixed>> Original link URL => current proof.
     */
    public static function websiteLinks(array $payload): array
    {
        $proofs = [];
        foreach (self::read($payload) as $proof) {
            if ($proof['kind'] === 'website') $proofs[$proof['url']] ??= $proof;
        }
        $result = [];
        foreach (array_slice(is_array($payload['links'] ?? null) ? $payload['links'] : [], 0, 128) as $link) {
            if (!is_array($link) || (array_key_exists('public', $link) && $link['public'] !== true)) continue;
            $url = self::websiteUrl($link['url'] ?? null);
            if ($url !== null && isset($proofs[$url])) $result[$link['url']] = $proofs[$url];
        }
        return $result;
    }

    /** Canonicalize only safe HTTPS origin syntax and an empty root path.
     * Keep path/query bytes exact: one confirmed page cannot mark another page,
     * a subdomain, an unobserved redirect source or an arbitrary fragment.
     */
    public static function websiteUrl(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7F\\\\#]/', $value)) return null;
        if (!preg_match('~\Ahttps://([^/?#]+)(/[^?#]*)?(\?[^#]*)?\z~Di', $value, $match)) return null;
        if (!preg_match('/\A([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+)(?::([0-9]+))?\z/Di', $match[1], $authority)) return null;
        if (strlen($authority[1]) > 253 || isset($authority[2]) && $authority[2] !== '443') return null;
        return 'https://'.strtolower($authority[1]).(($match[2] ?? '') !== '' ? $match[2] : '/').($match[3] ?? '');
    }

    /** The namespace is an OpenProfile extension, not a Schema.org identity claim. */
    public static function jsonLd(array $payload): array
    {
        return array_map(static fn (array $proof): array => array_filter([
            '@type' => 'op:VerificationEvidence',
            'op:kind' => $proof['kind'],
            'op:label' => $proof['label'],
            'op:subject' => $proof['subject'],
            'op:url' => isset($proof['url']) ? ['@id' => $proof['url']] : null,
            'op:verifiedAt' => $proof['verifiedAt'],
            'op:expiresAt' => $proof['expiresAt'],
        ], static fn (mixed $value): bool => $value !== null), self::read($payload));
    }

    public static function summary(array $payload): string
    {
        $lines = [];
        foreach (self::read($payload) as $proof) {
            $lines[] = $proof['label'].': '.$proof['subject']
                .(isset($proof['url']) && $proof['url'] !== $proof['subject'] ? ' ('.$proof['url'].')' : '')
                .' — checked '.$proof['verifiedAt'].'; expires '.$proof['expiresAt'];
        }
        if ($lines === []) return '';
        $lines[] = 'These confirm the stated connection only. Check the current profile for revocations.';
        return implode("\n", $lines);
    }

    /** A navigation link supplied by the owner; never a provider-verified URL. */
    public static function linkedInProfileUrl(mixed $value): ?string
    {
        return is_string($value) && preg_match('~\Ahttps://(?:www\.)?linkedin\.com/in/[A-Za-z0-9][A-Za-z0-9-]{0,199}/?\z~Di', $value) ? $value : null;
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) return null;
        try { return new \DateTimeImmutable($value); } catch (\Exception) { return null; }
    }

    private static function text(mixed $value, int $limit): string
    {
        return is_string($value) ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value)), 0, $limit) : '';
    }

    private static function url(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7F\\\\]/', $value)) return null;
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return null;
        return $value;
    }
}
