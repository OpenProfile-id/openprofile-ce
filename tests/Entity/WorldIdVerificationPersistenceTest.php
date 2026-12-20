<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Profile;
use App\Entity\User;
use App\Entity\WorldIdVerification;
use App\Enum\ProfileType;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

/** Verify the storage constraints on World ID records. */
final class WorldIdVerificationPersistenceTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('PDO SQLite is needed for the isolated persistence checks.');
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);
        $this->em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) $this->em->close();
    }

    public function testSameHumanCannotClaimTwoAccountsForOneAction(): void
    {
        [$firstUser, $firstProfile] = $this->account('first');
        [$secondUser, $secondProfile] = $this->account('second');
        $this->save($firstUser, $firstProfile, 'production', 'ab');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->save($secondUser, $secondProfile, 'production', 'ab');
    }

    public function testAProfileCannotAcquireTwoHumanBindingsInOneScope(): void
    {
        [$user, $profile] = $this->account('first');
        $this->save($user, $profile, 'production', 'ab');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->save($user, $profile, 'production', 'cd');
    }

    public function testOneAccountCannotVerifyTwoPersonalProfilesInOneScope(): void
    {
        [$user, $profile] = $this->account('first');
        [, $otherProfile] = $this->account('second');
        $this->save($user, $profile, 'production', 'ab');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->save($user, $otherProfile, 'production', 'cd');
    }

    public function testStagingAndProductionClaimsAreSeparate(): void
    {
        [$user, $profile] = $this->account('first');
        $this->save($user, $profile, 'staging', 'ab');
        $this->save($user, $profile, 'production', 'ab');
        self::assertSame(2, $this->em->getRepository(WorldIdVerification::class)->count([]));
        self::assertSame([], (new SchemaTool($this->em))->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()));
    }

    private function account(string $suffix): array
    {
        $user = (new User())->setEmail($suffix.'@example.test')->setPassword('test-only');
        $profile = new Profile('per_'.$suffix, ProfileType::Person, $suffix);
        $this->em->persist($user);
        $this->em->persist($profile);
        $this->em->flush();
        return [$user, $profile];
    }

    private function save(User $user, Profile $profile, string $environment, string $nullifier): void
    {
        $record = new WorldIdVerification($user, $profile, 'app_12cfdc0fc1d6c8783982dac4e062d58a', 'rp_7b64550462686d9c', 'verify-profile', $environment, str_pad($nullifier, 64, '0', STR_PAD_LEFT));
        $this->em->persist($record);
        $this->em->flush();
    }
}
