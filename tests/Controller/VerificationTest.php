<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileAffiliation;
use App\Entity\ProfileMembership;
use App\Entity\ProfileVerification;
use App\Entity\User;
use App\Entity\WorkEmailChallenge;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Repository\ProfileAffiliationRepository;
use App\Repository\ProfileVerificationRepository;
use App\Repository\WorkEmailChallengeRepository;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileVerificationManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class VerificationTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('Requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $this->databasePath = tempnam(sys_get_temp_dir(), 'openprofile-verification-');
        foreach (['DATABASE_URL' => 'sqlite:///'.$this->databasePath, 'APP_BASE_URL' => 'https://profiles.example'] as $key => $value) {
            $this->previousEnvironment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->previousEnvironment as $key => [$server, $env, $process]) {
            if ($server === null) unset($_SERVER[$key]); else $_SERVER[$key] = $server;
            if ($env === null) unset($_ENV[$key]); else $_ENV[$key] = $env;
            $process === false ? putenv($key) : putenv($key.'='.$process);
        }
        if ($this->databasePath !== null) @unlink($this->databasePath);
    }

    public function testEvidenceStartsPrivateAndNeverExportsPrivateProviderDetails(): void
    {
        [, , , $person] = $this->fixture();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $github = $manager->upsertVerified($person, 'github', '123456789', ['login' => 'octocat', 'url' => 'https://github.com/octocat', 'token' => 'PRIVATE_TOKEN', 'email' => 'PRIVATE_EMAIL', 'name' => 'PRIVATE_NAME'], new \DateTimeImmutable('+180 days'));
        $linkedin = $manager->upsertVerified($person, 'linkedin', 'PRIVATE_PAIRWISE_SUBJECT', ['url' => 'https://linkedin.com/in/forged', 'name' => 'PRIVATE_LINKEDIN_NAME'], new \DateTimeImmutable('+180 days'));
        self::assertSame([], $manager->publicFor($person));
        $manager->setVisibility($github, true);
        $manager->setVisibility($linkedin, true);
        $public = $manager->publicFor($person);
        self::assertCount(2, $public);
        self::assertSame('octocat', $public[0]['subject']);
        self::assertSame('LinkedIn account', $public[1]['subject']);
        self::assertArrayNotHasKey('url', $public[1]);
        self::assertStringNotContainsString('PRIVATE_', json_encode($public));
        self::assertStringNotContainsString('123456789', json_encode($public));
        self::assertStringNotContainsString('PRIVATE_', json_encode($manager->evidenceFor($person)));
        $manager->revoke($github);
        self::assertCount(1, $manager->publicFor($person));
    }

    public function testProviderBindingCannotBeClaimedByAnotherProfile(): void
    {
        [, , , $person, , $other] = $this->fixture();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $manager->upsertVerified($person, 'github', '1234', ['login' => 'octocat', 'url' => 'https://github.com/octocat'], new \DateTimeImmutable('+1 day'));
        $this->expectException(ConflictHttpException::class);
        $manager->upsertVerified($other, 'github', '1234', ['login' => 'octocat', 'url' => 'https://github.com/octocat'], new \DateTimeImmutable('+1 day'));
    }

    public function testPublicEvidenceExpiresAndWebsiteRenameRequiresRecheck(): void
    {
        [, , , $person] = $this->fixture();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $record = $manager->upsertVerified($person, 'website', 'https://website.example/about', ['url' => 'https://website.example/about', 'profileUrl' => 'https://profiles.example/proof-person'], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($record, true);
        self::assertCount(1, $manager->publicFor($person));
        $person->setHandle('renamed-proof-person');
        self::assertSame([], $manager->publicFor($person));
        $manager->upsertVerified($person, 'website', 'https://website.example/about', ['profileUrl' => 'https://profiles.example/renamed-proof-person'], new \DateTimeImmutable('+1 day'));
        self::assertCount(1, $manager->publicFor($person));
        $record->verify($record->getDetails(), new \DateTimeImmutable('-1 second'), null);
        self::assertSame([], $manager->publicFor($person));
        self::assertSame('expired', $manager->evidenceFor($person)[0]['status']);
    }

    public function testApiRequiresEditAccessCsrfAndStrictVisibilityBoolean(): void
    {
        [$client, $owner, , $person, , $other] = $this->fixture();
        $client->request('GET', '/api/profiles/'.$person->getPublicId().'/verification');
        self::assertResponseRedirects('/login');
        $token = $this->loginToken($client, $owner, $person);
        $client->request('GET', '/api/profiles/'.$other->getPublicId().'/verification');
        self::assertResponseStatusCodeSame(403);
        self::assertArrayHasKey('error', $this->json($client));
        $person = self::getContainer()->get(EntityManagerInterface::class)->find(Profile::class, $person->getId());
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $record = $manager->upsertVerified($person, 'website', 'https://person.example.org/', ['profileUrl' => 'https://profiles.example/proof-person', 'private' => 'PRIVATE_PROOF_METADATA'], new \DateTimeImmutable('+30 days'));
        $client->jsonRequest('PATCH', '/api/profiles/'.$person->getPublicId().'/verification/evidence/'.$record->getId(), ['public' => true]);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('security token', $this->json($client)['error']);
        $this->mutate($client, $person, '/evidence/'.$record->getId(), 'PATCH', ['public' => 'true'], $token);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('Public must be true or false.', $this->json($client)['error']);
        $this->mutate($client, $person, '/evidence/'.$record->getId(), 'PATCH', ['public' => true], $token);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertStringNotContainsString('PRIVATE_PROOF_METADATA', json_encode($this->json($client)));
        self::assertArrayNotHasKey('challenge', $this->json($client)['evidence'][0]);
        self::assertArrayNotHasKey('challenge', $manager->publicFor($person)[0]);
    }

    public function testUnverifiedAccountCanReadHideAndRemoveButCannotPublishEvidence(): void
    {
        [$client, $owner, , $person] = $this->fixture();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $record = $manager->upsertVerified($person, 'website', 'https://person.example.org/', ['profileUrl' => 'https://profiles.example/proof-person'], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($record, true);
        $owner->setVerified(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $token = $this->loginToken($client, $owner, $person);
        $client->request('GET', '/api/profiles/'.$person->getPublicId().'/verification');
        self::assertResponseIsSuccessful();
        $this->mutate($client, $person, '/evidence/'.$record->getId(), 'PATCH', ['public' => false], $token);
        self::assertResponseIsSuccessful();
        $this->mutate($client, $person, '/evidence/'.$record->getId(), 'PATCH', ['public' => true], $token);
        self::assertResponseStatusCodeSame(403);
        $this->mutate($client, $person, '/evidence/'.$record->getId(), 'DELETE', [], $token);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json($client)['evidence']);
    }

    public function testRetiredRoutesCannotSendMailOrConsumeAnExistingCapability(): void
    {
        [$client, $owner, , $person, $organization] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $plain = str_repeat('a', 43);
        $challenge = new WorkEmailChallenge($owner, $person, $organization, 'company.example', hash('sha256', $plain));
        $relation = new ProfileAffiliation($person, $organization, $person);
        $em->persist($challenge);
        $em->persist($relation);
        $em->flush();
        $csrf = $this->loginToken($client, $owner, $person);
        foreach ([
            ['POST', '/work-email/start', ['organizationId' => $organization->getPublicId(), 'email' => 'PRIVATE_MAILBOX@company.example']],
            ['POST', '/work-email/confirm', ['token' => $plain]],
            ['POST', '/affiliations', ['targetProfileId' => $organization->getPublicId()]],
            ['PATCH', '/affiliations/'.$relation->getId(), ['action' => 'accept']],
            ['GET', '/organizations/'.$organization->getPublicId().'/domains', []],
            ['POST', '/domain/start', ['domain' => 'company.example.org']],
            ['POST', '/domain/check', ['id' => 'historical-domain']],
        ] as [$method, $suffix, $body]) {
            $this->mutate($client, $person, $suffix, $method, $body, $csrf);
            self::assertResponseStatusCodeSame(404, $suffix);
            self::assertStringNotContainsString('PRIVATE_MAILBOX', $client->getResponse()->getContent());
            self::assertStringNotContainsString($plain, $client->getResponse()->getContent());
        }
        $em->clear();
        self::assertSame(0, $em->getRepository(ProfileVerification::class)->count([]));
        self::assertSame(1, $em->getRepository(WorkEmailChallenge::class)->count([]));
        self::assertNull($em->find(WorkEmailChallenge::class, $challenge->getId())->getConsumedAt());
        self::assertSame('pending', $em->find(ProfileAffiliation::class, $relation->getId())->getStatus());
        self::assertFalse(self::getContainer()->has('App\\Service\\WorkEmailVerifier'));
        self::assertFalse(self::getContainer()->has('App\\Service\\ProfileAffiliationManager'));
        self::assertFalse(self::getContainer()->has('App\\Service\\DomainVerification'));
        self::assertFalse(self::getContainer()->has('App\\Command\\VerificationDnsCommand'));
    }

    public function testRetiredEvidenceCannotBeCreatedOrPublishedThroughAnOldEndpoint(): void
    {
        [$client, $owner, , $person, $organization] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $historical = new ProfileVerification($person, 'work_email', $organization->getPublicId());
        $historical->verify(['domain' => 'company.example'], new \DateTimeImmutable('+90 days'), null);
        $historical->setPublic(true);
        $domain = new ProfileVerification($person, 'domain', 'historical.example.org');
        $domain->verify(['recordName' => '_openprofile.historical.example.org', 'recordValue' => 'PRIVATE_DNS_TOKEN'], new \DateTimeImmutable('+90 days'), null);
        $domain->setPublic(true);
        foreach ([$historical, $domain] as $record) $em->persist($record);
        $em->flush();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        foreach ([$historical, $domain] as $record) {
            self::assertFalse($manager->isCurrent($record));
            self::assertNull($manager->findFor($person, $record->getKind(), $record->getSubject()));
            self::assertNull($manager->findByIdFor($person, $record->getId()));
            try {
                $manager->setVisibility($record, true);
                self::fail('Historical retired evidence must not become active.');
            } catch (BadRequestHttpException) { self::assertTrue(true); }
        }
        foreach (['work_email', 'affiliation', 'domain'] as $kind) {
            try {
                $manager->upsertVerified($person, $kind, 'retired', [], new \DateTimeImmutable('+1 day'));
                self::fail('A retired proof type must not be recreated.');
            } catch (BadRequestHttpException) { self::assertTrue(true); }
        }
        $csrf = $this->loginToken($client, $owner, $person);
        foreach ([$historical, $domain] as $record) {
            $this->mutate($client, $person, '/evidence/'.$record->getId(), 'PATCH', ['public' => true], $csrf);
            self::assertResponseStatusCodeSame(404);
        }
        $client->request('GET', '/api/profiles/'.$person->getPublicId().'/verification');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json($client)['evidence']);
        self::assertArrayNotHasKey('affiliations', $this->json($client));
        self::assertSame([], $manager->publicFor($person));
        self::assertSame(2, $em->getRepository(ProfileVerification::class)->count([]), 'Historical rows remain stored.');
        foreach ([$historical, $domain] as $record) self::assertTrue($em->find(ProfileVerification::class, $record->getId())->isPublic(), 'Retirement must not rewrite the saved history.');
    }

    public function testDeletingAProfilePurgesActiveProofsAndRetiredHistoricalRecords(): void
    {
        [, $owner, , $person, $organization] = $this->fixture();
        $this->domain($organization);
        self::getContainer()->get(ProfileVerificationManager::class)->upsertVerified($organization, 'website', 'https://company.example.org/', ['profileUrl' => 'https://profiles.example/proof-company'], new \DateTimeImmutable('+1 day'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $relation = new ProfileAffiliation($person, $organization, $person);
        $challenge = new WorkEmailChallenge($owner, $person, $organization, 'company.example', hash('sha256', 'historical-capability'));
        $mail = new ProfileVerification($person, 'work_email', $organization->getPublicId());
        $mail->verify(['domain' => 'company.example'], new \DateTimeImmutable('+90 days'), null);
        foreach ([$relation, $challenge, $mail] as $entity) $em->persist($entity);
        $em->flush();
        $manager->purge($organization);
        $em->flush();
        self::assertSame(0, self::getContainer()->get(ProfileVerificationRepository::class)->count([]));
        self::assertSame(0, self::getContainer()->get(ProfileAffiliationRepository::class)->count([]));
        self::assertSame(0, self::getContainer()->get(WorkEmailChallengeRepository::class)->count([]));
    }

    public function testChallengeCleanupPreservesCurrentChallengesAndExpiredVerifiedEvidence(): void
    {
        [, $owner, , $person, $organization] = $this->fixture();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $verified = new ProfileVerification($organization, 'domain', 'company.example');
        $verified->verify([], new \DateTimeImmutable('-1 hour'), null);
        $expired = new ProfileVerification($organization, 'domain', 'old.example');
        $expired->pending([], new \DateTimeImmutable('-1 hour'));
        $current = new ProfileVerification($organization, 'domain', 'current.example');
        $current->pending([], new \DateTimeImmutable('+1 hour'));
        foreach ([$verified, $expired, $current] as $record) $em->persist($record);
        $consumed = new WorkEmailChallenge($owner, $person, $organization, 'company.example', hash('sha256', 'consumed'));
        $consumed->consume();
        $active = new WorkEmailChallenge($owner, $person, $organization, 'company.example', hash('sha256', 'active'));
        $em->persist($consumed);
        $em->persist($active);
        $em->flush();
        self::assertSame(2, $manager->cleanupChallenges());
        $em->clear();
        self::assertNotNull($em->find(ProfileVerification::class, $verified->getId()));
        self::assertNotNull($em->find(ProfileVerification::class, $current->getId()));
        self::assertNotNull($em->find(WorkEmailChallenge::class, $active->getId()));
        self::assertNull($em->find(WorkEmailChallenge::class, $consumed->getId()));
    }

    /** @return array{KernelBrowser,User,User,Profile,Profile,Profile} */
    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2))]);
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('owner@example.org')->setPassword('test-password-hash')->setVerified(true);
        $companyOwner = (new User())->setEmail('company@example.org')->setPassword('company-password-hash')->setVerified(true);
        $person = new Profile('per_proof_person', ProfileType::Person, 'proof-person');
        $organization = new Profile('org_proof_company', ProfileType::Organization, 'proof-company');
        $other = new Profile('per_proof_other', ProfileType::Person, 'proof-other');
        foreach ([$person, $organization, $other] as $profile) {
            $profile->setDraftData((new ProfileDraftFactory())->create($profile->getType(), $profile->getHandle(), 'PRIVATE_NAME_CANARY'));
            $profile->setPublishedData(['id' => $profile->getPublicId(), 'handle' => $profile->getHandle(), 'profileType' => $profile->getType()->value, 'url' => 'https://profiles.example/'.$profile->getHandle(), 'displayName' => $profile->getHandle(), 'firstName' => '', 'lastName' => '']);
            $em->persist($profile);
        }
        $em->persist($owner);
        $em->persist($companyOwner);
        $em->persist(new ProfileMembership($owner, $person, MembershipRole::Owner));
        $em->persist(new ProfileMembership($companyOwner, $organization, MembershipRole::Owner));
        $em->persist(new ProfileMembership($companyOwner, $other, MembershipRole::Owner));
        $em->flush();
        return [$client, $owner, $companyOwner, $person, $organization, $other];
    }

    private function domain(Profile $organization): ProfileVerification
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $record = new ProfileVerification($organization, 'domain', 'company.example');
        $record->verify(['recordName' => '_openprofile.company.example', 'recordValue' => 'PRIVATE_DNS_CHALLENGE'], new \DateTimeImmutable('+90 days'), null);
        $record->setPublic(true);
        $em->persist($record);
        $em->flush();
        return $record;
    }

    private function loginToken(KernelBrowser $client, User $user, Profile $profile): string
    {
        $client->loginUser($user);
        $client->request('GET', '/verification?profile='.($profile->isPerson() ? 'personal' : $profile->getPublicId()));
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        return json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['csrf']['verification'];
    }

    private function mutate(KernelBrowser $client, Profile $profile, string $suffix, string $method, array $data, string $csrf): void
    {
        $client->jsonRequest($method, '/api/profiles/'.$profile->getPublicId().'/verification'.$suffix, $data, ['HTTP_X_CSRF_TOKEN' => $csrf]);
    }

    private function json(KernelBrowser $client): array { return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR); }

}
