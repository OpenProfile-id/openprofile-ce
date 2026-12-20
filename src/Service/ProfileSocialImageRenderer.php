<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ProfileTheme;
use GdImage;
use Symfony\Component\String\UnicodeString;

/** Draws an Open Graph image entirely from local, public inputs. */
final class ProfileSocialImageRenderer
{
    public const WIDTH = 1200;
    public const HEIGHT = 630;
    private const ASSETS = __DIR__.'/../../resources/social/';
    private const MONO = self::ASSETS.'DejaVuSansMono-Bold.ttf';

    public function available(): bool
    {
        return function_exists('imagepng') && function_exists('imagecreatefrompng') && function_exists('imagecreatefromstring')
            && function_exists('imagettftext') && function_exists('imagettfbbox');
    }

    public function render(ProfileTheme $theme, string $name, string $address, ?GdImage $photo, bool $organization): string
    {
        // Background, ink, accent, surface and corner radius from profile-themes.css.
        [$bg, $ink, $accent, $surface, $radius] = match ($theme) {
            ProfileTheme::Original => [0xf6f6f2, 0x202020, 0x262623, 0xffffff, 6],
            ProfileTheme::Dark => [0x101012, 0xf4f4f5, 0xf4f4f5, 0x1b1b1e, 6],
            ProfileTheme::Paper => [0xeae5da, 0x382f26, 0x382f26, 0xfaf7ef, 3],
            ProfileTheme::Midnight => [0x101827, 0xf1f5f9, 0xa5b4fc, 0x1b293e, 6],
            ProfileTheme::Ocean => [0xdceef6, 0x14374b, 0x036b91, 0xf4fbff, 16],
            ProfileTheme::Forest => [0xdfe7dd, 0x223d2c, 0x315b40, 0xf2f5ee, 10],
            ProfileTheme::Rose => [0xf2dfe3, 0x512d3a, 0x9b4563, 0xfff5f6, 18],
            ProfileTheme::Leet => [0x020703, 0x57ff81, 0x39ff70, 0x071109, 2],
        };
        $terminal = $theme === ProfileTheme::Leet;
        $bold = match ($theme) {
            ProfileTheme::Original, ProfileTheme::Leet => self::MONO,
            ProfileTheme::Paper => self::ASSETS.'DejaVuSerif-Bold.ttf',
            default => self::ASSETS.'DejaVuSans-Bold.ttf',
        };

        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagefill($image, 0, 0, $bg);
        if ($terminal) {
            for ($y = 0; $y < self::HEIGHT; $y += 5) imageline($image, 0, $y, self::WIDTH - 1, $y, 0x041008);
        }
        if ($terminal || $theme === ProfileTheme::Original) {
            for ($y = 12; $y < self::HEIGHT; $y += 24) {
                for ($x = 12; $x < self::WIDTH; $x += 24) {
                    imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, $terminal ? 0x164127 : 0xe2e2da);
                }
            }
        }

        $logo = imagecreatefrompng(self::ASSETS.'wordmark.png');
        imagealphablending($logo, false);
        imagefilter($logo, IMG_FILTER_COLORIZE, $ink >> 16, ($ink >> 8) & 255, $ink & 255);
        imagecopyresampled($image, $logo, 64, 48, 0, 0, 188, 54, imagesx($logo), imagesy($logo));

        $this->portrait($image, $photo, $organization, $name, $bold, $accent, $surface, $radius);
        $this->line($image, $name, $bold, 56, 30, 424, $ink);
        $addressY = 516;
        $right = $this->line($image, $address, self::MONO, 21, 14, $addressY, $ink, $terminal ? 20 : 0);
        if ($terminal) imagefilledrectangle($image, $right + 5, $addressY - 13, $right + 19, $addressY + 13, $accent);

        ob_start();
        try {
            if (!imagepng($image, null, 6)) throw new \RuntimeException('Could not encode the profile preview.');
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function portrait(GdImage $image, ?GdImage $photo, bool $organization, string $name, string $font, int $accent, int $surface, int $radius): void
    {
        $size = 226;
        $tile = imagecreatetruecolor($size, $size);
        imagefill($tile, 0, 0, $surface);
        if ($photo) {
            $w = imagesx($photo);
            $h = imagesy($photo);
            // Keep the entire logo. Center-crop non-square personal portraits.
            if ($organization) {
                $scale = $size / max($w, $h);
                $dw = max(1, (int) round($w * $scale));
                $dh = max(1, (int) round($h * $scale));
                imagecopyresampled($tile, $photo, intdiv($size - $dw, 2), intdiv($size - $dh, 2), 0, 0, $dw, $dh, $w, $h);
            } else {
                $edge = min($w, $h);
                imagecopyresampled($tile, $photo, 0, 0, intdiv($w - $edge, 2), intdiv($h - $edge, 2), $size, $size, $edge, $edge);
            }
        } else {
            $parts = explode(' ', trim($name));
            $initials = mb_substr($parts[0], 0, 1).(count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '');
            $this->line($tile, mb_strtoupper($initials), $font, 60, 32, intdiv($size, 2), $accent);
        }

        $left = intdiv(self::WIDTH - $size, 2);
        $top = 106;
        for ($row = 0; $row < $size; ++$row) {
            $dy = max(0, $radius - min($row, $size - 1 - $row) - 0.5);
            $inset = (int) round($radius - sqrt($radius ** 2 - $dy ** 2));
            imagecopy($image, $tile, $left + $inset, $top + $row, $inset, $row, $size - 2 * $inset, 1);
        }

        foreach ([$left - 12 => 1, $left + $size + 11 => -1] as $x => $dx) {
            foreach ([$top - 12 => 1, $top + $size + 11 => -1] as $y => $dy) {
                imagefilledrectangle($image, $x, $y, $x + 26 * $dx, $y + 2 * $dy, $accent);
                imagefilledrectangle($image, $x, $y, $x + 2 * $dx, $y + 26 * $dy, $accent);
            }
        }
    }

    /** Fit the actual glyph bounds, preserving a readable minimum size and complete graphemes. */
    private function line(GdImage $image, string $text, string $font, int $size, int $min, int $y, int $color, int $suffix = 0): int
    {
        $width = imagesx($image);
        $limit = $width - ($width === self::WIDTH ? 144 : 24) - $suffix;
        $box = imagettfbbox($size, 0, $font, $text);
        // Pixel rounding can leave the first estimate slightly too wide.
        while ($size > $min && $box[2] - $box[0] > $limit) {
            $size = max($min, (int) floor($size * $limit / ($box[2] - $box[0])));
            $box = imagettfbbox($size, 0, $font, $text);
        }
        if ($box[2] - $box[0] > $limit) {
            $full = new UnicodeString($text);
            $low = 0;
            $high = $full->length();
            while ($low < $high) {
                $mid = intdiv($low + $high + 1, 2);
                $box = imagettfbbox($size, 0, $font, $full->slice(0, $mid).'…');
                if ($box[2] - $box[0] > $limit) $high = $mid - 1;
                else $low = $mid;
            }
            $text = $full->slice(0, $low).'…';
            $box = imagettfbbox($size, 0, $font, $text);
        }

        $x = intdiv($width - $suffix - $box[2] - $box[0], 2);
        $baseline = $y - intdiv($box[1] + $box[7], 2);
        imagettftext($image, $size, 0, $x, $baseline, $color, $font, $text);
        return $x + $box[2];
    }
}
