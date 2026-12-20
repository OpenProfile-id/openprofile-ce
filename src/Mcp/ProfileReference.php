<?php

declare(strict_types=1);

namespace App\Mcp;

/** Resolve identifiers, not network destinations. Never fetch a supplied URL. */
final class ProfileReference
{
    /** @return array{kind:string,value:string}|null */
    public static function parse(string $reference, string $baseUrl): ?array
    {
        $reference = trim($reference);
        if ($reference === '' || strlen($reference) > 512 || preg_match('/[^\x21-\x7e]/', $reference)) return null;
        if (str_contains($reference, '/') || str_contains($reference, ':')) {
            $base = parse_url($baseUrl);
            if (!is_array($base) || !isset($base['scheme'], $base['host'])) return null;
            if (!str_contains($reference, '://')) $reference = $base['scheme'].'://'.$reference;
            $url = parse_url($reference);
            if (!is_array($url) || array_key_exists('user', $url) || array_key_exists('pass', $url)
                || array_key_exists('query', $url) || array_key_exists('fragment', $url)
                || self::origin($url) !== self::origin($base) || self::origin($base) === null) return null;
            $prefix = rtrim($base['path'] ?? '', '/').'/';
            $path = $url['path'] ?? '';
            if (!str_starts_with($path, $prefix)) return null;
            $reference = substr($path, strlen($prefix));
            if (str_ends_with($reference, '/')) $reference = substr($reference, 0, -1);
            $reference = preg_replace('/\.(?:jscontact\.json|jsonld|json|md|vcf|qr|asc)\z/', '', $reference) ?? '';
            if (str_starts_with($reference, 'id/')) {
                $id = substr($reference, 3);
                return self::isId($id) ? ['kind'=>'id', 'value'=>$id] : null;
            }
            // A plain profile URL must have exactly one path component.
            if (str_contains($reference, '/') || self::isId($reference)) return null;
        }
        if (self::isId($reference)) return ['kind'=>'id','value'=>$reference];
        $handle = strtolower($reference);
        return preg_match('/\A[a-z0-9][a-z0-9-]{1,28}[a-z0-9]\z/', $handle) === 1
            ? ['kind'=>'handle','value'=>$handle] : null;
    }

    private static function isId(string $value): bool
    {
        return preg_match('/\A(?:per|org)_[a-z0-9_]{1,36}\z/', $value) === 1;
    }

    /** Strict same-instance Origin check. Requests without Origin are native/server clients. */
    public static function allowsOrigin(?string $origin, string $baseUrl): bool
    {
        if ($origin === null) return true;
        if ($origin === '' || strlen($origin) > 512 || preg_match('/[^\x21-\x7e]/', $origin)) return false;
        $candidate = parse_url($origin);
        $base = parse_url($baseUrl);
        if (!is_array($candidate) || !is_array($base) || array_diff(array_keys($candidate), ['scheme','host','port']) !== []) return false;
        return self::origin($candidate) !== null && self::origin($candidate) === self::origin($base);
    }

    private static function origin(array $url): ?array
    {
        $scheme = strtolower($url['scheme'] ?? '');
        $host = strtolower($url['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') return null;
        return [$scheme, $host, $url['port'] ?? ($scheme === 'https' ? 443 : 80)];
    }
}
