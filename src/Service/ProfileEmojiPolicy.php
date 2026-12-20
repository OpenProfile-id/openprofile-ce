<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ProfileEmojiPolicy
{
    // Keep in sync with model.js. Digits, #, * and common typographic symbols
    // also have the Emoji property. Allow them as text, but not as emoji sequences.
    public const PATTERN = '/\p{Emoji}\x{FE0F}|[#*0-9]\x{20E3}|(?![#*0-9©®™‼⁉ℹ↔-↙])\p{Emoji}/u';
    public const MESSAGE = 'Emojis are only allowed in the bio.';

    public static function containsEmoji(string $value): bool
    {
        return preg_match(self::PATTERN, $value) !== 0;
    }

    /** @param array<string, mixed> $profile */
    public static function assertAllowed(array $profile): void
    {
        // Only the top-level biography (also the organization description) is exempt.
        if (is_string($profile['bio'] ?? null)) unset($profile['bio']);
        array_walk_recursive($profile, static function (mixed $value): void {
            if (is_string($value) && self::containsEmoji($value)) {
                throw new BadRequestHttpException(self::MESSAGE);
            }
        });
    }
}
