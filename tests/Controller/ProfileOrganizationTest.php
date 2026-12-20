<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProfileOrganizationTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-company-');
        if ($path === false) throw new \RuntimeException('Could not create the isolated test database.');
        $this->databasePath = $path;
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example'] as $key => $value) {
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

    public function testOrganizationHeaderBreaksOnlyBetweenVisibleTaglineAndIndustry(): void
    {
        [$client, , $person, $organization] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tagline = 'Giving old buildings new lives.';
        $industry = 'Architecture & Engineering';
        $organization->setPublishedData($organization->getPublishedData() + [
            'tagline' => $tagline, 'industry' => ['name' => $industry],
            'legalName' => 'Acme Architecture & Engineering, Inc.',
        ]);
        $this->organization($em, 'org_tagline', 'tagline-only', ['displayName' => 'Acme', 'tagline' => $tagline]);
        $this->organization($em, 'org_industry', 'industry-only', ['displayName' => 'Acme', 'industry' => $industry]);
        $person->setPublishedData(array_replace($person->getPublishedData(), ['jobTitle' => 'Partner', 'organization' => 'Acme']));
        $em->flush();

        $client->request('GET', '/published-company');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.card-heading-details [itemprop="slogan"]', $tagline);
        self::assertSelectorExists('.card-heading-details [itemprop="slogan"] + br');
        self::assertSelectorTextSame('.card-role-company', $tagline.' '.$industry);
        self::assertSelectorTextSame('[itemprop="legalName"]', 'Acme Architecture & Engineering, Inc.');

        foreach (['/tagline-only' => $tagline, '/industry-only' => $industry] as $path => $expected) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('.card-role-company', $expected);
            self::assertSelectorNotExists('.card-role-company br');
        }

        $client->request('GET', '/person-company');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[itemprop="jobTitle"] + .card-role-company-separator', ',');
        self::assertSelectorTextSame('.card-company-inline', 'Acme');
        self::assertSelectorNotExists('.card-role-company br');
    }

    public function testOrganizationPreviewsUseConditionalLineBreaks(): void
    {
        [$client, $owner, , $organization] = $this->fixture();
        $client->loginUser($owner);
        $previews = [
            'card' => ['/editor', '/profile-id', '/card'],
            'extension' => ['/projects', '/publications', '/app/services', '/app/team'],
            'wallet' => ['/wallet'],
        ];
        foreach ($previews as $scope => $paths) {
            $separator = $scope === 'card' ? 'data-org-meta-separator' : 'data-'.$scope.'-org-meta-separator';
            foreach ($paths as $path) {
                $client->request('GET', $path, ['profile' => $organization->getPublicId()]);
                self::assertResponseIsSuccessful();
                self::assertSelectorExists('[data-'.$scope.'-organization-meta] br['.$separator.']');
            }
        }
    }

    public function testSuggestionsOnlySearchPublishedOrganizationNamesAndCurrentHandles(): void
    {
        [$client, $owner] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->organization($em, 'org_legacy', 'legacy-company', ['displayName' => '', 'name' => 'Legacy Name']);
        $this->organization($em, 'org_handle', 'handle-only-company', ['displayName' => '', 'name' => '']);
        $this->organization($em, 'org_unicode', 'unicode-company', ['displayName' => 'MÜLLER & Söhne']);
        $this->organization($em, 'org_literal', 'literal-company', ['displayName' => 'Literal_%! Company']);
        $this->organization($em, 'org_unpublished', 'unpublished-company', null);
        $this->organization($em, 'org_deleted', 'deleted-company', ['displayName' => 'Deleted Company'])->softDelete();
        for ($i = 0; $i < 90; ++$i) $this->organization($em, 'org_early_'.$i, sprintf('early-company-%03d', $i), ['displayName' => 'Earlier Candidate']);
        $this->organization($em, 'org_last', 'zzzz-last-company', ['displayName' => 'Late Searchtarget']);
        for ($i = 0; $i < 12; ++$i) $this->organization($em, 'org_limit_'.$i, sprintf('result-company-%03d', $i), ['displayName' => 'Result Candidate']);
        $em->flush();
        $client->loginUser($owner);
        foreach (['PRIVATE_DRAFT_CANARY', 'PRIVATE_LEGAL_CANARY', 'PRIVATE_ACCOUNT_CANARY', 'PUBLIC_BIO_CANARY', 'Person Only', 'Unpublished', 'Deleted Company', '%%'] as $query) {
            self::assertSame([], $this->search($client, $query), $query);
        }
        self::assertSame([['profileId' => 'org_company_target', 'name' => 'Published Company', 'handle' => 'published-company', 'url' => 'https://profiles.example/published-company']], $this->search($client, 'published company'));
        self::assertSame('Legacy Name', $this->search($client, 'Legacy Name')[0]['name']);
        self::assertSame('handle-only-company', $this->search($client, 'handle-only-company')[0]['name']);
        self::assertSame('MÜLLER & Söhne', $this->search($client, 'müller')[0]['name']);
        self::assertSame('org_literal', $this->search($client, '_%!')[0]['profileId']);
        self::assertSame('org_last', $this->search($client, 'Searchtarget')[0]['profileId']);
        self::assertSame('org_company_target', $this->search($client, '/published-company')[0]['profileId']);
        self::assertSame('org_company_target', $this->search($client, '@published-company')[0]['profileId']);
        self::assertCount(8, $this->search($client, 'Result Candidate'));
    }

    public function testSearchNeedsPersonalProfileEditAccessAndBoundsInput(): void
    {
        [$client, $owner] = $this->fixture();
        $client->request('GET', '/api/profiles/per_company_person/organizations/search?q=Company');
        self::assertResponseRedirects('/login');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new Profile('per_foreign_company', ProfileType::Person, 'foreign-company-person'));
        $em->flush();
        $client->loginUser($owner);
        $client->request('GET', '/api/profiles/per_foreign_company/organizations/search?q=Company');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/api/profiles/org_company_target/organizations/search?q=Company');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/api/profiles/per_missing/organizations/search?q=Company');
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->search($client, 'a'));
        $client->request('GET', '/api/profiles/per_company_person/organizations/search?q='.str_repeat('a', 81));
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', '/api/profiles/per_company_person/organizations/search?q%5B%5D=Company');
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', '/editor?profile=personal');
        self::assertResponseIsSuccessful();
        self::assertSame('/api/profiles/per_company_person/organizations/search', $this->bootstrap($client)['api']['organizationSearch']);
        $client->request('GET', '/editor?profile=org_company_target');
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('organizationSearch', $this->bootstrap($client)['api']);
    }

    public function testSearchRateLimitReturnsRetryAfter(): void
    {
        [$client, $owner] = $this->fixture();
        $client->disableReboot();
        $client->loginUser($owner);
        $this->search($client, 'Company');
        self::assertTrue(self::getContainer()->get('limiter.profile_organization_search')->create('user:'.$owner->getId())->consume(119)->isAccepted());
        $client->request('GET', '/api/profiles/per_company_person/organizations/search?q=Company');
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertArrayNotHasKey('results', json_decode($client->getResponse()->getContent(), true));
    }

    public function testSaveCanonicalizesCompanyAndCvLinksWithoutPublishingDrafts(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/editor?profile=personal');
        $boot = $this->bootstrap($client);
        $draft = $person->getDraftData();
        $draft['organization'] = 'Published Company';
        $draft['visibility']['organization'] = true;
        $draft['organizationProfile'] = ['profileId' => 'org_company_target', 'handle' => 'forged', 'url' => 'javascript:FORGED_COMPANY', 'private' => 'PRIVATE_REFERENCE_CANARY'];
        $draft['extensions']['career'] = ['enabled' => true, 'experience' => [
            ['id' => 'linked', 'role' => 'Designer', 'organization' => 'Company Alias', 'organizationProfile' => $draft['organizationProfile'], 'public' => true],
            ['id' => 'manual', 'role' => 'Consultant', 'organization' => 'Manual Company', 'organizationProfile' => ['profileId' => 'org_missing', 'url' => 'https://evil.example/PRIVATE_TOKEN'], 'public' => true],
            ['id' => 'private', 'role' => 'PRIVATE_CAREER_CANARY', 'organization' => 'Private Company', 'organizationProfile' => $draft['organizationProfile'], 'public' => false],
            ['id' => 'fake-public', 'role' => 'STRING_PUBLIC_CANARY', 'organization' => 'Private Company', 'organizationProfile' => $draft['organizationProfile'], 'public' => 'true'],
        ]];
        $ack = $this->save($client, $boot, $draft, 'preserve');
        $reference = ['profileId' => 'org_company_target', 'handle' => 'published-company', 'url' => 'https://profiles.example/published-company'];
        self::assertSame($reference, $ack['draft']['organizationProfile']);
        self::assertSame($reference, $ack['draft']['extensions']['career']['experience'][0]['organizationProfile']);
        self::assertNull($ack['draft']['extensions']['career']['experience'][1]['organizationProfile']);
        self::assertArrayNotHasKey('organizationProfile', $ack['published']['payload']);
        self::assertArrayNotHasKey('career', $ack['published']['payload']['extensions'] ?? []);
        $published = $this->save($client, $boot, $ack['draft'], 'publish')['published']['payload'];
        $publicReference = ['profileId' => 'org_company_target', 'url' => 'https://profiles.example/published-company'];
        self::assertSame($publicReference, $published['organizationProfile']);
        self::assertCount(2, $published['extensions']['career']['experience']);
        self::assertSame('Company Alias', $published['extensions']['career']['experience'][0]['organization']);
        self::assertSame($publicReference, $published['extensions']['career']['experience'][0]['organizationProfile']);
        self::assertArrayNotHasKey('organizationProfile', $published['extensions']['career']['experience'][1]);
        foreach (['PRIVATE_CAREER_CANARY', 'STRING_PUBLIC_CANARY', 'PRIVATE_REFERENCE_CANARY', 'FORGED_COMPANY', 'evil.example'] as $secret) self::assertStringNotContainsString($secret, json_encode($published));
        $client->request('GET', '/person-company.json');
        self::assertResponseIsSuccessful();
        self::assertSame($publicReference, json_decode($client->getResponse()->getContent(), true)['organizationProfile']);
        self::assertSame(2, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ProfileMembership::class)->count([]));
        $client->request('GET', '/editor?profile=personal');
        $reloaded = $this->bootstrap($client)['states']['personal'];
        self::assertSame($reference, $reloaded['draft']['organizationProfile']);
    }

    public function testVisibilityAndMalformedReferencesFailClosed(): void
    {
        [, , $person, $organization] = $this->fixture();
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $draft = $person->getDraftData();
        $draft['organization'] = 'PRIVATE_COMPANY_CANARY';
        $draft['organizationProfile'] = ['profileId' => 'org_company_target'];
        foreach ([false, null, 'true', 1] as $private) {
            $draft['visibility']['organization'] = $private;
            $published = $sanitizer->publishFromDraft($person, $draft);
            self::assertArrayNotHasKey('organization', $published);
            self::assertArrayNotHasKey('organizationProfile', $published);
        }
        $draft['visibility']['organization'] = true;
        foreach ([null, 'org_company_target', ['profileId' => ['org_company_target']], ['profileId' => 'per_company_person'], ['profileId' => 'org_missing'], ['profileId' => "org_company_target\n"], ['url' => 'https://evil.example']] as $invalid) {
            $draft['organizationProfile'] = $invalid;
            $draft['extensions']['career'] = ['enabled' => true, 'experience' => [['role' => 'Role', 'organization' => 'Company', 'organizationProfile' => $invalid, 'public' => true]]];
            $saved = $sanitizer->sanitizeDraft($person, $draft);
            self::assertNull($saved['organizationProfile']);
            self::assertNull($saved['extensions']['career']['experience'][0]['organizationProfile']);
            $public = $sanitizer->publishFromDraft($person, $saved);
            self::assertSame('PRIVATE_COMPANY_CANARY', $public['organization']);
            self::assertArrayNotHasKey('organizationProfile', $public);
            self::assertArrayNotHasKey('organizationProfile', $public['extensions']['career']['experience'][0]);
        }
        $draft['organization'] = '  ';
        $draft['organizationProfile'] = ['profileId' => 'org_company_target'];
        self::assertNull($sanitizer->sanitizeDraft($person, $draft)['organizationProfile']);
        $draft['organization'] = 'Company';
        $orgDraft = $sanitizer->sanitizeDraft($organization, array_replace($draft, ['organizationName' => 'Company']));
        self::assertArrayNotHasKey('organizationProfile', $orgDraft);
        self::assertArrayNotHasKey('organizationProfile', $orgDraft['extensions']['career']['experience'][0]);
        self::assertArrayNotHasKey('career', $sanitizer->publishFromDraft($organization, $orgDraft)['extensions'] ?? []);
    }

    public function testCompanyReferencesRefreshOnlyOnSaveAndRespectUnpublicationAndDeletion(): void
    {
        [, , $person, $organization] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $draft = $person->getDraftData();
        $draft['organization'] = 'Published Company';
        $draft['visibility']['organization'] = true;
        $draft['organizationProfile'] = ['profileId' => $organization->getPublicId()];
        $saved = $sanitizer->sanitizeDraft($person, $draft);
        $person->setDraftData($saved)->setPublishedData($sanitizer->publishFromDraft($person, $saved));
        $em->flush();
        $organization->setHandle('renamed-company')->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        self::assertSame('https://profiles.example/published-company', $person->getPublicPayload()['organizationProfile']['url']);
        self::assertSame('https://profiles.example/renamed-company', $sanitizer->sanitizeDraft($person, $saved)['organizationProfile']['url']);
        $snapshot = $organization->getPublishedData();
        $organization->setPublishedData(null);
        $em->flush();
        self::assertNull($sanitizer->sanitizeDraft($person, $saved)['organizationProfile']);
        self::assertSame('Published Company', $sanitizer->sanitizeDraft($person, $saved)['organization']);
        self::assertArrayNotHasKey('organizationProfile', $sanitizer->publishFromDraft($person, $saved));
        $organization->setPublishedData($snapshot)->softDelete();
        $em->flush();
        self::assertNull($sanitizer->sanitizeDraft($person, $saved)['organizationProfile']);
    }

    public function testCvReferenceCountIsBoundedAndOtherSectionsRemainUntouched(): void
    {
        [, , $person] = $this->fixture();
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $draft = $person->getDraftData();
        $draft['extensions']['career'] = ['enabled' => true, 'skills' => [['name' => 'PHP', 'public' => true]], 'experience' => array_fill(0, 25, ['role' => 'Role', 'organization' => 'Company', 'organizationProfile' => ['profileId' => 'org_company_target'], 'public' => true])];
        $saved = $sanitizer->sanitizeDraft($person, $draft);
        self::assertCount(20, $saved['extensions']['career']['experience']);
        self::assertSame($draft['extensions']['career']['skills'], $saved['extensions']['career']['skills']);
        self::assertCount(20, $sanitizer->publishFromDraft($person, $saved)['extensions']['career']['experience']);
        foreach (array_keys($draft['extensions']['career']['experience']) as $index) $draft['extensions']['career']['experience'][$index]['public'] = $index >= 20;
        self::assertSame([], $sanitizer->publishFromDraft($person, $draft)['extensions']['career']['experience'], 'The 20-row cap applies before visibility filtering, including direct publication.');
        $draft['extensions']['career']['experience'] = ['unexpected' => ['organization' => 'Company', 'organizationProfile' => ['profileId' => 'org_company_target']]];
        self::assertSame([], $sanitizer->sanitizeDraft($person, $draft)['extensions']['career']['experience']);
    }

    public function testRenamedOrganizationsKeepPreviouslyPublishedCompanyLinksReachable(): void
    {
        [$client, $owner, $person, $organization] = $this->fixture();
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $draft = $person->getDraftData();
        $draft['organization'] = 'Published Company';
        $draft['organizationProfile'] = ['profileId' => $organization->getPublicId()];
        $draft['visibility']['organization'] = true;
        $person->setPublishedData($sanitizer->publishFromDraft($person, $draft));
        $organization->setHandle('renamed-company')->refreshPublishedAddress('https://profiles.example');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->request('GET', '/person-company.json');
        self::assertResponseIsSuccessful();
        self::assertSame('https://profiles.example/published-company', json_decode($client->getResponse()->getContent(), true)['organizationProfile']['url']);
        $client->request('GET', '/published-company?ref=company');
        self::assertResponseRedirects('/renamed-company?ref=company', 301);
        $client->request('GET', '/renamed-company');
        self::assertResponseIsSuccessful();
        $client->loginUser($owner);
        self::assertSame('renamed-company', $this->search($client, 'Published Company')[0]['handle']);
        self::assertSame([], $this->search($client, 'published-company'), 'Historical handles redirect but are not the current suggestion username.');
    }

    /** @return array{KernelBrowser,User,Profile,Profile} */
    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('PRIVATE_ACCOUNT_CANARY@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $person = new Profile('per_company_person', ProfileType::Person, 'person-company');
        $draft = (new ProfileDraftFactory())->create(ProfileType::Person, 'person-company', 'Person Only');
        $person->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($person, $draft));
        $organization = $this->organization($em, 'org_company_target', 'published-company', ['displayName' => 'Published Company', 'name' => 'Published Company', 'bio' => 'PUBLIC_BIO_CANARY']);
        $em->persist($owner);
        $em->persist($person);
        $em->persist(new ProfileMembership($owner, $person, MembershipRole::Owner));
        $em->persist(new ProfileMembership($owner, $organization, MembershipRole::Owner));
        $em->flush();
        return [$client, $owner, $person, $organization];
    }

    private function organization(EntityManagerInterface $em, string $id, string $handle, ?array $published): Profile
    {
        $profile = new Profile($id, ProfileType::Organization, $handle);
        $draft = (new ProfileDraftFactory())->create(ProfileType::Organization, $handle, 'PRIVATE_DRAFT_CANARY');
        $draft['legalName'] = 'PRIVATE_LEGAL_CANARY';
        $profile->setDraftData($draft)->setPublishedData($published === null ? null : $published + ['id' => $id, 'handle' => $handle, 'profileType' => 'organization', 'url' => 'https://profiles.example/'.$handle]);
        $em->persist($profile);
        return $profile;
    }

    private function search(KernelBrowser $client, string $query): array
    {
        $client->request('GET', '/api/profiles/per_company_person/organizations/search?q='.rawurlencode($query));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['results'];
    }

    private function save(KernelBrowser $client, array $boot, array $draft, string $action): array
    {
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => $action], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function bootstrap(KernelBrowser $client): array
    {
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        return json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
