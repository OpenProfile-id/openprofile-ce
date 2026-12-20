<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\HandlePolicy;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PageRoutesTest extends WebTestCase
{
    private const WORKSPACE_ROUTES = [
        '/editor' => 'app_editor',
        '/formats' => 'app_formats',
        '/verification' => 'app_verification',
        '/profile-id' => 'app_profile_id',
        '/settings' => 'app_profile_settings',
        '/account' => 'app_account',
        '/organization-new' => 'app_organization_new',
        '/profile-new' => 'app_personal_profile_new',
        '/card' => 'app_card_preview',
        '/career' => 'app_career_preview',
        '/wallet' => 'app_wallet_preview',
        '/projects' => 'app_projects_preview',
        '/publications' => 'app_publications_preview',
        '/imprint' => 'app_profile_imprint_preview',
    ];

    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The isolated HTTP regression requires pdo_sqlite.');
        }
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-pages-');
        if ($path === false) throw new \RuntimeException('Could not create the isolated test database.');
        $this->databasePath = $path;
        $this->setInstanceOption('DATABASE_URL', 'sqlite:///'.$path);
        $this->setInstanceOption('APP_BASE_URL', 'https://profiles.example');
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

    private function setInstanceOption(string $name, string $value): void
    {
        $this->previousEnvironment[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv($name.'='.$value);
    }

    private function siteClient(array $options = []): KernelBrowser
    {
        $client = self::createClient($options, ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        return $client;
    }

    public function testClosedRegistrationBlocksBothThePageAndDirectSignups(): void
    {
        $this->setInstanceOption('OPENPROFILE_REGISTRATION_ENABLED', '0');
        $client = $this->siteClient();
        $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/register"]');
        foreach (['GET', 'POST'] as $method) {
            $client->request($method, '/register');
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->count([]));
    }

    public function testInstancePolicyAndSourceLinksUseOperatorSettings(): void
    {
        $this->setInstanceOption('OPENPROFILE_IMPRINT_URL', 'https://legal.example/imprint');
        $this->setInstanceOption('OPENPROFILE_TERMS_URL', 'https://legal.example/terms');
        $this->setInstanceOption('OPENPROFILE_PRIVACY_URL', 'https://legal.example/privacy');
        $this->setInstanceOption('OPENPROFILE_SOURCE_URL', 'https://code.example/project');
        $client = $this->siteClient();
        $client->request('GET', '/register');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#registration-terms a[href="https://legal.example/terms"]');
        self::assertSelectorExists('#registration-terms a[href="https://legal.example/privacy"]');
        self::assertSelectorExists('button[aria-describedby="registration-terms"]');
        self::assertSelectorExists('footer a[href="https://legal.example/imprint"]');
        self::assertSelectorExists('footer a[href="https://code.example/project"]');
    }

    public function testRegistrationWithoutOperatorPoliciesHasNoDanglingLinks(): void
    {
        $client = $this->siteClient();
        foreach (['/register', '/login', '/forgot-password'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            $this->assertNoAnalytics($client);
            self::assertSelectorNotExists('a[href^="/site/"], #registration-terms, [aria-describedby="registration-terms"]');
        }
    }

    private function assertNoAnalytics(KernelBrowser $client): void
    {
        $response = $client->getResponse();
        self::assertStringNotContainsString('plausible.io', $response->headers->get('Content-Security-Policy'));
        self::assertStringNotContainsString('plausible.io', $response->getContent());
        self::assertStringNotContainsString('data-openprofile-analytics', $response->getContent());
    }

    public function testReportsIncludeOnlyTheCanonicalProfilePageAndNeverSendAnEmailOnLoad(): void
    {
        $client = $this->siteClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = new Profile('org_report', ProfileType::Organization, 'example-studio');
        $profile->setPublishedData([
            'displayName' => 'Studio', 'profileType' => 'organization',
            'extensions' => ['team' => ['enabled' => true, 'items' => [['name' => 'Pat', 'public' => true]]]],
            'legalNotice' => ['text' => 'Example notice'],
        ]);
        $em->persist($profile);
        $em->flush();
        foreach (['/example-studio', '/example-studio/team', '/example-studio/imprint'] as $page) {
            $crawler = $client->request('GET', $page.'?ref=personal-token');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('footer a[href="/site/terms"]');
            $link = $crawler->selectLink('Report profile')->link()->getUri();
            self::assertSame('mailto:support@example.org?subject='.rawurlencode('Report profile https://profiles.example'.$page), $link);
            self::assertStringNotContainsString('personal-token', $link);
            self::assertEmailCount(0);
        }
    }

    public function testMissingPagesUseTheCommunityErrorPage(): void
    {
        $client = $this->siteClient(['debug' => false]);
        foreach (['/missing-person', '/unknown/page/path'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
            $this->assertNoAnalytics($client);
            self::assertSelectorTextSame('main h1', 'Page not found.');
            self::assertSelectorExists('main a[href="/"]');
        }
    }

    public function testSitemapOnlyUsesOptedInPublishedSnapshotsAndCurrentAddresses(): void
    {
        $client = $this->siteClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $person = new Profile('per_sitemap', ProfileType::Person, 'former-name');
        $person->setPublishedData(['extensions' => [
            'career' => ['enabled' => true], 'projects' => ['enabled' => false], 'team' => ['enabled' => true],
        ]]);
        $person->setDraftData(['extensions' => ['projects' => ['enabled' => true]]]);
        self::assertTrue($person->isSitemapOptIn());
        $person->setHandle('current-name');
        $organization = new Profile('org_sitemap', ProfileType::Organization, 'example-studio');
        $organization->setPublishedData([
            'url' => 'https://other.invalid/private',
            'extensions' => ['team' => ['enabled' => true], 'services' => ['enabled' => true]],
            'legalNotice' => ['text' => 'Never in XML'],
        ]);
        self::assertTrue($organization->isSitemapOptIn());
        $unlisted = (new Profile('per_unlisted', ProfileType::Person, 'unlisted'))->setPublishedData([]);
        $unlisted->setSitemapOptIn(false);
        $draft = new Profile('per_private', ProfileType::Person, 'unpublished');
        $deleted = (new Profile('per_deleted', ProfileType::Person, 'deleted'))->setPublishedData([]);
        $deleted->softDelete();
        foreach ([$person, $organization, $unlisted, $draft, $deleted] as $profile) $em->persist($profile);
        $em->flush();
        $em->getConnection()->executeStatement("UPDATE profile SET published_at = '2026-01-02 12:00:00' WHERE handle = 'current-name'");

        $client->request('GET', 'https://other.invalid/robots.txt');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Sitemap: https://profiles.example/sitemap.xml', $client->getResponse()->getContent());
        self::assertStringContainsString('Disallow: /admin/', $client->getResponse()->getContent());
        $client->request('GET', 'https://other.invalid/sitemap.xml');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/xml; charset=UTF-8');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $xml = new \DOMDocument();
        self::assertTrue($xml->loadXML($client->getResponse()->getContent()));
        self::assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $xml->documentElement->namespaceURI);
        $paths = ['/current-name', '/current-name/career', '/example-studio', '/example-studio/services', '/example-studio/team', '/example-studio/imprint'];
        $locations = array_map(fn ($node) => $node->textContent, iterator_to_array($xml->getElementsByTagName('loc')));
        self::assertSame(array_map(fn ($path) => 'https://profiles.example'.$path, $paths), $locations);
        self::assertCount(6, $xml->getElementsByTagName('lastmod'));
        self::assertStringStartsWith('2026-01-02T12:00:00', $xml->getElementsByTagName('lastmod')->item(0)->textContent);
        self::assertStringNotContainsString('Never in XML', $client->getResponse()->getContent());

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(Profile::class, $person->getId())->setPublishedData(null);
        $em->find(Profile::class, $organization->getId())->softDelete();
        $em->flush();
        $client->request('GET', '/sitemap.xml');
        self::assertSame(0, substr_count($client->getResponse()->getContent(), '<loc>'));
    }

    public function testProfileSitemapPreferenceIsPrivateAndIndependentOfPublication(): void
    {
        $client = $this->siteClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = (new User())->setEmail('owner@example.org')->setPassword('unused')->setVerified(true);
        $profile = new Profile('per_preference', ProfileType::Person, 'sample-person');
        $draft = self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person, 'sample-person', 'Example');
        $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
        $em->persist($owner);
        $em->persist($profile);
        $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        $em->persist(new Profile('org_someone_else', ProfileType::Organization, 'someone-else'));
        $em->flush();
        $em->getConnection()->executeStatement("UPDATE profile SET updated_at = '2026-01-01 01:00:00'");
        $client->loginUser($owner);
        $url = '/profile-id?section=manage-profile&profile=per_preference';
        $form = $client->request('GET', $url)->selectButton('Save preference')->form();
        self::assertSelectorExists('#sitemap-opt-in[checked]');
        $form['sitemap_opt_in']->untick();
        $client->request('POST', '/app/profile-id/sitemap?profile=org_someone_else', $form->getPhpValues());
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/app/profile-id/sitemap?profile=per_preference', []);
        self::assertResponseStatusCodeSame(403);
        $client->submit($form);
        self::assertResponseRedirects($url.'#search-visibility', 303);
        $client->followRedirect();
        self::assertSelectorNotExists('#sitemap-opt-in[checked]');
        self::assertSelectorTextContains('#search-visibility [role="status"]', 'saved');
        $fresh = self::getContainer()->get(EntityManagerInterface::class)->find(Profile::class, $profile->getId());
        self::assertSame($profile->getPublishedData(), $fresh->getPublishedData());
        self::assertSame('2026-01-01 01:00:00', $fresh->getUpdatedAt()->format('Y-m-d H:i:s'));
        $client->request('GET', '/sitemap.xml');
        self::assertStringNotContainsString('/sample-person', $client->getResponse()->getContent());
        $client->request('GET', '/sample-person');
        self::assertResponseIsSuccessful();
        $form = $client->request('GET', $url)->selectButton('Save preference')->form();
        $form['sitemap_opt_in']->tick();
        $client->submit($form);
        self::assertResponseRedirects($url.'#search-visibility', 303);
        $client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/sample-person</loc>', $client->getResponse()->getContent());
    }

    public function testLargeSitemapHasAnIndexAndBoundedPages(): void
    {
        $client = $this->siteClient();
        $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $db->executeStatement(<<<'SQL'
            WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<5001)
            INSERT INTO profile (public_id, type, handle, draft_data, published_data, sitemap_opt_in, created_at, updated_at)
            SELECT 'per_'||n, 'person', 'member-'||n, '{}', '{}', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP FROM seq
            SQL);
        $client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('<sitemapindex ', $client->getResponse()->getContent());
        self::assertStringContainsString('https://profiles.example/sitemap-2.xml', $client->getResponse()->getContent());
        $client->request('GET', '/sitemap-1.xml');
        self::assertSame(5000, substr_count($client->getResponse()->getContent(), '<loc>'));
        self::assertStringContainsString('/member-5000</loc>', $client->getResponse()->getContent());
        $client->request('GET', '/sitemap-2.xml');
        self::assertSame(1, substr_count($client->getResponse()->getContent(), '<loc>'));
        self::assertStringContainsString('/member-5001</loc>', $client->getResponse()->getContent());
        $client->request('GET', '/sitemap-3.xml');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOldPageLinksRedirectPermanentlyWithoutLosingQueryParameters(): void
    {
        $client = $this->siteClient();
        $legacy = ['/index.html' => '/', '/register.html' => '/register'];
        foreach (array_keys(self::WORKSPACE_ROUTES) as $path) $legacy[$path.'.html'] = $path;
        $query = '?profile=org_example&source=published&section=contact&tag=a&tag=b&page=account&next=https%3A%2F%2Fother.example';

        foreach ($legacy as $old => $canonical) {
            $client->request('GET', $old.$query);
            self::assertResponseRedirects($canonical.$query, 301);
        }
        $client->request('HEAD', '/card.html?source=published');
        self::assertResponseRedirects('/card?source=published', 301);
        self::assertSame('', $client->getResponse()->getContent());

        $client->request('GET', '/editor.html?profile=org_example');
        self::assertResponseRedirects('/editor?profile=org_example', 301);
        $client->followRedirect();
        self::assertResponseRedirects('https://profiles.example/login', 302);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testOlderFormSubmissionsUseMethodPreservingPermanentRedirects(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        foreach (['register', 'account', 'profile-new', 'organization-new'] as $page) {
            $client->request('POST', '/'.$page.'.html?profile=org_example', ['action' => 'password', '_token' => 'expired-test-token']);
            self::assertResponseRedirects('/'.$page.'?profile=org_example', 308);
        }
        // Read-only legacy pages do not become form endpoints.
        $client->request('POST', '/editor.html');
        self::assertResponseStatusCodeSame(405);
    }

    public function testCanonicalWorkspaceNamesRemainReservedAndRequireAuthentication(): void
    {
        $client = $this->siteClient();
        $urls = self::getContainer()->get(UrlGeneratorInterface::class);
        $handles = self::getContainer()->get(HandlePolicy::class);
        foreach (self::WORKSPACE_ROUTES as $path => $route) {
            self::assertSame($path, $urls->generate($route));
            self::assertFalse($handles->isValid(substr($path, 1)));
            $client->request('GET', $path);
            self::assertResponseRedirects('https://profiles.example/login', 302);
        }
        foreach (['/account/password', '/account/passkeys', '/account/two-factor', '/account/two-factor/manage'] as $path) {
            $client->request('GET', $path);
            self::assertResponseRedirects('https://profiles.example/login', 302);
        }
        $client->request('GET', '/app/services');
        self::assertResponseRedirects('https://profiles.example/login', 302);
        self::assertTrue($handles->isValid('services'));
        $client->request('GET', '/app');
        self::assertResponseRedirects('https://profiles.example/login', 302);
        foreach (['/login', '/register'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
        }
    }

    public function testSignedInCanonicalPagesAndPublicProfileNamespacesRemainDistinct(): void
    {
        $client = $this->siteClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = (new User())->setEmail('page-owner@example.org')->setPassword('unused-test-password-hash')->setVerified(true);
        $profile = new Profile('per_page_owner', ProfileType::Person, 'apple-person');
        $draft = self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person, 'apple-person', 'Public Person');
        $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
        $em->persist($owner);
        $em->persist($profile);
        $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        $em->flush();

        // /app is protected, but that prefix does not reserve every /apple… handle.
        $client->request('GET', '/apple-person');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1.card-name', 'Public Person');
        $this->assertNoAnalytics($client);
        foreach (['json', 'jsonld', 'md', 'vcf', 'jscontact.json'] as $format) {
            $client->request('GET', '/apple-person.'.$format);
            self::assertResponseIsSuccessful();
            $this->assertNoAnalytics($client);
        }

        $client->request('GET', '/apple-person/services');
        self::assertResponseStatusCodeSame(404);
        $client->loginUser($owner);
        foreach (['/card', '/career', '/wallet', '/projects', '/publications', '/app/services', '/imprint'] as $path) {
            $client->request('GET', $path.'?source=draft&section=other&next=https%3A%2F%2Fother.example');
            $destination = match ($path) {
                '/card' => '/editor?profile=per_page_owner',
                '/imprint' => '/profile-id?profile=per_page_owner&section=legal-notice',
                default => '/editor?profile=per_page_owner&section=extensions&extension='.basename($path),
            };
            self::assertResponseRedirects($destination, 302);
        }
        $client->request('GET', '/projects?profile=org_someone_else&source=draft');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/app/services?source=published');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-extension-kind="services"]');
        $this->assertNoAnalytics($client);
        foreach (array_keys(self::WORKSPACE_ROUTES) as $path) {
            $client->request('GET', $path);
            $this->assertNoAnalytics($client);
            self::assertSelectorNotExists('a[href*="source=draft"]');
            if ($path === '/profile-new') self::assertResponseRedirects('/editor', 302);
            elseif ($path === '/settings') self::assertResponseRedirects('/profile-id?section=legal-notice', 302);
            else self::assertResponseIsSuccessful();
            if ($path === '/organization-new') {
                self::assertSelectorExists('#organization_name[placeholder="Acme Inc"]');
                self::assertSelectorExists('#organization_handle[placeholder="acme"]');
            }
        }
        $client->request('GET', '/account?profile=org_example');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.account-profile-trigger .account-context-icon svg');
        self::assertSelectorExists('.profile-switcher-account.active[aria-current="page"]');
        self::assertSelectorNotExists('.profile-switcher-personal.active, #sidebar [data-nav], #sidebar-avatar');
        self::assertSelectorExists('.profile-switcher-personal[href="/editor"]');
        self::assertSelectorTextContains('.account-profile-trigger strong', 'Account settings');
        $client->request('GET', '/app');
        self::assertResponseRedirects('/editor', 302);
        foreach (['address', 'appearance', 'portability', 'legal-notice', 'manage-profile'] as $section) {
            $client->request('GET', '/profile-id?section='.$section);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('#identity-tab-'.$section.'[aria-selected="true"]');
            self::assertSelectorExists('#identity-panel-'.$section.':not([hidden])');
            self::assertSelectorNotExists('[data-nav="settings"]');
            self::assertCount(5, $client->getCrawler()->filter('.nav-links .nav-item'));
        }
        foreach (['profile' => 'legal-notice', 'portability' => 'portability', 'delete' => 'manage-profile'] as $old => $new) {
            $client->request('GET', '/settings?section='.$old.'&profile=personal');
            self::assertResponseRedirects('/profile-id?section='.$new.'&profile=personal', 302);
            $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('#identity-tab-'.$new.'[aria-selected="true"]');
        }
        // Preserve the organization selector, but never render private data before resolution.
        $client->request('GET', '/settings?section=delete&profile=org_example');
        self::assertResponseRedirects('/profile-id?section=manage-profile&profile=org_example', 302);
    }

    public function testCommunityEntryPointAndHostedPages(): void
    {
        $client = $this->siteClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail('public-header@example.org')->setPassword('unused-test-password-hash')->setVerified(true);
        $em->persist($user);
        $em->flush();

        $client->request('GET', '/');
        self::assertResponseRedirects('/login');
        $client->followRedirect();
        self::assertSelectorExists('a[href="/register"]');
        self::assertSelectorTextSame('footer a[href="https://github.com/OpenProfile-id/openprofile-ce"]', 'Source code');
        self::assertStringNotContainsString('plausible.io', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('plausible.io', (string) $client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        foreach (['about', 'privacy', 'imprint', 'terms', 'developers', 'integrations'] as $page) {
            $client->request('GET', '/site/'.$page);
            self::assertResponseStatusCodeSame(404);
        }
        $client->loginUser($user);
        $client->request('GET', '/');
        self::assertResponseRedirects('/app');
    }

    public function testAccountSettingsRemainAvailableWithoutAProfile(): void
    {
        $client = $this->siteClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail('account-only@example.org')->setPassword('unused-test-password-hash')->setVerified(true);
        $em->persist($user);
        $em->flush();
        $client->loginUser($user);
        $sections = [
            '/account' => 'email',
            '/account/password' => 'password',
            '/account/passkeys' => 'passkeys',
            '/account/two-factor' => 'mfa',
        ];
        foreach ($sections as $path => $panel) {
            $page = $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            $this->assertNoAnalytics($client);
            self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control', ''));
            self::assertSelectorExists('.profile-switcher-account.active');
            self::assertSelectorExists('.profile-switcher-create[href="/profile-new"]');
            self::assertSelectorNotExists('.profile-switcher-personal, #sidebar [data-nav]');
            self::assertSelectorTextContains('#account-title', 'Account settings.');
            $links = $page->filter('#sidebar nav a');
            self::assertSame(array_keys($sections), $links->extract(['href']));
            self::assertSame(['Sign-in email', 'Password', 'Passkey', 'Two-factor authentication'], $links->extract(['aria-label']));
            self::assertSame([$path], $page->filter('#sidebar nav a.active[aria-current="page"]')->extract(['href']));
            self::assertSelectorCount(1, '.settings-panel');
            self::assertSelectorExists('.settings-panel #settings-'.$panel.'-title');
            self::assertSelectorCount($panel === 'passkeys' ? 1 : 0, 'script[src*="passkeys.js"]');
            self::assertSelectorCount(1, 'form[action="/logout"]');
            self::assertSelectorTextSame('#sidebar nav ~ form[method="post"][action="/logout"] button', 'Sign out');
            self::assertSelectorExists('#sidebar form[action="/logout"] input[name="_csrf_token"][value]');
        }
        $client->submit($page->filter('#sidebar form[action="/logout"]')->form());
        self::assertResponseRedirects();
        $client->request('GET', '/account/password');
        self::assertResponseRedirects('https://profiles.example/login', 302);
    }

}
