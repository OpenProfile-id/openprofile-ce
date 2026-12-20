<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileAffiliation;
use App\Entity\ProfileMembership;
use App\Entity\ProfileVerification;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use App\Service\ProfileVerificationManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PublicVerificationTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-public-proof-');
        if ($path === false) throw new \RuntimeException('Could not create an isolated test database.');
        $this->databasePath = $path;
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example'] as $key => $value) {
            $this->previousEnvironment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $_ENV[$key] = $value; putenv($key.'='.$value);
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

    public function testServerEvidenceIsPrivateByDefaultAndPublicInEveryRepresentationWithoutRepublishing(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $github = $manager->upsertVerified($person, 'github', '123456', ['login' => 'octocat', 'url' => 'https://github.com/octocat', 'accessToken' => 'SECRET_TOKEN'], new \DateTimeImmutable('+1 day'));
        $linkedin = $manager->upsertVerified($person, 'linkedin', 'SECRET_SUBJECT', ['name' => 'SECRET_PROVIDER_NAME', 'url' => 'https://linkedin.com/in/SECRET_LINK'], new \DateTimeImmutable('+1 day'));
        $publication = $person->getPublishedData();
        $publishedAt = $person->getPublishedAt();
        $client->disableReboot();
        $client->request('GET', '/proof-person.json');
        self::assertArrayNotHasKey('proofs', $this->json($client));
        $manager->setVisibility($github, true);
        $manager->setVisibility($linkedin, true);
        $client->request('GET', '/proof-person');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '.card-proof');
        self::assertSelectorExists('[data-proof-kind="github"] a[rel="me ugc nofollow noopener noreferrer"]');
        self::assertSelectorCount(1, '[data-proof-kind="github"] a');
        self::assertSelectorTextSame('[data-proof-kind="github"] a.card-proof-subject', 'octocat');
        self::assertSelectorTextContains('[data-proof-kind="linkedin"]', 'LinkedIn');
        self::assertSelectorCount(0, '[data-proof-kind="linkedin"] a');
        self::assertSelectorTextSame('[data-proof-kind="linkedin"] strong.card-proof-subject', 'LinkedIn account');
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/proof-person'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective($suffix === '' ? 'no-store' : 'no-cache'));
            self::assertSame($suffix !== '', $client->getResponse()->headers->has('ETag'));
            $body = $client->getResponse()->getContent();
            self::assertStringContainsString('GitHub', $body, $suffix);
            self::assertStringContainsString('LinkedIn', $body, $suffix);
            self::assertStringNotContainsString('SECRET_', $body, $suffix);
            self::assertStringNotContainsString('FORGED_', $body, $suffix);
        }
        self::assertSame($publication, $person->getPublishedData());
        self::assertSame($publishedAt, $person->getPublishedAt());
        $client->loginUser($owner);
        $client->request('GET', '/editor');
        $boot = $this->bootstrap($client);
        self::assertCount(2, $boot['states']['personal']['published']['payload']['proofs']);
        self::assertSame($boot['states']['personal']['proofs'], $boot['states']['personal']['published']['payload']['proofs']);
        self::assertSame('/api/profiles/per_proofperson/verification', $boot['api']['verification']);
        $draft = $person->getDraftData();
        $draft['proofs'] = [['kind' => 'github', 'subject' => 'FORGED_DRAFT']];
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'publish', 'proofs' => $draft['proofs']], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $state = $this->json($client);
        self::assertArrayNotHasKey('proofs', $state['draft']);
        self::assertCount(2, $state['published']['payload']['proofs']);
        self::assertStringNotContainsString('FORGED_', json_encode($state, JSON_THROW_ON_ERROR));
    }

    public function testLinkedInProfileLinkUsesOnlyPublishedPublicSocialLinksAndDisappearsWhenRemoved(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $linkedin = $manager->upsertVerified($person, 'linkedin', 'SECRET_SUBJECT', ['url' => 'https://www.linkedin.com/in/SECRET-PROVIDER'], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($linkedin, true);
        $draft = $person->getDraftData();
        $draft['links'] = [
            ['id' => 'private-link', 'label' => 'LinkedIn', 'url' => 'https://www.linkedin.com/in/SECRET-DRAFT', 'public' => false],
            ['id' => 'unpublished-link', 'label' => 'LinkedIn', 'url' => 'https://www.linkedin.com/in/SECRET-UNPUBLISHED', 'public' => true],
        ];
        $person->setDraftData($draft);
        $em->flush();
        $client->disableReboot();
        $client->request('GET', '/proof-person.json');
        self::assertArrayNotHasKey('profileLink', $this->json($client)['proofs'][0]);
        self::assertStringNotContainsString('SECRET-', $client->getResponse()->getContent());

        $publication = $person->getPublicPayload();
        $url = 'https://www.linkedin.com/in/published-person/';
        $publication['links'] = [['id' => 'linkedin', 'label' => 'LinkedIn', 'url' => $url]];
        $person->setPublishedData($publication);
        $em->flush();
        $client->request('GET', '/proof-person');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-proof-kind="linkedin"] summary span:last-child', 'LinkedIn');
        self::assertSelectorExists('[data-proof-kind="linkedin"] a[href="'.$url.'"]');
        self::assertSelectorExists('[data-proof-kind="linkedin"] a[rel="ugc nofollow noopener noreferrer"]');
        self::assertSelectorCount(1, '[data-proof-kind="linkedin"] a');
        self::assertSelectorTextSame('[data-proof-kind="linkedin"] a.card-proof-subject', 'published-person');
        self::assertSelectorNotExists('[data-proof-kind="linkedin"] .card-proof-counterparty');
        self::assertSelectorTextContains('[data-proof-kind="linkedin"] .card-proof-scope', 'supplied by the owner');
        self::assertSelectorTextContains('[data-proof-kind="linkedin"] .card-proof-scope', 'outside that check');
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/proof-person'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('SECRET-', $client->getResponse()->getContent(), $suffix);
        }
        $client->request('GET', '/proof-person.json');
        $public = $this->json($client)['proofs'][0];
        self::assertSame($url, $public['profileLink']);
        self::assertSame('self_published', $public['profileLinkSource']);
        self::assertArrayNotHasKey('url', $public);
        $client->request('GET', '/proof-person.jsonld');
        self::assertArrayNotHasKey('op:url', $this->json($client)['op:proofs'][0]);

        // Publishing a removal changes navigation without altering the sign-in proof.
        unset($publication['links']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $person = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_proofperson']);
        $person->setPublishedData($publication);
        $em->flush();
        $client->request('GET', '/proof-person.json');
        self::assertCount(1, $this->json($client)['proofs']);
        self::assertArrayNotHasKey('profileLink', $this->json($client)['proofs'][0]);
        $client->request('GET', '/proof-person');
        self::assertSelectorCount(0, '[data-proof-kind="linkedin"] a');
        self::assertSelectorTextSame('[data-proof-kind="linkedin"] strong.card-proof-subject', 'LinkedIn account');
    }

    public function testVisibilityRevocationAndExpiryAffectFreshPublicReadsImmediately(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $proof = $manager->upsertVerified($person, 'github', '123456', ['login' => 'octocat', 'url' => 'https://github.com/octocat'], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($proof, true);
        $id = $proof->getId();
        $client->loginUser($owner);
        $client->request('GET', '/editor');
        $boot = $this->bootstrap($client);
        $headers = ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']];
        $path = $boot['api']['verification'].'/evidence/'.$id;
        $client->jsonRequest('PATCH', $path, ['public' => false], $headers);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/proof-person.json');
        self::assertArrayNotHasKey('proofs', $this->json($client));
        $client->jsonRequest('PATCH', $path, ['public' => true], $headers);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/proof-person.json');
        self::assertCount(1, $this->json($client)['proofs']);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE profile_verification SET expires_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $id]);
        $client->request('GET', '/proof-person.json');
        self::assertArrayNotHasKey('proofs', $this->json($client));
        $client->jsonRequest('DELETE', $path, [], $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ProfileVerification::class)->count([]));
    }

    public function testRetiredHistoricalEvidenceAndForgedSnapshotsStayOutOfPublicReadsAndBootstrap(): void
    {
        [$client, $owner, $person, $organization] = $this->fixture();
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $domain = new ProfileVerification($organization, 'domain', 'RETIRED_DOMAIN.example.com');
        $domain->verify(['recordName' => '_openprofile.RETIRED_DOMAIN.example.com', 'recordValue' => 'SECRET_DNS_TOKEN'], new \DateTimeImmutable('+1 day'), null);
        $domain->setPublic(true);
        $em->persist($domain);
        $github = $manager->upsertVerified($person, 'github', '123456', ['login' => 'octocat', 'url' => 'https://github.com/octocat'], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($github, true);
        $mail = new ProfileVerification($person, 'work_email', $organization->getPublicId());
        $mail->verify(['domain' => 'RETIRED_MAIL_DOMAIN.example'], new \DateTimeImmutable('+90 days'), null);
        $mail->setPublic(true);
        $relation = new ProfileAffiliation($person, $organization, $person);
        $relation->confirm(new \DateTimeImmutable('+90 days'));
        $relation->setPublicFor($person, true);
        $relation->setPublicFor($organization, true);
        $em->persist($mail);
        $em->persist($relation);
        $forged = [
            ['kind' => 'work_email', 'subject' => 'RETIRED_FORGED_MAIL.example', 'verifiedAt' => (new \DateTimeImmutable('-1 minute'))->format(DATE_ATOM), 'expiresAt' => (new \DateTimeImmutable('+90 days'))->format(DATE_ATOM)],
            ['kind' => 'affiliation', 'subject' => 'RETIRED_FORGED_AFFILIATION', 'verifiedAt' => (new \DateTimeImmutable('-1 minute'))->format(DATE_ATOM), 'expiresAt' => (new \DateTimeImmutable('+90 days'))->format(DATE_ATOM)],
        ];
        $draft = $person->getDraftData();
        $draft['proofs'] = $forged;
        $publication = $person->getPublishedData();
        $publication['proofs'] = $forged;
        $person->setDraftData($draft)->setPublishedData($publication);
        $em->flush();
        $storedDraft = $person->getDraftData();
        $storedPublication = $person->getPublishedData();
        $publishedAt = $person->getPublishedAt();
        foreach (['proof-person', 'proof-company'] as $handle) {
            foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
                $client->request('GET', '/'.$handle.$suffix);
                self::assertResponseIsSuccessful();
                $body = $client->getResponse()->getContent();
                foreach (['RETIRED_', 'work_email', 'Affiliation confirmed', 'Work email confirmed', 'Company email confirmed'] as $canary) self::assertStringNotContainsString($canary, $body, $handle.$suffix);
                if ($handle === 'proof-person') self::assertStringContainsString('GitHub', $body);
                self::assertStringNotContainsString('Domain confirmed', $body);
            }
        }
        $client->loginUser($owner);
        $client->request('GET', '/editor');
        self::assertResponseIsSuccessful();
        $boot = $this->bootstrap($client);
        self::assertSame(['github'], array_column($boot['states']['personal']['proofs'], 'kind'));
        self::assertStringNotContainsString('RETIRED_', json_encode($boot, JSON_THROW_ON_ERROR));
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        $state = $this->json($client);
        self::assertSame(['github'], array_column($state['evidence'], 'kind'));
        self::assertArrayNotHasKey('affiliations', $state);
        self::assertSame($storedDraft, $person->getDraftData());
        self::assertSame($storedPublication, $person->getPublishedData());
        self::assertSame($publishedAt, $person->getPublishedAt());
        self::assertTrue($em->find(ProfileVerification::class, $mail->getId())->isPublic());
        self::assertTrue($em->find(ProfileVerification::class, $domain->getId())->isPublic(), 'Historical domain rows stay stored but inactive.');
        self::assertTrue($em->find(ProfileAffiliation::class, $relation->getId())->isPublicTogether());
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'publish', 'proofs' => $forged], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('RETIRED_', $client->getResponse()->getContent());
        self::assertSame(['github'], array_column($this->json($client)['published']['payload']['proofs'], 'kind'));
    }

    public function testWebsiteMarkerUsesOnlyMatchingPublishedLinksAndFollowsEvidenceVisibility(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $url = 'https://website.example.org/';
        $publication = $person->getPublicPayload();
        $publication['links'] = [
            ['id' => 'home', 'label' => 'My website', 'url' => 'https://website.example.org'],
            ['id' => 'page', 'label' => 'Other page', 'url' => 'https://website.example.org/about'],
            ['id' => 'query', 'label' => 'Other query', 'url' => 'https://website.example.org/?other=1'],
            ['id' => 'subdomain', 'label' => 'Subdomain', 'url' => 'https://www.website.example.org/'],
        ];
        $person->setPublishedData($publication);
        $draft = $person->getDraftData();
        $draft['links'] = [['id' => 'draft', 'label' => 'SECRET_DRAFT_LINK', 'url' => 'https://draft.example.org', 'public' => true]];
        $person->setDraftData($draft);
        $em->flush();
        $stored = $person->getPublishedData();
        $proof = $manager->upsertVerified($person, 'website', $url, ['url' => $url, 'profileUrl' => 'https://profiles.example/proof-person'], new \DateTimeImmutable('+1 day'));
        $client->request('GET', '/proof-person');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(0, '[data-website-proof]');
        $manager->setVisibility($proof, true);
        $client->request('GET', '/proof-person');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-website-proof]');
        self::assertSelectorExists('a[href="https://website.example.org"] [data-website-proof][role="img"][aria-label="Verified website link"]');
        self::assertSelectorCount(0, '[data-card-proofs]');
        self::assertSelectorCount(0, '[data-proof-kind="website"]');
        self::assertSelectorCount(0, 'a[href="https://website.example.org/about"] [data-website-proof]');
        self::assertStringNotContainsString('SECRET_DRAFT_LINK', $client->getResponse()->getContent());
        self::assertSame($stored, $person->getPublishedData());
        $client->request('GET', '/proof-person.json');
        self::assertSame('website', $this->json($client)['proofs'][0]['kind'], 'Machine-readable scoped evidence remains available.');
        self::assertArrayNotHasKey('verified', $this->json($client)['links'][0]);

        // HTTP requests reset Doctrine's unit of work. Mutate the fresh entity
        // that the next request will read, not a detached earlier fixture.
        $id = $proof->getId();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $manager->setVisibility($em->find(ProfileVerification::class, $id), false);
        $client->request('GET', '/proof-person');
        self::assertSelectorCount(0, '[data-website-proof]');
        self::assertSelectorExists('a[href="https://website.example.org"]');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $proof = $em->find(ProfileVerification::class, $id);
        $manager->setVisibility($proof, true);
        $proof->verify(['url' => $url, 'profileUrl' => 'https://profiles.example/proof-person'], new \DateTimeImmutable('-1 day'), null);
        $em->flush();
        $client->request('GET', '/proof-person');
        self::assertSelectorCount(0, '[data-website-proof]');
        self::assertSelectorExists('a[href="https://website.example.org"]');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(ProfileVerificationManager::class)->revoke($em->find(ProfileVerification::class, $id));
        $client->request('GET', '/proof-person');
        self::assertSelectorCount(0, '[data-website-proof]');
        self::assertSelectorExists('a[href="https://website.example.org"]');
    }

    public function testStoredFlagsAndAnotherProfilesEvidenceCannotMarkAPublicLink(): void
    {
        [$client, $owner, $person, $organization] = $this->fixture();
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $url = 'https://website.example.org/';
        $forged = ['id' => 'FORGED_MARKER', 'kind' => 'website', 'subject' => $url, 'url' => $url, 'verifiedAt' => (new \DateTimeImmutable('-1 minute'))->format(DATE_ATOM), 'expiresAt' => (new \DateTimeImmutable('+1 day'))->format(DATE_ATOM)];
        $publication = $person->getPublicPayload();
        $publication['links'] = [['id' => 'home', 'label' => 'Website', 'url' => $url, 'verified' => true]];
        $publication['proofs'] = [$forged];
        $publication['websiteLinkProofs'] = [$url => $forged];
        $person->setPublishedData($publication);
        $em->flush();
        $foreign = $manager->upsertVerified($organization, 'website', $url, ['url' => $url, 'profileUrl' => 'https://profiles.example/proof-company'], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($foreign, true);
        $client->request('GET', '/proof-person');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(0, '[data-website-proof]');
        self::assertSelectorExists('a[href="'.$url.'"]');
        $own = $manager->upsertVerified($person, 'website', 'https://destination.example.org/', ['url' => 'https://destination.example.org/', 'profileUrl' => 'https://profiles.example/proof-person'], new \DateTimeImmutable('+1 day'));
        $manager->setVisibility($own, true);
        $client->request('GET', '/proof-person');
        self::assertSelectorCount(0, '[data-website-proof]', 'A final redirect destination cannot verify an unobserved source URL.');
    }

    public function testOrcidIsPrivateUntilSharedAndRendersItsAuthenticatedRecordWithoutProviderInternals(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $client->disableReboot();
        $manager = self::getContainer()->get(ProfileVerificationManager::class);
        $identifier = '0000-0002-1694-233X';
        $url = 'https://orcid.org/'.$identifier;
        $proof = $manager->upsertVerified($person, 'orcid', $identifier, ['url' => $url, 'name' => 'SECRET_NAME', 'accessToken' => 'SECRET_TOKEN'], new \DateTimeImmutable('+1 day'));
        $client->request('GET', '/proof-person');
        self::assertSelectorCount(0, '[data-proof-kind="orcid"]');
        $manager->setVisibility($proof, true);
        $client->request('GET', '/proof-person');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-proof-kind="orcid"]');
        self::assertSelectorTextSame('[data-proof-kind="orcid"] summary span:last-child', 'ORCID');
        self::assertSelectorExists('[data-proof-kind="orcid"] a[href="'.$url.'"][rel="me ugc nofollow noopener noreferrer"]');
        self::assertSelectorCount(1, '[data-proof-kind="orcid"] a');
        self::assertSelectorTextSame('[data-proof-kind="orcid"] a.card-proof-subject', $identifier);
        self::assertSelectorNotExists('[data-proof-kind="orcid"] img');
        self::assertSelectorTextContains('[data-proof-kind="orcid"] .card-proof-scope', 'authenticated through ORCID sign-in');
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/proof-person'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($identifier, str_replace(['\\-', "\r\n "], ['-', ''], $client->getResponse()->getContent()), $suffix);
            self::assertStringNotContainsString('SECRET_', $client->getResponse()->getContent(), $suffix);
        }
        $client->loginUser($owner);
        $client->request('GET', '/verification');
        $boot = $this->bootstrap($client);
        $client->jsonRequest('PATCH', $boot['api']['verification'].'/evidence/'.$proof->getId(), ['public' => false], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['verification']]);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/proof-person');
        self::assertSelectorCount(0, '[data-proof-kind="orcid"]');
        $client->request('GET', '/proof-person.json');
        self::assertArrayNotHasKey('proofs', $this->json($client));
    }

    private function fixture(): array
    {
        // Keep repeated suites independent of the persistent IP rate-limit bucket.
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2))]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('SECRET_ACCOUNT@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $em->persist($owner);
        $profiles = [];
        foreach ([[ProfileType::Person, 'per_proofperson', 'proof-person'], [ProfileType::Organization, 'org_proofcompany', 'proof-company']] as [$type, $id, $handle]) {
            $profile = new Profile($id, $type, $handle);
            $draft = (new ProfileDraftFactory())->create($type, $handle, $type === ProfileType::Person ? 'SECRET_PRIVATE_NAME' : 'Proof Company');
            if ($type === ProfileType::Person) $draft['visibility']['firstName'] = $draft['visibility']['lastName'] = false;
            $profile->setDraftData($draft);
            $payload = self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft);
            $payload['proofs'] = [['kind' => 'github', 'subject' => 'FORGED_STORED']];
            $profile->setPublishedData($payload);
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
            $profiles[] = $profile;
        }
        $em->flush();
        return [$client, $owner, ...$profiles];
    }

    private function json(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function bootstrap(KernelBrowser $client): array
    {
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        return json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
