<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Profile;
use App\Enum\ProfileType;
use PHPUnit\Framework\TestCase;

final class ProfileTest extends TestCase
{
    public function testSoftDeleteErasesProfileContentAndKeepsTombstoneIdentity(): void
    {
        $profile = new Profile('per_test', ProfileType::Person, 'cammie');
        $profile->setDraftData(['firstName' => 'Cameron', 'photo' => 'data:image/jpeg;base64,...']);
        $profile->setPublishedData(['id' => 'per_test', 'displayName' => 'Cameron Morgan']);

        $profile->softDelete();

        self::assertTrue($profile->isDeleted());
        self::assertSame([], $profile->getDraftData());
        self::assertNull($profile->getPublishedData());
        self::assertNull($profile->getPublishedAt());
        self::assertSame('per_test', $profile->getPublicId());
        self::assertSame('cammie', $profile->getHandle());
    }

    public function testPublicNameNeverUsesPrivateOrPendingDraftNames(): void
    {
        $profile = new Profile('per_public_name', ProfileType::Person, 'cammie');
        $profile->setDraftData(['firstName' => 'PRIVATE_FIRST', 'lastName' => 'PRIVATE_LAST']);
        self::assertSame('cammie', $profile->getPublicDisplayName());
        $profile->setPublishedData(['firstName' => '', 'lastName' => '', 'displayName' => 'STALE_PRIVATE_NAME']);
        self::assertSame('cammie', $profile->getPublicDisplayName());
        $profile->setPublishedData(['firstName' => 'Public', 'lastName' => '', 'displayName' => 'STALE_PRIVATE_NAME']);
        self::assertSame('Public', $profile->getPublicDisplayName());
        $profile->setPublishedData(['displayName' => 'Legacy public name']);
        self::assertSame('Legacy public name', $profile->getPublicDisplayName());
        $profile->setDraftData(['firstName' => '', 'lastName' => ''])->setPublishedData(['firstName' => '', 'lastName' => '', 'displayName' => '']);
        self::assertSame('cammie', $profile->getDisplayName());
    }

    public function testPublicOrganizationNameNeverUsesPendingDraftName(): void
    {
        $profile = new Profile('org_public_name', ProfileType::Organization, 'organization');
        $profile->setDraftData(['organizationName' => 'PRIVATE_DRAFT_ORGANIZATION']);
        self::assertSame('organization', $profile->getPublicDisplayName());
        $profile->setPublishedData(['displayName' => 'Published organization']);
        self::assertSame('Published organization', $profile->getPublicDisplayName());
    }
}
