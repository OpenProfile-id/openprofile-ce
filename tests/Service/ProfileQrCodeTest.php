<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Profile;
use App\Enum\ProfileType;
use App\Service\ProfileQrCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileQrCodeTest extends TestCase
{
    #[DataProvider('invalidBases')]
    public function testInvalidPublicOriginsCannotProduceMisleadingProfileLinks(string $base): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ProfileQrCode($base);
    }

    public static function invalidBases(): iterable
    {
        foreach (['', '/relative', 'javascript:alert(1)', '//profiles.example', 'https://user:pass@profiles.example', 'https://profiles.example/?target=elsewhere', 'https://profiles.example/#fragment', "https://profiles.example/\n"] as $base) yield [$base];
    }

    public function testBaseTrailingSlashDoesNotChangeTheImageAndHandleChangesDo(): void
    {
        $profile = new Profile('per_qr_example', ProfileType::Person, 'qr-example');
        $plain = (new ProfileQrCode('https://profiles.example/path'))->svg($profile);
        self::assertSame($plain, (new ProfileQrCode('https://profiles.example/path/'))->svg($profile));
        $profile->setHandle(str_repeat('x', 30));
        self::assertNotSame($plain, (new ProfileQrCode('https://profiles.example/path/'))->svg($profile));
    }
}
