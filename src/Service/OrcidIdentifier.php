<?php

declare(strict_types=1);

namespace App\Service;

/** ORCID's canonical iD syntax and ISO 7064 MOD 11-2 checksum, not account evidence. */
final class OrcidIdentifier
{
    public static function isValid(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{4}-[0-9]{4}-[0-9]{3}[0-9X]\z/D', $value)) return false;
        $digits = str_replace('-', '', $value);
        $total = 0;
        for ($i = 0; $i < 15; ++$i) $total = ($total + (int) $digits[$i]) * 2;
        $check = (12 - $total % 11) % 11;
        return $digits[15] === ($check === 10 ? 'X' : (string) $check);
    }

    public static function url(mixed $value): ?string
    {
        return self::isValid($value) ? 'https://orcid.org/'.$value : null;
    }
}
