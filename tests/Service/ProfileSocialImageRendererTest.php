<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Enum\ProfileTheme;
use App\Service\ProfileSocialImageRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileSocialImageRendererTest extends TestCase
{
    public static function themes(): iterable
    {
        foreach (ProfileTheme::cases() as $theme) yield $theme->value => [$theme];
    }

    public function testTheLastLetterIsKeptWhenANameFitsAtASmallerSize(): void
    {
        $renderer = new ProfileSocialImageRenderer();
        if (!$renderer->available()) self::markTestSkipped('Requires GD with PNG and FreeType.');
        $preview = static fn (string $name): string => hash('sha256', $renderer->render(
            ProfileTheme::Original, $name, 'profiles.example/example', null, false,
        ));

        // Same initials and address. The last letter must still distinguish the images
        // even when a rounded font size puts the first estimate one pixel over the limit.
        self::assertNotSame($preview('Marie-Louise Schönberger'), $preview('Marie-Louise Schönbergen'));
        $long = 'Annabelle Katharina Elisabeth von Hohenstein-Winter';
        self::assertSame($preview($long.'feld'), $preview($long.'berg'));
    }

    #[DataProvider('themes')]
    public function testThemedPreviewRespectsTheProfileColorsAndTextMargins(ProfileTheme $theme): void
    {
        $renderer = new ProfileSocialImageRenderer();
        if (!$renderer->available()) self::markTestSkipped('Requires GD with PNG and FreeType.');
        $png = $renderer->render(
            $theme, str_repeat('Älvaro Fernández ', 10),
            'profiles.example/'.str_repeat('a', 30), null, true,
        );
        $image = imagecreatefromstring($png);
        self::assertSame([1200, 630], [imagesx($image), imagesy($image)]);

        $css = file_get_contents(dirname(__DIR__, 2).'/public/assets/profile-themes.css');
        $selector = $theme === ProfileTheme::Original ? '[data-profile-theme]' : '[data-profile-theme="'.$theme->value.'"]';
        self::assertSame(1, preg_match('~'.preg_quote($selector, '~').'\s*\{([^}]+)}~', $css, $rule));
        foreach (['bg' => [1, 1], 'accent' => [475, 94]] as $key => [$x, $y]) {
            self::assertSame(1, preg_match('/--theme-'.$key.':\s*#([a-f0-9]{6})\b/', $rule[1], $color));
            self::assertSame(hexdec($color[1]), imagecolorat($image, $x, $y));
        }
        // Compare both outer margins to the repeating background on each row.
        for ($y = 330; $y < 600; ++$y) {
            foreach ([48, 71, 1128, 1152] as $x) {
                if (imagecolorat($image, $x, $y) !== imagecolorat($image, $x % 24, $y)) {
                    self::fail('Text crossed the safe margin at '.$x.', '.$y);
                }
            }
        }
    }
}
