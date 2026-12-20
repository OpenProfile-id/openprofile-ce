<?php

declare(strict_types=1);

namespace App\Service;

/** Shared draft/public rules for the optional personal Interests extension. */
final class ProfileInterests
{
    public const MAX_ITEMS = 10;
    public const MAX_NAME = 80;

    /** @return array{enabled:bool,items:list<array{id:string,name:string,public:bool}>} */
    public static function normalizeDraft(mixed $value): array
    {
        $extension = is_array($value) ? $value : [];
        return [
            'enabled' => ($extension['enabled'] ?? false) === true,
            'items' => self::rows($extension['items'] ?? null),
        ];
    }

    /** A draft always needs explicit per-row consent.
     * @return array{enabled:true,items:list<array{id:string,name:string}>}|null
     */
    public static function fromDraft(mixed $value): ?array
    {
        $extension = self::normalizeDraft($value);
        if (!$extension['enabled']) return null;
        $items = self::visible($extension['items']);
        return $items !== [] ? ['enabled' => true, 'items' => $items] : null;
    }

    /** Missing visibility is permitted only for an already-published row.
     * An explicit false or non-boolean flag never grants publication.
     * @param array<string,mixed> $payload
     * @return list<array{id:string,name:string}>
     */
    public static function publicEntries(array $payload, ?bool $personal = null): array
    {
        if (!($personal ?? (($payload['profileType'] ?? 'person') === 'person'))) return [];
        $extensions = is_array($payload['extensions'] ?? null) ? $payload['extensions'] : [];
        $extension = is_array($extensions['interests'] ?? null) ? $extensions['interests'] : [];
        if (($extension['enabled'] ?? false) !== true) return [];
        return self::visible(self::rows($extension['items'] ?? null, true));
    }

    /** Sanitize a response copy without changing stored drafts/publications.
     * $personal lets server readers enforce the actual entity type.
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    public static function cleanPayload(array $payload, ?bool $personal = null): array
    {
        if (!is_array($payload['extensions'] ?? null) || !array_key_exists('interests', $payload['extensions'])) return $payload;
        $items = self::publicEntries($payload, $personal);
        unset($payload['extensions']['interests']);
        if ($items !== []) $payload['extensions']['interests'] = ['enabled' => true, 'items' => $items];
        if ($payload['extensions'] === []) unset($payload['extensions']);
        return $payload;
    }

    /** @return list<array{id:string,name:string,public:bool}> */
    private static function rows(mixed $value, bool $published = false): array
    {
        if (!is_array($value) || !array_is_list($value)) return [];
        $out = [];
        $seen = [];
        foreach (array_slice($value, 0, self::MAX_ITEMS) as $index => $entry) {
            if (!is_array($entry) || array_is_list($entry)) continue;
            $rawId = $entry['id'] ?? null;
            $base = is_string($rawId) && preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $rawId)
                && !in_array($rawId, ['__proto__', 'constructor', 'prototype'], true) ? $rawId : 'interest-'.($index + 1);
            $id = $base;
            for ($suffix = 2; isset($seen[$id]); ++$suffix) {
                $ending = '_'.$suffix;
                $id = substr($base, 0, 100 - strlen($ending)).$ending;
            }
            $seen[$id] = true;
            $out[] = [
                'id' => $id,
                'name' => self::name($entry['name'] ?? null),
                'public' => array_key_exists('public', $entry) ? $entry['public'] === true : $published,
            ];
        }
        return $out;
    }

    private static function name(mixed $value): string
    {
        if (!is_string($value)) return '';
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        $value = trim(preg_replace('/[\s\x{FEFF}]+/u', ' ', $value) ?? '');
        return mb_substr($value, 0, self::MAX_NAME);
    }

    /** @param list<array{id:string,name:string,public:bool}> $rows
     * @return list<array{id:string,name:string}>
     */
    private static function visible(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($row['public'] && $row['name'] !== '') $out[] = ['id' => $row['id'], 'name' => $row['name']];
        }
        return $out;
    }
}
