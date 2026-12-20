<?php

declare(strict_types=1);

namespace App\Enum;

/** A bounded presentation preference, independent of the public data schema. */
enum ProfileTheme: string
{
    case Original = 'original';
    case Dark = 'dark';
    case Paper = 'paper';
    case Midnight = 'midnight';
    case Ocean = 'ocean';
    case Forest = 'forest';
    case Rose = 'rose';
    case Leet = '1337';

    public static function resolve(mixed $value): self
    {
        if (!is_string($value)) return self::Original;
        return $value === 'matrix' ? self::Leet : (self::tryFrom($value) ?? self::Original);
    }
}
