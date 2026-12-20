<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Profile;
use App\Entity\ProfileHandle;
use App\Enum\ProfileType;
use PHPUnit\Framework\TestCase;

final class ProfileAddressTest extends TestCase
{
    public function testRepeatedRenamesRetainEveryClaimAndCanReturnToOwnHandle(): void
    {
        $profile = new Profile('per_rename', ProfileType::Person, ' First-name ');
        $profile->setHandle('second-name')->setHandle('third-name')->setHandle('second-name');

        self::assertSame('second-name', $profile->getHandle());
        self::assertSame(['first-name', 'second-name', 'third-name'], $profile->getHandles()
            ->map(static fn (ProfileHandle $handle): string => $handle->getHandle())->toArray());
        foreach ($profile->getHandles() as $handle) {
            self::assertSame($profile, $handle->getProfile());
        }

        $profile->softDelete();
        self::assertCount(3, $profile->getHandles(), 'Deletion must preserve reservations against impersonation.');
    }

    public function testRenameUpdatesOnlyPublicAddressMetadata(): void
    {
        $profile = new Profile('per_rename', ProfileType::Person, 'old-name');
        $profile->setDraftData(['firstName' => 'Private draft name', 'email' => 'private@example.org']);
        $profile->setPublishedData([
            'id' => 'per_rename', 'handle' => 'old-name', 'url' => 'https://profiles.example/old-name',
            'displayName' => 'Published name',
            'extensions' => ['projects' => ['enabled' => true, 'url' => 'https://profiles.example/old-name/projects',
                'items' => [['title' => 'Work', 'url' => 'https://external.example/old-name']]]],
            'legalNotice' => ['text' => 'Published notice', 'url' => 'https://profiles.example/old-name/imprint'],
        ]);
        $publishedAt = $profile->getPublishedAt();

        $profile->setHandle('new-name');
        $profile->refreshPublishedAddress('https://profiles.example/');

        $published = $profile->getPublishedData();
        self::assertSame('new-name', $published['handle']);
        self::assertSame('https://profiles.example/new-name', $published['url']);
        self::assertSame('https://profiles.example/new-name/projects', $published['extensions']['projects']['url']);
        self::assertSame('https://profiles.example/new-name/imprint', $published['legalNotice']['url']);
        self::assertSame('https://external.example/old-name', $published['extensions']['projects']['items'][0]['url']);
        self::assertSame('Published name', $published['displayName']);
        self::assertSame('per_rename', $published['id']);
        self::assertArrayNotHasKey('email', $published);
        self::assertSame($publishedAt, $profile->getPublishedAt());
        self::assertSame('Private draft name', $profile->getDraftData()['firstName']);
    }

    public function testRenameNeverPublishesAnUnpublishedProfile(): void
    {
        $profile = new Profile('org_rename', ProfileType::Organization, 'old-company');
        $profile->setHandle('new-company');
        $profile->refreshPublishedAddress('https://profiles.example');

        self::assertNull($profile->getPublishedData());
        self::assertNull($profile->getPublishedAt());
        self::assertFalse($profile->isPublished());
    }

    public function testRenameUpdatesTheHandleOnlyPublicNameWithoutPublishingPrivateNames(): void
    {
        $profile = new Profile('per_private_name', ProfileType::Person, 'old-name');
        $profile->setDraftData(['firstName' => 'PRIVATE_FIRST', 'lastName' => 'PRIVATE_LAST', 'visibility' => ['firstName' => true, 'lastName' => true]]);
        $profile->setPublishedData(['handle' => 'old-name', 'displayName' => 'old-name', 'firstName' => '', 'lastName' => '']);
        $publishedAt = $profile->getPublishedAt();
        $profile->setHandle('new-name');
        $profile->refreshPublishedAddress('https://profiles.example');
        self::assertSame('new-name', $profile->getPublishedData()['displayName']);
        self::assertSame('', $profile->getPublishedData()['firstName']);
        self::assertSame('', $profile->getPublishedData()['lastName']);
        self::assertSame($publishedAt, $profile->getPublishedAt());
    }
}
