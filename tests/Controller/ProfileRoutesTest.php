<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Repository\ProfileRepository;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProfileRoutesTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The isolated HTTP regression requires pdo_sqlite.');
        }
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-routes-');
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

    public function testWorkspaceSwitchingRenamePrivacyAndPermanentPublicRoutes(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $factory = self::getContainer()->get(ProfileDraftFactory::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);

        $owner = (new User())->setEmail('route-owner@example.org')->setPassword('unused-test-password-hash')->setVerified(true);
        $person = new Profile('per_http_person', ProfileType::Person, 'old-handle');
        $draft = $factory->create(ProfileType::Person, 'old-handle', 'Public Name');
        $draft['extensions']['career']['enabled'] = true;
        $draft['extensions']['projects']['enabled'] = true;
        $draft['legalNotice'] = ['enabled' => true, 'text' => 'Published legal notice'];
        $person->setDraftData($draft)->setPublishedData($sanitizer->publishFromDraft($person, $draft));
        $organization = new Profile('org_http_company', ProfileType::Organization, 'demo-organization');
        $organizationDraft = $factory->create(ProfileType::Organization, 'demo-organization', 'Demo Organization');
        $organization->setDraftData($organizationDraft)->setPublishedData($sanitizer->publishFromDraft($organization, $organizationDraft));
        $em->persist($owner);
        $em->persist($person);
        $em->persist($organization);
        $em->persist(new ProfileMembership($owner, $person, MembershipRole::Owner));
        $em->persist(new ProfileMembership($owner, $organization, MembershipRole::Owner));
        $em->flush();
        $client->loginUser($owner);

        $client->request('GET', '/editor?profile=org_http_company');
        self::assertResponseIsSuccessful();
        $organizationBoot = $this->bootstrap($client);
        self::assertSame('org_http_company', $organizationBoot['currentRef']);
        self::assertSame('organization', $organizationBoot['current']['type']);
        self::assertSame('/api/profiles/org_http_company/state', $organizationBoot['api']['sync']);
        self::assertStringContainsString('/demo-organization', $client->getCrawler()->filter('.view-card-button')->attr('href'));
        self::assertStringContainsString('_blank', $client->getCrawler()->filter('.view-card-button')->attr('target'));
        self::assertStringContainsString('noopener', $client->getCrawler()->filter('.view-card-button')->attr('rel'));

        $client->request('GET', '/editor?profile=personal');
        self::assertResponseIsSuccessful();
        $boot = $this->bootstrap($client);
        self::assertSame('personal', $boot['currentRef']);
        self::assertSame('person', $boot['current']['type']);
        self::assertSame('/api/profiles/per_http_person/state', $boot['api']['sync']);
        self::assertStringContainsString('/old-handle', $client->getCrawler()->filter('.view-card-button')->attr('href'));
        self::assertStringContainsString('_blank', $client->getCrawler()->filter('.view-card-button')->attr('target'));

        // A handle change is saved alongside pending name edits. Only the
        // address metadata may change publicly until an explicit publication.
        $draft['handle'] = 'new-handle';
        $draft['firstName'] = 'Private';
        $draft['lastName'] = 'Draft';
        $this->saveState($client, $boot, $draft, 'preserve');
        self::assertResponseIsSuccessful();
        self::assertSame('new-handle', json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['handle']);

        $client->request('GET', '/new-handle.json');
        self::assertResponseIsSuccessful();
        $published = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Public Name', $published['displayName']);
        self::assertSame('per_http_person', $published['id']);
        self::assertSame('new-handle', $published['handle']);
        self::assertSame('https://profiles.example/new-handle', $published['url']);
        self::assertSame('https://profiles.example/new-handle/career', $published['extensions']['career']['url']);
        self::assertSame('https://profiles.example/new-handle/projects', $published['extensions']['projects']['url']);
        self::assertSame('https://profiles.example/new-handle/imprint', $published['legalNotice']['url']);
        self::assertStringNotContainsString('Private Draft', $client->getResponse()->getContent());

        foreach (['', '/career', '/projects', '/imprint', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/old-handle'.$suffix.'?ref=shared');
            self::assertResponseRedirects('/new-handle'.$suffix.'?ref=shared', 301);
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        }
        $client->request('GET', '/new-handle');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1.card-name', 'Public Name');
        $client->request('GET', '/old-handle/wallet');
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($client->getResponse()->headers->has('Location'));

        self::assertFalse(self::getContainer()->get(ProfileRepository::class)->isHandleAvailable('old-handle'));
        $client->jsonRequest('POST', $boot['api']['organizationCreate'], ['name' => 'Cannot take old address', 'handle' => 'old-handle'], [
            'HTTP_X_CSRF_TOKEN' => $boot['csrf']['organizationCreate'],
        ]);
        self::assertResponseStatusCodeSame(409);

        $client->request('GET', '/editor');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/new-handle', $client->getCrawler()->filter('.view-card-button')->attr('href'));
        $boot = $this->bootstrap($client);
        self::assertSame('Private', $boot['states']['personal']['draft']['firstName']);
        self::assertSame('Public Name', $boot['states']['personal']['published']['payload']['displayName']);
        $draft['handle'] = 'latest-handle';
        $this->saveState($client, $boot, $draft, 'preserve');
        self::assertResponseIsSuccessful();
        foreach (['old-handle', 'new-handle'] as $old) {
            $client->request('GET', '/'.$old);
            self::assertResponseRedirects('/latest-handle', 301);
        }

        $this->saveState($client, $boot, $draft, 'unpublish');
        self::assertResponseIsSuccessful();
        foreach (['/old-handle', '/new-handle', '/latest-handle', '/old-handle.json', '/old-handle/career'] as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
            self::assertFalse($client->getResponse()->headers->has('Location'));
        }
        self::assertFalse(self::getContainer()->get(ProfileRepository::class)->isHandleAvailable('old-handle'));
    }

    public function testThemeOnlyUpdatesOnPublicationAndStaysOutOfPublicFormats(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $factory = self::getContainer()->get(ProfileDraftFactory::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $owner = (new User())->setEmail('theme-owner@example.org')->setPassword('unused-test-password-hash')->setVerified(true);
        $person = new Profile('per_theme_person', ProfileType::Person, 'theme-person');
        $draft = $factory->create(ProfileType::Person, 'theme-person', 'Nora Winter');
        $draft['extensions']['career']['enabled'] = true;
        $draft['legalNotice'] = ['enabled' => true, 'text' => 'Example legal notice'];
        $person->setDraftData($draft)->setPublishedData($sanitizer->publishFromDraft($person, $draft));
        $organization = new Profile('org_theme_company', ProfileType::Organization, 'theme-company');
        $orgDraft = $factory->create(ProfileType::Organization, 'theme-company', 'Demo Studio');
        $organization->setDraftData($orgDraft)->setPublishedData($sanitizer->publishFromDraft($organization, $orgDraft));
        $em->persist($owner);
        foreach ([$person, $organization] as $profile) {
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        }
        $em->flush();
        $client->loginUser($owner);
        $client->request('GET', '/editor');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $client->getCrawler()->filter('input[name="profile-theme"]'));
        $client->request('GET', '/editor?section=appearance');
        self::assertResponseRedirects('/profile-id?section=appearance&profile=per_theme_person');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#identity-tab-appearance[aria-selected="true"]');
        self::assertSelectorExists('#identity-panel-appearance:not([hidden]) #preview-card');
        self::assertSelectorExists('#savebar:not([hidden])');
        self::assertCount(8, $client->getCrawler()->filter('#appearance-form input[name="profile-theme"]'));
        $boot = $this->bootstrap($client);
        $draft['theme'] = '1337';
        $this->saveState($client, $boot, $draft, 'preserve');
        self::assertResponseIsSuccessful();
        $saved = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1337', $saved['draft']['theme']);
        self::assertSame('original', $saved['published']['theme']);
        $client->request('GET', '/theme-person');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $client->getCrawler()->filter('[data-profile-theme="original"]'));
        $this->saveState($client, $boot, $draft, 'publish');
        self::assertResponseIsSuccessful();
        foreach (['/theme-person', '/theme-person/career', '/theme-person/imprint'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $client->getCrawler()->filter('[data-profile-theme="1337"]'));
        }
        foreach (['/theme-person.json', '/id/per_theme_person.json', '/theme-person.jsonld', '/theme-person.vcf', '/theme-person.md', '/theme-person.jscontact.json'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('_profileTheme', $client->getResponse()->getContent());
            self::assertStringNotContainsString('"theme":', $client->getResponse()->getContent());
        }
        $client->request('GET', '/theme-company');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $client->getCrawler()->filter('[data-profile-theme="original"]'));
        $client->request('GET', '/profile-id?section=appearance&profile=org_theme_company');
        self::assertResponseIsSuccessful();
        $orgBoot = $this->bootstrap($client);
        $this->saveState($client, $orgBoot, [...$orgDraft, 'theme' => 'ocean'], 'publish');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/theme-company');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $client->getCrawler()->filter('[data-profile-theme="ocean"]'));
        $client->request('GET', '/theme-person');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $client->getCrawler()->filter('[data-profile-theme="1337"]'));
    }

    private function saveState(KernelBrowser $client, array $boot, array $draft, string $action): void
    {
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => $action], [
            'HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState'],
        ]);
    }

    private function bootstrap(KernelBrowser $client): array
    {
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        // Twig's JS escaping uses \xHH for some ASCII characters. Convert only
        // those escapes to JSON Unicode escapes; no JavaScript is evaluated.
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        $json = json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR);
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
