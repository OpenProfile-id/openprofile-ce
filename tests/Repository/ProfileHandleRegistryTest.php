<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Profile;
use App\Entity\ProfileHandle;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\ProfileType;
use App\Repository\ProfileRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

final class ProfileHandleRegistryTest extends TestCase
{
    private EntityManager $em;
    private ProfileRepository $profiles;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The in-memory handle-registry tests require pdo_sqlite.');
        }
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->em = new EntityManager($connection, $config);
        (new SchemaTool($this->em))->createSchema(array_map($this->em->getClassMetadata(...), [
            User::class, Profile::class, ProfileHandle::class, ProfileMembership::class,
        ]));
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->em);
        $this->profiles = new ProfileRepository($registry);
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) $this->em->getConnection()->close();
    }

    public function testRenamesSurviveReloadAndAllAliasesResolveToLatest(): void
    {
        $profile = $this->saveProfile('per_owner', 'original-name');
        $profile->setHandle('second-name')->setHandle('latest-name');
        $this->em->flush();
        $this->em->clear();

        foreach (['original-name', 'second-name', 'latest-name'] as $handle) {
            $resolved = $this->profiles->findPublishedByCurrentOrPreviousHandle($handle);
            self::assertNotNull($resolved);
            self::assertSame('per_owner', $resolved->getPublicId());
            self::assertSame('latest-name', $resolved->getHandle());
            self::assertFalse($this->profiles->isHandleAvailable($handle));
            self::assertTrue($this->profiles->isHandleAvailable($handle, $resolved));
        }
    }

    public function testUnpublishAndDeleteHideAliasesButDoNotReleaseNames(): void
    {
        $profile = $this->saveProfile('per_owner', 'original-name');
        $profile->setHandle('latest-name')->setPublishedData(null);
        $this->em->flush();

        self::assertNull($this->profiles->findPublishedByCurrentOrPreviousHandle('original-name'));
        self::assertNull($this->profiles->findPublishedByCurrentOrPreviousHandle('latest-name'));
        self::assertFalse($this->profiles->isHandleAvailable('original-name'));

        $profile->softDelete();
        $this->em->flush();
        self::assertNull($this->profiles->findPublishedByCurrentOrPreviousHandle('original-name'));
        self::assertFalse($this->profiles->isHandleAvailable('original-name'));
        self::assertFalse($this->profiles->isHandleAvailable('latest-name'));
    }

    public function testDatabaseConstraintRejectsClaimOfAnotherProfilesHistoricalName(): void
    {
        $owner = $this->saveProfile('per_owner', 'original-name');
        $owner->setHandle('latest-name');
        $this->em->flush();

        self::assertFalse($this->profiles->isHandleAvailable('original-name'));
        // Deliberately bypass the application availability check: the database
        // must still stop concurrent claims from stealing an historical URL.
        $this->em->clear();
        $this->expectException(UniqueConstraintViolationException::class);
        $this->saveProfile('per_other', 'original-name');
    }

    private function saveProfile(string $id, string $handle): Profile
    {
        $profile = new Profile($id, ProfileType::Person, $handle);
        $profile->setPublishedData(['displayName' => 'Visible name', 'handle' => $handle]);
        $this->em->persist($profile);
        $this->em->flush();
        return $profile;
    }
}
