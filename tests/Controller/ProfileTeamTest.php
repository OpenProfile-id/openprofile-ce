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
use App\Tests\Fixtures\PhotoFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProfileTeamTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-team-');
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

    public function testSuggestionsOnlyMatchPublishedPersonalNamesOrHandles(): void
    {
        [$client, $owner] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->person($em, 'per_hidden', 'handle-only', ['firstName' => '', 'lastName' => '', 'displayName' => 'STALE_HIDDEN_CANARY']);
        $this->person($em, 'per_legacy', 'legacy-public', ['displayName' => 'Legacy Name']);
        $this->person($em, 'per_unicode', 'unicode-public', ['firstName' => 'Ümit', 'lastName' => 'MÜLLER']);
        $this->person($em, 'per_unpublished', 'unpublished-person', null);
        $deleted = $this->person($em, 'per_deleted', 'deleted-person', ['displayName' => 'Deleted Match']);
        $deleted->softDelete();
        for ($i = 0; $i < 90; ++$i) $this->person($em, 'per_early_'.$i, sprintf('early-person-%03d', $i), ['displayName' => 'Earlier Candidate']);
        $this->person($em, 'per_last', 'zzzz-last-profile', ['firstName' => 'Late', 'lastName' => 'Searchtarget']);
        for ($i = 0; $i < 12; ++$i) $this->person($em, 'per_limit_'.$i, sprintf('result-person-%03d', $i), ['displayName' => 'Result Candidate']);
        $em->flush();
        $client->loginUser($owner);
        foreach (['PRIVATE_DRAFT_CANARY', 'STALE_ALIAS_CANARY', 'STALE_HIDDEN_CANARY', 'PRIVATE_ACCOUNT_CANARY', 'Unpublished', 'Deleted Match', 'Company Only', 'PUBLIC_BIO_CANARY', '%%'] as $query) {
            self::assertSame([], $this->search($client, $query), $query);
        }
        $results = $this->search($client, 'Morgan');
        self::assertSame([['profileId' => 'per_team_person', 'name' => 'Cameron Morgan', 'handle' => 'alex-public', 'url' => 'https://profiles.example/alex-public']], $results);
        self::assertSame('handle-only', $this->search($client, 'handle-only')[0]['name']);
        self::assertSame('Legacy Name', $this->search($client, 'legacy name')[0]['name']);
        self::assertSame('Ümit MÜLLER', $this->search($client, 'müller')[0]['name']);
        self::assertSame('per_last', $this->search($client, 'Searchtarget')[0]['profileId'], 'Matches must not depend on being in the first page of the directory.');
        self::assertSame('per_team_person', $this->search($client, '/alex-public')[0]['profileId']);
        self::assertSame('per_team_person', $this->search($client, '@alex-public')[0]['profileId']);
        self::assertCount(8, $this->search($client, 'Result Candidate'));
    }

    public function testSearchRequiresOrganizationEditAccessAndBoundsInput(): void
    {
        [$client, $owner] = $this->fixture();
        $client->request('GET', '/api/profiles/org_team_company/team/search?q=Morgan');
        self::assertResponseRedirects('/login');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $foreign = new Profile('org_foreign', ProfileType::Organization, 'foreign-company');
        $em->persist($foreign);
        $em->flush();
        $client->loginUser($owner);
        $client->request('GET', '/api/profiles/org_foreign/team/search?q=Morgan');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/api/profiles/per_team_person/team/search?q=Morgan');
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->search($client, 'a'));
        $client->request('GET', '/api/profiles/org_team_company/team/search?q='.str_repeat('a', 81));
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', '/api/profiles/org_team_company/team/search?q%5B%5D=Morgan');
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', '/editor?profile=org_team_company');
        self::assertResponseIsSuccessful();
        self::assertSame('/api/profiles/org_team_company/team/search', $this->bootstrap($client)['api']['teamSearch']);
        $client->request('GET', '/editor?profile=personal');
        self::assertArrayNotHasKey('teamSearch', $this->bootstrap($client)['api']);
    }

    public function testDraftSavingCanonicalizesLinksButOnlyPublishingExposesPublicRows(): void
    {
        [$client, $owner, $organization] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/editor?profile=org_team_company');
        $boot = $this->bootstrap($client);
        $draft = $organization->getDraftData();
        $draft['extensions']['team'] = ['enabled' => true, 'items' => [
            ['id' => 'linked', 'name' => 'Cameron Morgan', 'position' => 'Founder', 'public' => true, 'profileId' => 'per_team_person', 'profileHandle' => 'forged', 'profileUrl' => 'javascript:FORGED_URL'],
            ['id' => 'manual', 'name' => 'Manual Colleague', 'position' => 'Design', 'public' => true, 'profileId' => 'per_missing', 'profileUrl' => 'https://evil.example/PRIVATE_TOKEN'],
            ['id' => 'private', 'name' => 'PRIVATE_EMPLOYEE_CANARY', 'position' => 'Private role', 'public' => false],
            ['id' => 'fake-public', 'name' => 'STRING_PUBLIC_CANARY', 'position' => '', 'public' => 'true'],
            ['id' => 'blank', 'name' => "\u{00A0}\u{FEFF}", 'position' => 'No name', 'public' => true],
            ['id' => 'org-link', 'name' => 'Organization Link Label', 'position' => '', 'public' => true, 'profileId' => 'org_team_company'],
        ]];
        $ack = $this->save($client, $boot, $draft, 'preserve');
        self::assertSame('alex-public', $ack['draft']['extensions']['team']['items'][0]['profileHandle']);
        self::assertSame('https://profiles.example/alex-public', $ack['draft']['extensions']['team']['items'][0]['profileUrl']);
        self::assertSame('', $ack['draft']['extensions']['team']['items'][1]['profileId']);
        self::assertArrayNotHasKey('team', $ack['published']['payload']['extensions'] ?? []);
        $published = $this->save($client, $boot, $ack['draft'], 'publish')['published']['payload'];
        $team = $published['extensions']['team'];
        self::assertSame('https://profiles.example/team-company/team', $team['url']);
        self::assertCount(3, $team['items']);
        self::assertSame(['id' => 'linked', 'name' => 'Cameron Morgan', 'position' => 'Founder', 'profileId' => 'per_team_person', 'url' => 'https://profiles.example/alex-public'], $team['items'][0]);
        self::assertSame(['id' => 'manual', 'name' => 'Manual Colleague', 'position' => 'Design'], $team['items'][1]);
        self::assertArrayNotHasKey('url', $team['items'][2]);
        foreach (['PRIVATE_EMPLOYEE_CANARY', 'STRING_PUBLIC_CANARY', 'FORGED_URL', 'evil.example'] as $secret) self::assertStringNotContainsString($secret, json_encode($published));
        $client->request('GET', '/team-company.json');
        self::assertResponseIsSuccessful();
        self::assertSame($team, json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['extensions']['team']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(2, $em->getRepository(ProfileMembership::class)->count([]), 'Listing a colleague does not create membership or account access.');
    }

    public function testTeamPhotosFollowThePersonsPublicationWithoutChangingTheOrganization(): void
    {
        [$client, $owner, $organization, $person] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $photo = 'data:image/png;base64,'.base64_encode(PhotoFixture::png());
        $public = $person->getPublishedData();
        $person->setPublishedData($public + ['photo' => $photo]);
        $other = $this->person($em, 'per_no_photo', 'no-photo', ['displayName' => 'No photo']);
        $other->setDraftData(array_replace($other->getDraftData(), ['photo' => $photo]));
        $em->flush();

        $draft = $organization->getDraftData();
        $draft['extensions']['team'] = ['enabled' => true, 'items' => [
            ['name' => 'Manual', 'public' => true, 'photo' => 'https://external.example/photo.png'],
            ['name' => 'Linked', 'position' => 'Designer', 'public' => true, 'profileId' => 'per_team_person'],
            ['name' => 'No public photo', 'public' => true, 'profileId' => 'per_no_photo'],
            ['name' => 'Private', 'public' => false, 'profileId' => 'per_team_person'],
        ]];
        $draft = $sanitizer->sanitizeDraft($organization, $draft);
        $snapshot = $sanitizer->publishFromDraft($organization, $draft);
        $organization->setDraftData($draft)->setPublishedData($snapshot);
        $em->flush();

        $url = '/id/per_team_person/embed/photo';
        $page = $client->request('GET', '/team-company/team');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $page->filter('.structured-public-entry'));
        self::assertCount(1, $page->filter('img.team-member-photo'));
        $image = $page->filter('.structured-public-entry')->eq(1)->filter('a.team-member-link img');
        self::assertSame($url, $image->attr('src'));
        self::assertSame('', $image->attr('alt'));
        self::assertSame('https://profiles.example/alex-public', $image->ancestors()->first()->attr('href'));
        self::assertStringNotContainsString($photo, $client->getResponse()->getContent());
        $client->request('GET', $url);
        self::assertSame(PhotoFixture::png(), $client->getResponse()->getContent());
        $client->request('GET', '/team-company.json');
        self::assertSame($snapshot['extensions']['team'], json_decode($client->getResponse()->getContent(), true)['extensions']['team']);

        $client->loginUser($owner);
        $client->request('GET', '/app/team?profile=org_team_company&source=published');
        self::assertSame(['per_team_person' => $url, 'per_no_photo' => null], $this->bootstrap($client)['teamPhotos']);
        $client->request('GET', '/app/team?profile=org_team_company&source=draft');
        self::assertResponseRedirects('/editor?profile=org_team_company&section=extensions&extension=team', 302);

        foreach ([$public, $public + ['photo' => 'https://external.example/photo.png'], null] as $replacement) {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $person = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_team_person']);
            $person->setPublishedData($replacement);
            $em->flush();
            $client->request('GET', '/team-company/team');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('img.team-member-photo');
            self::assertSelectorTextContains('.structured-public-list', 'Linked');
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testTeamPagesAndExistingHandleRedirectsStayConsistent(): void
    {
        [$client, $owner, $organization] = $this->fixture();
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $draft = $organization->getDraftData();
        $draft['extensions']['team'] = ['enabled' => true, 'items' => [['id' => 'one', 'name' => '<b>Manual</b>', 'position' => '<script>role</script>', 'public' => true]]];
        $organization->setDraftData($draft)->setPublishedData($sanitizer->publishFromDraft($organization, $draft));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->request('GET', '/team-company/team');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('&lt;b&gt;Manual&lt;/b&gt;', $client->getResponse()->getContent());
        self::assertStringNotContainsString('<script>role</script>', $client->getResponse()->getContent());
        $client->loginUser($owner);
        $client->request('GET', '/app/team?profile=org_team_company&source=published');
        self::assertResponseIsSuccessful();
        $boot = $this->bootstrap($client);
        self::assertSame('org_team_company', $boot['currentRef']);
        self::assertSame('published', $boot['source']);
        $client->request('GET', '/app/team?profile=personal');
        self::assertResponseStatusCodeSame(404);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $organization = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'org_team_company']);
        $organization->setHandle('team-renamed')->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        $client->request('GET', '/team-company/team?ref=mail');
        self::assertResponseRedirects('/team-renamed/team?ref=mail', 301);
        $client->request('GET', '/team-renamed.json');
        self::assertSame('https://profiles.example/team-renamed/team', json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['extensions']['team']['url']);
    }

    public function testTeamOrderingSurvivesSavingPublishingReloadingAndEveryPublicFormat(): void
    {
        [$client, $owner, $organization] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/editor?profile=org_team_company');
        $boot = $this->bootstrap($client);
        $draft = $organization->getDraftData();
        $draft['extensions']['team'] = ['enabled' => true, 'items' => [
            ['id' => 'linked', 'name' => 'Cameron Morgan', 'position' => 'Founder', 'public' => true, 'profileId' => 'per_team_person'],
            ['id' => 'private', 'name' => 'PRIVATE_ORDER_CANARY', 'position' => 'Private role', 'public' => false],
            ['id' => 'manual', 'name' => 'Manual Colleague', 'position' => 'Designer', 'public' => true],
        ]];
        $initial = $this->save($client, $boot, $draft, 'publish');
        self::assertSame(['linked', 'manual'], array_column($initial['published']['payload']['extensions']['team']['items'], 'id'));
        $rows = $initial['draft']['extensions']['team']['items'];
        $draft = $initial['draft'];
        $draft['extensions']['team']['items'] = [$rows[2], $rows[1], $rows[0]];
        $saved = $this->save($client, $boot, $draft, 'preserve');
        self::assertSame(['manual', 'private', 'linked'], array_column($saved['draft']['extensions']['team']['items'], 'id'));
        self::assertSame($initial['published'], $saved['published'], 'Saving a different order must leave the published snapshot intact.');
        $client->request('GET', '/team-company/team');
        self::assertResponseIsSuccessful();
        self::assertSame(['Cameron Morgan', 'Manual Colleague'], $client->getCrawler()->filter('.structured-public-entry h3')->each(static fn ($node): string => trim($node->text())));

        $published = $this->save($client, $boot, $saved['draft'], 'publish');
        $publicRows = $published['published']['payload']['extensions']['team']['items'];
        self::assertSame(['manual', 'linked'], array_column($publicRows, 'id'));
        self::assertSame('https://profiles.example/alex-public', $publicRows[1]['url']);
        $client->request('GET', '/team-company/team');
        self::assertResponseIsSuccessful();
        self::assertSame(['Manual Colleague', 'Cameron Morgan'], $client->getCrawler()->filter('.structured-public-entry h3')->each(static fn ($node): string => trim($node->text())));
        self::assertSame('https://profiles.example/alex-public', $client->getCrawler()->filter('.structured-public-entry')->eq(1)->filter('h3 a')->attr('href'));
        self::assertStringNotContainsString('PRIVATE_ORDER_CANARY', $client->getResponse()->getContent());

        foreach (['json', 'jsonld', 'md', 'vcf', 'jscontact.json'] as $format) {
            $client->request('GET', '/team-company.'.$format);
            self::assertResponseIsSuccessful();
            $body = $client->getResponse()->getContent();
            self::assertStringNotContainsString('PRIVATE_ORDER_CANARY', $body);
            if ($format === 'json') {
                self::assertSame(['manual', 'linked'], array_column(json_decode($body, true)['extensions']['team']['items'], 'id'));
            } elseif ($format === 'jsonld') {
                self::assertSame(['Manual Colleague', 'Cameron Morgan'], array_column(json_decode($body, true)['employee'], 'name'));
            } else {
                $text = $format === 'jscontact.json' ? json_decode($body, true)['notes']['team']['note'] : str_replace("\r\n ", '', $body);
                self::assertNotFalse(strpos($text, 'Manual Colleague'));
                self::assertNotFalse(strpos($text, 'Cameron Morgan'));
                self::assertLessThan(strpos($text, 'Cameron Morgan'), strpos($text, 'Manual Colleague'), $format.' must retain public member order.');
            }
        }

        $rows = $published['draft']['extensions']['team']['items'];
        $privateMove = $published['draft'];
        $privateMove['extensions']['team']['items'] = [$rows[1], $rows[0], $rows[2]];
        $privateSaved = $this->save($client, $boot, $privateMove, 'preserve');
        self::assertSame(['private', 'manual', 'linked'], array_column($privateSaved['draft']['extensions']['team']['items'], 'id'));
        self::assertSame($published['published'], $privateSaved['published']);
        $client->request('GET', '/editor?profile=org_team_company');
        self::assertResponseIsSuccessful();
        $reload = $this->bootstrap($client)['states']['org_team_company'];
        self::assertSame($privateSaved['draft'], $reload['draft']);
        self::assertSame($privateSaved['published'], $reload['published']);
        self::assertSame($privateSaved['generation'], $reload['generation']);
    }

    public function testEmptyPrivateOrPersonalTeamsStayOutOfPublicPayloadAndReferencesRevalidate(): void
    {
        [$client, $owner, $organization, $person] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $draft = $organization->getDraftData();
        foreach ([['enabled' => true, 'items' => []], ['enabled' => true, 'items' => [['name' => 'Private', 'public' => false]]], ['enabled' => 'true', 'items' => [['name' => 'Invalid', 'public' => true]]]] as $team) {
            $draft['extensions']['team'] = $team;
            self::assertArrayNotHasKey('team', $sanitizer->publishFromDraft($organization, $draft)['extensions'] ?? []);
        }
        $team = ['enabled' => true, 'items' => [['name' => 'Label', 'position' => '', 'profileId' => $person->getPublicId(), 'public' => true]]];
        $draft['extensions']['team'] = $team;
        $person->setHandle('person-renamed')->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        self::assertSame('https://profiles.example/person-renamed', $sanitizer->sanitizeDraft($organization, $draft)['extensions']['team']['items'][0]['profileUrl']);
        $person->setPublishedData(null);
        $em->flush();
        $result = $sanitizer->publishFromDraft($organization, $draft)['extensions']['team']['items'][0];
        self::assertSame('Label', $result['name']);
        self::assertArrayNotHasKey('profileId', $result);
        self::assertArrayNotHasKey('url', $result);
        $personalDraft = $person->getDraftData();
        $personalDraft['extensions']['team'] = $team;
        self::assertArrayNotHasKey('team', $sanitizer->sanitizeDraft($person, $personalDraft)['extensions']);
        self::assertArrayNotHasKey('team', $sanitizer->publishFromDraft($person, $personalDraft)['extensions'] ?? []);
        self::assertSame([], (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()));
    }

    public function testTeamRowsAreBoundedStrictAndUnicodeWhitespaceSafe(): void
    {
        [, , $organization] = $this->fixture();
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $draft = $organization->getDraftData();
        $items = array_fill(0, 51, ['id' => 'duplicate', 'name' => '  '.str_repeat('𠮷', 170), 'position' => str_repeat('ä', 170), 'public' => true]);
        $draft['extensions']['team'] = ['enabled' => true, 'items' => $items];
        $clean = $sanitizer->sanitizeDraft($organization, $draft)['extensions']['team'];
        self::assertCount(50, $clean['items']);
        self::assertCount(50, array_unique(array_column($clean['items'], 'id')));
        self::assertSame(160, mb_strlen($clean['items'][0]['name']));
        self::assertSame(160, mb_strlen($clean['items'][0]['position']));
        $draft['extensions']['team']['items'] = [['name' => "\u{FEFF}\u{00A0}", 'position' => 'blank', 'public' => true], ['name' => ['array'], 'position' => 42, 'public' => true], ['name' => "\u{FEFF}Valid\u{00A0}", 'position' => " Lead\r\nDesigner ", 'public' => true]];
        $public = $sanitizer->publishFromDraft($organization, $draft)['extensions']['team']['items'];
        self::assertCount(1, $public);
        self::assertSame('Valid', $public[0]['name']);
        self::assertSame('Lead Designer', $public[0]['position']);
        $draft['extensions']['team']['items'] = [['name' => 'Private', 'public' => null], ['name' => 'Visible', 'public' => true, 'id' => '__proto__']];
        $public = $sanitizer->publishFromDraft($organization, $draft)['extensions']['team']['items'];
        self::assertSame([['id' => 'team-2', 'name' => 'Visible', 'position' => '']], $public);
        $published = $sanitizer->sanitizePublished($organization, ['name' => 'Company', 'extensions' => ['team' => ['enabled' => true, 'items' => [['name' => 'Private', 'public' => null]]]]]);
        self::assertArrayNotHasKey('team', $published['extensions'] ?? []);
    }

    /** @return array{KernelBrowser,User,Profile,Profile} */
    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $factory = self::getContainer()->get(ProfileDraftFactory::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $owner = (new User())->setEmail('PRIVATE_ACCOUNT_CANARY@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $person = $this->person($em, 'per_team_person', 'alex-public', ['firstName' => 'Cameron', 'lastName' => 'Morgan', 'displayName' => 'STALE_ALIAS_CANARY', 'bio' => 'PUBLIC_BIO_CANARY']);
        $organization = new Profile('org_team_company', ProfileType::Organization, 'team-company');
        $draft = $factory->create(ProfileType::Organization, 'team-company', 'Company Only');
        $organization->setDraftData($draft)->setPublishedData($sanitizer->publishFromDraft($organization, $draft));
        $em->persist($owner);
        $em->persist($organization);
        $em->persist(new ProfileMembership($owner, $person, MembershipRole::Owner));
        $em->persist(new ProfileMembership($owner, $organization, MembershipRole::Owner));
        $em->flush();
        return [$client, $owner, $organization, $person];
    }

    private function person(EntityManagerInterface $em, string $id, string $handle, ?array $published): Profile
    {
        $profile = new Profile($id, ProfileType::Person, $handle);
        $draft = (new ProfileDraftFactory())->create(ProfileType::Person, $handle, 'PRIVATE_DRAFT_CANARY');
        $profile->setDraftData($draft)->setPublishedData($published === null ? null : $published + ['id' => $id, 'handle' => $handle, 'profileType' => 'person', 'url' => 'https://profiles.example/'.$handle]);
        $em->persist($profile);
        return $profile;
    }

    private function search(KernelBrowser $client, string $query): array
    {
        $client->request('GET', '/api/profiles/org_team_company/team/search?q='.rawurlencode($query));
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
