<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use PHPUnit\Framework\TestCase;

final class ProfileDraftFactoryTest extends TestCase
{
    public function testPersonDraftUsesStructuredNameFields(): void
    {
        $draft = (new ProfileDraftFactory())->create(ProfileType::Person, 'cameron-morgan', 'Cameron Morgan');

        self::assertSame('person', $draft['profileType']);
        self::assertSame('Cameron', $draft['firstName']);
        self::assertSame('Morgan', $draft['lastName']);
        self::assertTrue($draft['visibility']['firstName']);
        self::assertTrue($draft['visibility']['lastName']);
        self::assertFalse($draft['extensions']['wallet']['enabled']);
        self::assertSame([['id' => 'email-primary', 'address' => '', 'label' => 'Work', 'public' => false]], $draft['emails']);
        self::assertSame('', $draft['region']);
        self::assertFalse($draft['visibility']['region']);
    }

    public function testOrganizationDraftUsesSameExtensionCore(): void
    {
        $draft = (new ProfileDraftFactory())->create(ProfileType::Organization, 'example', 'Example Studio');

        self::assertSame('organization', $draft['profileType']);
        self::assertSame('Example Studio', $draft['organizationName']);
        self::assertArrayHasKey('projects', $draft['extensions']);
        self::assertArrayHasKey('publications', $draft['extensions']);
        self::assertSame(['enabled' => false, 'items' => []], $draft['extensions']['services']);
        self::assertFalse($draft['emails'][0]['public']);
        self::assertSame('', $draft['region']);
        self::assertFalse($draft['visibility']['region']);
    }

    public function testPersonMayStartWithOnlyAUsername(): void
    {
        $draft = (new ProfileDraftFactory())->create(ProfileType::Person, 'cammie');
        self::assertSame('', $draft['firstName']);
        self::assertSame('', $draft['lastName']);
        self::assertSame('cammie', $draft['displayName']);
    }
}
