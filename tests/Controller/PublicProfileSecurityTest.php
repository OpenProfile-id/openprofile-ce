<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PublicProfileSecurityTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The isolated security regression requires pdo_sqlite.');
        }
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-public-security-');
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

    public function testDescriptionUsesPlainPublishedTextAndEscapesTheAttributeOnce(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $profile = new Profile('per_description', ProfileType::Person, 'alex');
        $bio = "Hi, I'm Alex.\n\nI've built \"A & B\" in Köln. <3 🚀";
        $profile->setPublishedData(['displayName' => 'Alex', 'bio' => $bio]);
        $em->persist($profile);
        $prefix = str_repeat("Köln & Zürich ", 15)."O'Brien";
        $long = new Profile('per_description_long', ProfileType::Person, 'long-bio');
        $long->setPublishedData(['displayName' => 'Alex', 'bio' => $prefix.' additional words']);
        $em->persist($long);
        $em->flush();

        $client->request('GET', '/alex');
        self::assertResponseIsSuccessful();
        $description = $client->getCrawler()->filter('meta[name="description"]');
        self::assertCount(1, $description);
        self::assertSame(str_replace("\n\n", ' ', $bio), $description->attr('content'));
        foreach (['meta[property="og:description"]', 'meta[name="twitter:description"]'] as $selector) {
            self::assertSame($description->attr('content'), $client->getCrawler()->filter($selector)->attr('content'));
        }
        self::assertStringContainsString(
            'content="Hi, I\'m Alex. I\'ve built &quot;A &amp; B&quot; in Köln. &lt;3 🚀"',
            $client->getResponse()->getContent(),
        );
        self::assertSame($bio, $client->getCrawler()->filter('.card-bio')->text('', false));

        $client->request('GET', '/long-bio');
        self::assertResponseIsSuccessful();
        self::assertSame($prefix.'…', $client->getCrawler()->filter('meta[name="description"]')->attr('content'));
        self::assertSame($prefix.' additional words', $client->getCrawler()->filter('.card-bio')->text('', false));
    }

    public function testProfileFallbackAndTabDescriptionsKeepNamesInsideTheContentAttribute(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $name = 'O\'Brien & Co. "Design" data-test="value';
        $org = new Profile('org_description', ProfileType::Organization, 'example-studio');
        $person = new Profile('per_description', ProfileType::Person, 'example-person');
        $org->setPublishedData([
            'profileType' => 'organization', 'displayName' => $name.'.',
            'legalNotice' => ['text' => 'Example legal notice.'],
            'tagline' => 'Architecture & "Design"',
            'industry' => ['name' => 'Architecture'],
            'extensions' => array_fill_keys(['team', 'projects', 'publications', 'services', 'wallet'], ['enabled' => true]),
        ]);
        $person->setPublishedData([
            'displayName' => $name, 'jobTitle' => 'Designer', 'organization' => 'Example Studio',
            'extensions' => ['career' => ['enabled' => true]],
        ]);
        $em->persist($org);
        $em->persist($person);
        $em->flush();

        $images = [];
        foreach ([
            '/example-studio' => "Public OpenProfile for $name.",
            '/example-studio/imprint' => "Legal notice for $name.",
            '/example-studio/team' => "Meet the team at $name.",
            '/example-studio/projects' => "Selected projects by $name.",
            '/example-studio/publications' => "Publications by $name.",
            '/example-studio/services' => "Services offered by $name.",
            '/example-studio/wallet' => "Public payment and receiving details for $name.",
            '/example-person/career' => "Public Career for $name.",
        ] as $path => $expected) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorCount(0, 'meta[data-test]');
            self::assertSame($expected, $client->getCrawler()->filter('meta[name="description"]')->attr('content'), $path);
            $crawler = $client->getCrawler();
            $meta = static fn (string $key) => $crawler->filter('meta['.(str_starts_with($key, 'og:') ? 'property' : 'name').'="'.$key.'"]')->attr('content');
            self::assertSame('https://profiles.example'.$path, $meta('og:url'));
            self::assertSame($crawler->filter('title')->text(), $meta('og:title'));
            self::assertSame($meta('og:title'), $meta('twitter:title'));
            self::assertSame($expected, $meta('og:description'));
            self::assertSame('summary_large_image', $meta('twitter:card'));
            self::assertSame($meta('og:image'), $meta('twitter:image'));
            self::assertSame($meta('og:image:alt'), $meta('twitter:image:alt'));
            $handle = explode('/', $path)[1];
            self::assertSame($handle === 'example-studio' ? 'website' : 'profile', $meta('og:type'));
            $images[$handle] ??= $meta('og:image');
            self::assertSame($images[$handle], $meta('og:image'));
            if (function_exists('imagepng') && function_exists('imagettftext')) {
                self::assertMatchesRegularExpression('~^https://profiles\.example/'.$handle.'/social\.png\?v=[0-9a-f]{20}$~', $meta('og:image'));
                self::assertSame('image/png', $meta('og:image:type'));
                self::assertSame('1200', $meta('og:image:width'));
                self::assertSame('630', $meta('og:image:height'));
                $displayName = $handle === 'example-studio' ? $name.'.' : $name;
                self::assertSame($displayName.' · profiles.example/'.$handle, $meta('og:image:alt'));
            } else {
                self::assertSame('https://profiles.example/assets/openprofile-og.webp', $meta('og:image'));
            }
        }
    }

    public function testPublishedTextCannotBreakOutOfJsonLdOnAnyPublicPage(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $factory = self::getContainer()->get(ProfileDraftFactory::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $profile = new Profile('per_security_xss', ProfileType::Person, 'security-xss');
        $draft = $factory->create(ProfileType::Person, 'security-xss', 'Synthetic Security Test');
        $probe = '</ScRiPt><script data-security-probe>window.__OPENPROFILE_XSS_EXECUTED__=true</script><!-- & <img src=x onerror=alert(1)>';
        $draft['bio'] = $probe;
        $draft['visibility']['bio'] = true;
        foreach (['career', 'wallet', 'projects', 'publications'] as $extension) {
            $draft['extensions'][$extension]['enabled'] = true;
        }
        $draft['legalNotice'] = ['enabled' => true, 'text' => $probe];
        $draft = $sanitizer->sanitizeDraft($profile, $draft);
        $profile->setDraftData($draft)->setPublishedData($sanitizer->publishFromDraft($profile, $draft));
        $em->persist($profile);
        $em->flush();

        foreach (['', '/career', '/wallet', '/projects', '/publications'] as $suffix) {
            $client->request('GET', '/security-xss'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertSelectorCount(0, 'script[data-security-probe], img[onerror]');
            self::assertSelectorCount(1, 'script[type="application/ld+json"]');
            $json = $client->getCrawler()->filter('script[type="application/ld+json"]')->text('', false);
            self::assertStringNotContainsString('<', $json, 'HTML delimiters must be encoded inside the script body.');
            self::assertSame($probe, json_decode($json, true, 512, JSON_THROW_ON_ERROR)['description']);
        }

        $client->request('GET', '/security-xss/imprint');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(0, 'script[data-security-probe], img[onerror]');

        // The context-specific HTML escaping must not corrupt download data.
        $client->request('GET', '/security-xss.jsonld');
        self::assertResponseIsSuccessful();
        self::assertSame($probe, json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['description']);
    }

    public function testHCardOnlyDescribesThePublishedIdentity(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $factory = self::getContainer()->get(ProfileDraftFactory::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $person = new Profile('per_hcard', ProfileType::Person, 'nora');
        $draft = $factory->create(ProfileType::Person, 'nora', 'Nora PRIVATE_LAST');
        $draft['visibility']['lastName'] = false;
        $draft['street'] = 'PRIVATE_STREET';
        foreach (['nickname' => 'No', 'jobTitle' => 'Designer', 'organization' => 'A & B', 'bio' => 'Hi <Nora>'] as $field => $value) {
            $draft[$field] = $value;
            $draft['visibility'][$field] = true;
        }
        $draft['visibility']['location'] = true;
        $draft['city'] = 'Köln';
        $draft['country'] = 'Germany';
        $draft['emails'] = [
            ['address' => 'public@example.org', 'public' => true],
            ['address' => 'private@example.org', 'public' => false],
        ];
        $draft['phones'] = [['number' => '+49 1234', 'label' => 'Mobile', 'public' => true]];
        $person->setPublishedData($sanitizer->publishFromDraft($person, $draft));
        $draft['firstName'] = 'PRIVATE_DRAFT';
        $person->setDraftData($draft);
        $em->persist($person);
        $org = new Profile('org_hcard', ProfileType::Organization, 'studio');
        $org->setPublishedData([
            'profileType' => 'organization', 'displayName' => 'Studio A & B', 'expertise' => ['Design'],
            'photo' => 'https://profiles.example/media/profiles/org_hcard/logo.png',
        ]);
        $em->persist($org);
        $em->flush();

        $client->request('GET', '/nora');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '.h-card');
        self::assertSelectorTextSame('.h-card[itemtype="https://schema.org/Person"] .p-name[itemprop="name"]', 'Nora');
        self::assertSelectorTextSame('.p-name .p-given-name', 'Nora');
        self::assertSelectorNotExists('.p-family-name, .p-street-address, .u-photo, .u-logo');
        self::assertSelectorTextSame('.p-nickname', 'No');
        self::assertSelectorTextSame('.p-job-title', 'Designer');
        self::assertSelectorTextSame('.p-org', 'A & B');
        self::assertSelectorTextSame('.p-note', 'Hi <Nora>');
        self::assertSelectorTextSame('.p-locality', 'Köln');
        self::assertSelectorTextSame('.p-country-name', 'Germany');
        self::assertSelectorTextSame('.p-tel', '+49 1234');
        self::assertSelectorCount(1, '.u-email');
        self::assertSelectorExists('.u-email[href="mailto:public@example.org"]');
        self::assertSelectorCount(1, 'script[type="application/ld+json"]');
        self::assertStringNotContainsString('PRIVATE_', $client->getResponse()->getContent());
        self::assertStringNotContainsString('private@example.org', $client->getResponse()->getContent());

        $client->request('GET', '/studio');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '.h-card');
        self::assertSelectorTextSame('.h-card[itemtype="https://schema.org/Organization"] .p-name.p-org', 'Studio A & B');
        self::assertSelectorExists('.u-url.u-uid[href="/studio"]');
        self::assertSelectorExists('img.u-logo.u-photo[src="/id/org_hcard/embed/photo"]');
        self::assertSelectorTextSame('.p-category', 'Design');
        self::assertSelectorNotExists('.p-given-name, .p-family-name');
    }

    public function testUserLinksKeepTheirDestinationsAndQualifyOnlyTheAuthoredAnchors(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $factory = self::getContainer()->get(ProfileDraftFactory::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $profile = new Profile('per_external_policy', ProfileType::Person, 'external-policy');
        $draft = $factory->create(ProfileType::Person, 'external-policy', 'External Link Policy');
        $url = 'https://links.example/about?one=1&two=2';
        $draft['links'] = [['id' => 'website', 'label' => 'Website', 'url' => $url, 'public' => true]];
        $draft['emails'] = [['id' => 'email', 'address' => 'contact@example.org', 'public' => true]];
        $draft['phones'] = [['id' => 'phone', 'number' => '+49 1234', 'public' => true]];
        $draft['wallets'] = [['id' => 'wallet', 'provider' => 'paypal', 'value' => 'https://paypal.me/link-policy', 'public' => true]];
        $draft['extensions']['wallet']['enabled'] = true;
        $draft['extensions']['career']['enabled'] = true;
        $draft['extensions']['career']['certifications'] = [['name' => 'Certificate', 'url' => $url, 'public' => true]];
        foreach (['projects', 'publications'] as $extension) {
            $draft['extensions'][$extension] = ['enabled' => true, 'items' => [['title' => 'External source', 'url' => $url, 'public' => true]]];
        }
        $draft = $sanitizer->sanitizeDraft($profile, $draft);
        $profile->setDraftData($draft)->setPublishedData($sanitizer->publishFromDraft($profile, $draft));
        $em->persist($profile);
        $em->flush();

        foreach (['', '/career', '/wallet', '/projects', '/publications'] as $suffix) {
            $client->request('GET', '/external-policy'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertSelectorCount(1, '.h-card .u-url.u-uid[href="/external-policy"]');
            self::assertSelectorTextSame('.h-card .p-name', 'External Link Policy');
            self::assertSelectorTextSame('.p-name .p-family-name', 'Link Policy');
            self::assertSelectorCount($suffix === '' ? 1 : 0, '.h-card a.u-url[rel~="me"]');
            $destination = $suffix === '/wallet' ? 'https://paypal.me/link-policy' : $url;
            $anchors = $client->getCrawler()->filter('a[href="'.$destination.'"]');
            self::assertGreaterThan(0, $anchors->count(), $suffix);
            foreach ($anchors as $anchor) {
                self::assertSame($destination, $anchor->getAttribute('href'));
                self::assertSame(($suffix === '' ? 'me ' : '').'ugc nofollow noopener noreferrer', $anchor->getAttribute('rel'));
                self::assertSame('_blank', $anchor->getAttribute('target'));
            }
            self::assertSelectorExists('.profile-extension-tabs--public a');
            foreach ($client->getCrawler()->filter('.profile-extension-tabs--public a, a[href^="mailto:"], a[href^="tel:"], .card-save') as $anchor) {
                self::assertFalse($anchor->hasAttribute('rel'), 'Generated profile navigation, contacts and downloads keep their original link semantics.');
            }
        }
        $client->request('GET', '/external-policy.json');
        self::assertResponseIsSuccessful();
        $payload = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($url, $payload['links'][0]['url']);
        self::assertArrayNotHasKey('rel', $payload['links'][0]);
    }

    public function testEmailLinksEncodeReservedCharactersAndKeepLegacySnapshotsUsable(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $address = 'support?subject=account&x=value@example.org';
        $quoted = '"quoted?&"@example.org';

        // Existing published data has no emails array and must keep rendering.
        $legacy = new Profile('per_email_legacy_links', ProfileType::Person, 'legacy-email-links');
        $legacy->setPublishedData([
            'displayName' => 'Legacy Email', 'firstName' => 'Legacy', 'lastName' => 'Email',
            'url' => 'https://profiles.example/legacy-email-links', 'email' => $address,
        ]);
        $modern = new Profile('per_email_modern_links', ProfileType::Person, 'modern-email-links');
        $modern->setPublishedData($sanitizer->publishFromDraft($modern, [
            'firstName' => 'Modern',
            'emails' => [
                ['id' => 'work', 'address' => $address, 'label' => 'Work', 'public' => true],
                ['id' => 'quoted', 'address' => $quoted, 'label' => 'Other', 'public' => true],
            ],
        ]));
        $em->persist($legacy);
        $em->persist($modern);
        $em->flush();

        foreach (['legacy-email-links' => [$address], 'modern-email-links' => [$address, $quoted]] as $handle => $addresses) {
            $client->request('GET', '/'.$handle);
            self::assertResponseIsSuccessful();
            $links = $client->getCrawler()->filter('a.card-link[href^="mailto:"]');
            self::assertCount(count($addresses), $links);
            foreach ($addresses as $index => $email) {
                self::assertSame('mailto:'.str_replace('%40', '@', rawurlencode($email)), $links->eq($index)->attr('href'));
            }
        }
    }

    public function testStoredHomeEmailLabelsRenderAsPrivateWhilePhoneHomeIsUnchanged(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $profile = new Profile('per_legacy_email_label', ProfileType::Person, 'legacy-email-label');
        $profile->setPublishedData([
            'displayName' => 'Legacy Labels', 'url' => 'https://profiles.example/legacy-email-label',
            'email' => 'legacy@example.org',
            'emails' => [['id' => 'email', 'address' => 'legacy@example.org', 'label' => 'Home']],
            'phones' => [['id' => 'phone', 'number' => '+49 1234', 'label' => 'Home']],
        ]);
        $em->persist($profile);
        $em->flush();

        $client->request('GET', '/legacy-email-label');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('a[href="mailto:legacy@example.org"] .phone-link-label', 'Private');
        self::assertSelectorTextContains('a[href="tel:+491234"] .phone-link-label', 'Home');
        $client->request('GET', '/legacy-email-label.json');
        self::assertResponseIsSuccessful();
        $payload = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Private', $payload['emails'][0]['label']);
        self::assertSame('Home', $payload['phones'][0]['label']);
    }

    public function testPublicNameFallbackNeverReadsThePrivateDraftOrStaleFormattedName(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        $profile = new Profile('per_name_fallback', ProfileType::Person, 'name-fallback');
        $draft = ['firstName' => 'PRIVATE_CANARY_FIRST', 'lastName' => 'PRIVATE_CANARY_LAST', 'visibility' => ['firstName' => false, 'lastName' => false]];
        foreach (['career', 'wallet', 'projects', 'publications'] as $extension) $draft['extensions'][$extension]['enabled'] = true;
        $draft['legalNotice'] = ['enabled' => true, 'text' => 'Published notice'];
        $published = $sanitizer->publishFromDraft($profile, $draft);
        $published['displayName'] = 'PRIVATE_CANARY_STALE_FORMATTED';
        $profile->setDraftData($draft)->setPublishedData($published);
        $em->persist($profile);
        $em->flush();

        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json', '/career', '/wallet', '/projects', '/publications', '/imprint'] as $suffix) {
            $client->request('GET', '/name-fallback'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('PRIVATE_CANARY', $client->getResponse()->getContent(), $suffix);
            if ($suffix === '') {
                self::assertSelectorTextSame('.card-name.p-name', 'name-fallback');
                self::assertSelectorNotExists('.p-given-name, .p-family-name');
                self::assertSelectorTextContains('title', 'name-fallback');
                self::assertSelectorCount(0, '[itemprop="givenName"], [itemprop="familyName"]');
                $jsonld = json_decode($client->getCrawler()->filter('script[type="application/ld+json"]')->text('', false), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('name-fallback', $jsonld['name']);
                self::assertArrayNotHasKey('givenName', $jsonld);
                self::assertArrayNotHasKey('familyName', $jsonld);
            }
            if ($suffix === '.vcf') {
                self::assertStringContainsString("FN:name-fallback\r\n", $client->getResponse()->getContent());
                self::assertStringNotContainsString("\r\nN:", $client->getResponse()->getContent());
            }
        }
    }
}
