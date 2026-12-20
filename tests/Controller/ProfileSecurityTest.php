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
use App\Service\ProfilePhotoStorage;
use App\Service\ProfileWriteLimiter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/** Real HTTP boundaries with separate accounts and an isolated database. */
final class ProfileSecurityTest extends WebTestCase
{
    private string $directory;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This security regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $this->directory = sys_get_temp_dir().'/openprofile-security-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0o700);
        foreach (['DATABASE_URL' => 'sqlite:///'.$this->directory.'/test.sqlite', 'APP_BASE_URL' => 'https://profiles.example'] as $key => $value) {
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
        if (isset($this->directory)) (new Filesystem())->remove($this->directory);
    }

    public function testOnlyOwnerCanDeleteEvenWhenCollaboratorsHaveValidTokens(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('owner');
        $admin = $this->user('admin');
        $editor = $this->user('editor');
        $outsider = $this->user('outsider');
        $profile = $this->profile('org_security_delete', 'security-delete', ProfileType::Organization);
        foreach ([$owner, $admin, $editor, $outsider, $profile,
            new ProfileMembership($owner, $profile, MembershipRole::Owner),
            new ProfileMembership($admin, $profile, MembershipRole::Admin),
            new ProfileMembership($editor, $profile, MembershipRole::Editor),
        ] as $entity) $em->persist($entity);
        $em->flush();

        foreach ([$editor, $admin] as $collaborator) {
            $boot = $this->workspace($client, $collaborator, 'org_security_delete');
            $client->request('DELETE', $boot['api']['delete'], [], [], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileDelete']]);
            self::assertResponseStatusCodeSame(403);
            self::assertFalse(self::getContainer()->get(ProfileRepository::class)->findOneBy(['publicId' => 'org_security_delete'])->isDeleted());
        }

        $client->loginUser($outsider);
        $client->request('DELETE', '/api/profiles/org_security_delete');
        self::assertResponseStatusCodeSame(403);

        $boot = $this->workspace($client, $owner, 'org_security_delete');
        $client->request('DELETE', $boot['api']['delete'], [], [], ['HTTP_X_CSRF_TOKEN' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', $boot['api']['delete'], [], [], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileDelete']]);
        self::assertResponseIsSuccessful();
        $deleted = self::getContainer()->get(ProfileRepository::class)->findOneBy(['publicId' => 'org_security_delete']);
        self::assertTrue($deleted->isDeleted());
        self::assertSame([], $deleted->getDraftData());
        self::assertNull($deleted->getPublishedData());
        self::assertFalse(self::getContainer()->get(ProfileRepository::class)->isHandleAvailable('security-delete'));
    }

    public function testUnrelatedAccountCannotReadOrMutateAnotherProfile(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('data-owner');
        $outsider = $this->user('data-outsider');
        $private = $this->profile('per_security_private', 'security-private');
        $own = $this->profile('per_security_other', 'security-other');
        foreach ([$owner, $outsider, $private, $own,
            new ProfileMembership($owner, $private, MembershipRole::Owner),
            new ProfileMembership($outsider, $own, MembershipRole::Owner),
        ] as $entity) $em->persist($entity);
        $em->flush();

        $boot = $this->workspace($client, $outsider, 'per_security_other');
        self::assertStringNotContainsString('per_security_private', $client->getResponse()->getContent());
        foreach (['per_security_private', (string) $private->getId()] as $reference) {
            $client->request('GET', '/editor?profile='.$reference);
            self::assertResponseStatusCodeSame(404);
        }
        $client->jsonRequest('PUT', '/api/profiles/per_security_private/state', [
            'draft' => ['firstName' => 'Changed', 'handle' => 'security-hijacked'],
            'publicationAction' => 'publish',
        ], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', '/api/profiles/per_security_private', [], [], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileDelete']]);
        self::assertResponseStatusCodeSame(403);
        $unchanged = self::getContainer()->get(ProfileRepository::class)->findOneBy(['publicId' => 'per_security_private']);
        self::assertSame('security-private', $unchanged->getHandle());
        self::assertNull($unchanged->getPublishedData());
        self::assertFalse($unchanged->isDeleted());
        $client->getCookieJar()->clear();
        foreach (['/security-private', '/security-private.json', '/security-private/career'] as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
        }
        $client->jsonRequest('PUT', '/api/profiles/per_security_private/state', ['draft' => []]);
        self::assertResponseRedirects('https://profiles.example/login');
    }

    public function testServerProjectsPrivacyAcrossAllPublicRepresentations(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('publication-owner');
        $profile = $this->profile('per_security_public', 'security-public');
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner)] as $entity) $em->persist($entity);
        $em->flush();
        $boot = $this->workspace($client, $owner, 'per_security_public');
        $draft = $profile->getDraftData();
        foreach (['firstName', 'lastName', 'displayName', 'nickname', 'jobTitle', 'organization', 'bio', 'city', 'country', 'street', 'postalCode'] as $field) $draft[$field] = 'PRIVATE_CANARY_'.$field;
        $draft['email'] = 'private_canary_email@example.org';
        $draft['emails'] = [
            ['id' => 'private-email', 'address' => 'private_canary_email@example.org', 'label' => 'Home', 'public' => false],
            ['id' => 'work-email', 'address' => 'public-work@example.org', 'label' => 'Work', 'public' => true],
            ['id' => 'home-email', 'address' => 'public-home@example.org', 'label' => 'Home', 'public' => true],
        ];
        $draft['verification'] = ['worldId' => ['verified' => true]];
        $draft['visibility'] = ['firstName' => false, 'lastName' => false, 'email' => false, 'nickname' => 'true', 'jobTitle' => 1];
        $draft['phones'] = [
            ['id' => 'private-phone', 'number' => '+49 123456789', 'public' => false],
            ['id' => 'public-phone', 'number' => '+49 555555555', 'public' => true],
        ];
        $draft['links'] = [
            ['id' => 'private-link', 'label' => 'PRIVATE_CANARY_link', 'url' => 'https://example.org/private_canary_link', 'public' => false],
            ['id' => 'public-link', 'label' => 'Published website', 'url' => 'https://example.org/public', 'public' => true],
            ['id' => 'unsafe-link', 'label' => 'Unsafe', 'url' => 'javascript:alert(1)', 'public' => true],
        ];
        $draft['wallets'] = [
            ['id' => 'private-wallet', 'provider' => 'paypal', 'value' => 'https://paypal.me/private_canary_wallet', 'public' => false],
            ['id' => 'public-wallet', 'provider' => 'paypal', 'value' => 'https://paypal.me/public-wallet', 'public' => true],
        ];
        $draft['pgp'] = ['armored' => 'PRIVATE_CANARY_pgp', 'public' => false];
        $draft['extensions']['wallet'] = ['enabled' => true];
        $draft['extensions']['career'] = ['enabled' => true,
            'experience' => [
                ['role' => 'PRIVATE_CANARY_experience', 'public' => false],
                ['role' => 'Public experience', 'public' => true],
            ],
            'education' => [['institution' => 'PRIVATE_CANARY_education', 'public' => false]],
            'skills' => [['name' => 'PRIVATE_CANARY_skill', 'public' => false]],
            'certifications' => [['name' => 'PRIVATE_CANARY_certification', 'public' => false]],
            'awards' => [['name' => 'PRIVATE_CANARY_award', 'public' => false]],
        ];
        foreach (['projects', 'publications'] as $extension) {
            $draft['extensions'][$extension] = ['enabled' => true, 'items' => [
                ['title' => 'PRIVATE_CANARY_'.$extension, 'public' => false],
                ['title' => 'Public '.$extension, 'public' => true],
            ]];
        }
        $draft['legalNotice'] = ['enabled' => true, 'text' => 'Intentionally public legal notice.'];
        $client->jsonRequest('PUT', $boot['api']['sync'], [
            'draft' => $draft,
            'publicationAction' => 'publish',
            'published' => ['email' => 'private_canary_bypass@example.org', 'verification' => ['worldId' => ['verified' => true]]],
        ], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $client->getCookieJar()->clear();
        foreach (['', '.json', '.jsonld', '.jscontact.json', '.md', '.vcf', '/career', '/wallet', '/projects', '/publications', '/imprint'] as $suffix) {
            $client->request('GET', '/security-public'.$suffix);
            self::assertResponseIsSuccessful();
            $body = $client->getResponse()->getContent();
            self::assertStringNotContainsString('private_canary', strtolower($body), $suffix);
            self::assertStringNotContainsString('+49 123456789', $body, $suffix);
            self::assertStringNotContainsString('javascript:', $body, $suffix);
            if (in_array($suffix, ['', '.json', '.jsonld', '.jscontact.json', '.md', '.vcf'], true)) {
                self::assertStringContainsString('public-work@example.org', $body, $suffix);
                self::assertStringContainsString('public-home@example.org', $body, $suffix);
            }
            if ($suffix === '') {
                self::assertSelectorCount(2, 'a.card-link[href^="mailto:"]');
                self::assertSelectorExists('a.card-link[href="mailto:public-work@example.org"]');
                self::assertSelectorExists('a.card-link[href="mailto:public-home@example.org"]');
            }
        }
        $client->request('GET', '/security-public.json');
        $published = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('per_security_public', $published['id']);
        self::assertSame('security-public', $published['displayName']);
        self::assertSame('', $published['firstName']);
        self::assertSame('', $published['lastName']);
        self::assertSame('https://profiles.example/security-public', $published['url']);
        self::assertArrayNotHasKey('verification', $published);
        self::assertSame('public-work@example.org', $published['email']);
        self::assertSame(['public-work@example.org', 'public-home@example.org'], array_column($published['emails'], 'address'));
        self::assertSame('public-phone', $published['phones'][0]['id']);
        self::assertCount(1, $published['phones']);
        self::assertSame('public-link', $published['links'][0]['id']);
        self::assertCount(1, $published['links']);
        self::assertCount(1, $published['wallets']);
        self::assertSame('Public experience', $published['extensions']['career']['experience'][0]['role']);
        self::assertCount(1, $published['extensions']['career']['experience']);
        $client->request('GET', '/security-public.asc');
        self::assertResponseStatusCodeSame(404);

        // A rename may update the canonical URL without leaking pending edits.
        $boot = $this->workspace($client, $owner, 'per_security_public');
        $draft['handle'] = 'security-renamed';
        $draft['firstName'] = 'PRIVATE_CANARY_pending_name';
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'preserve'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $client->getCookieJar()->clear();
        $client->request('GET', '/security-public.json?handle=other-profile&ref=share');
        self::assertResponseRedirects('/security-renamed.json?ref=share', 301);
        $client->request('GET', '/security-renamed');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('PRIVATE_CANARY_pending_name', $client->getResponse()->getContent());
        self::assertSelectorTextSame('.card-name', 'security-renamed');
    }

    public function testEmojiAreRejectedAtProfileCreation(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('emoji-test');
        $em->persist($owner);
        $em->flush();
        $client->loginUser($owner);

        $crawler = $client->request('GET', '/profile-new');
        $client->submit($crawler->selectButton('Create personal profile ↗')->form([
            'personal_profile[firstName]' => 'Ana 😊',
            'personal_profile[lastName]' => 'Smith',
            'personal_profile[handle]' => 'new-person',
        ]));
        self::assertSelectorTextContains('.register-panel form', 'Emojis are only allowed in the bio.');

        $crawler = $client->request('GET', '/organization-new');
        $client->submit($crawler->selectButton('Create organization ↗')->form([
            'organization[name]' => 'Acme 🏢',
            'organization[handle]' => 'new-organization',
        ]));
        self::assertSelectorTextContains('.register-panel form', 'Emojis are only allowed in the bio.');
        self::assertSame(0, $em->getRepository(Profile::class)->count([]));
    }

    public function testEmojiPolicyBlocksApiWritesButAllowsTakingALegacyProfileOffline(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('emoji-owner');
        $profile = $this->profile('per_emoji_test', 'emoji-test');
        $draft = $profile->getDraftData();
        $draft['jobTitle'] = 'Developer 👩🏾‍💻';
        $profile->setDraftData($draft)->setPublishedData(['displayName' => 'Ana', 'jobTitle' => $draft['jobTitle']]);
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner)] as $entity) $em->persist($entity);
        $em->flush();
        $boot = $this->workspace($client, $owner, 'per_emoji_test');
        $headers = ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']];
        $client->jsonRequest('POST', $boot['api']['organizationCreate'], ['name' => 'Acme 🏢', 'handle' => 'acme-inc'], [
            'HTTP_X_CSRF_TOKEN' => $boot['csrf']['organizationCreate'],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('name', json_decode($client->getResponse()->getContent(), true)['field']);

        $edited = [...$draft, 'jobTitle' => 'Designer 🎨', 'handle' => 'renamed-test'];
        foreach (['preserve', 'publish'] as $action) {
            $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $edited, 'publicationAction' => $action], $headers);
            self::assertResponseStatusCodeSame(400);
            self::assertSame('Emojis are only allowed in the bio.', json_decode($client->getResponse()->getContent(), true)['error']);
        }
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $edited, 'publicationAction' => 'unpublish'], $headers);
        self::assertResponseIsSuccessful();
        $offline = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($offline['published']);
        self::assertSame('emoji-test', $offline['handle']);
        self::assertSame($draft, $offline['draft']);

        $draft['jobTitle'] = 'Developer';
        $draft['bio'] = 'Hello 👋';
        $draft['visibility']['bio'] = true;
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'publish'], $headers);
        self::assertResponseIsSuccessful();
        $saved = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($draft['bio'], $saved['published']['payload']['bio']);
    }

    #[DataProvider('optionalPersonalNames')]
    public function testPersonalProfileCreationAcceptsOptionalNamesAndPreservesComponents(string $firstName, string $lastName): void
    {
        [$client, $em] = $this->clientWithSchema();
        $client->catchExceptions(false);
        $owner = $this->user('nameless-profile-owner');
        $em->persist($owner);
        $em->flush();
        $client->loginUser($owner);
        $crawler = $client->request('GET', '/profile-new');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(0, '#personal_profile_firstName[required], #personal_profile_lastName[required]');
        $form = $crawler->selectButton('Create personal profile ↗')->form([
            'personal_profile[firstName]' => $firstName,
            'personal_profile[lastName]' => $lastName,
            'personal_profile[handle]' => 'new-person',
        ]);
        $client->submit($form);
        self::assertResponseRedirects('/editor');
        $profile = self::getContainer()->get(ProfileRepository::class)->findOneBy(['handle' => 'new-person']);
        self::assertInstanceOf(Profile::class, $profile);
        self::assertSame($firstName, $profile->getDraftData()['firstName']);
        self::assertSame($lastName, $profile->getDraftData()['lastName']);
        self::assertSame(trim($firstName.' '.$lastName) ?: 'new-person', $profile->getDraftData()['displayName']);
        self::assertFalse($profile->isPublished());
    }

    public static function optionalPersonalNames(): iterable
    {
        yield 'neither name required' => ['', ''];
        yield 'last name only stays a last name' => ['', 'Morgan'];
        yield 'multiword first name stays a first name' => ['Cameron Michael', ''];
    }

    #[DataProvider('legacyPublishedNames')]
    public function testPublishedNamesAreCanonicalAcrossBootstrapPublicRoutesAndPreserveAcknowledgement(array $nameFields, string $expected): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('legacy-name-owner');
        $profile = $this->profile('per_legacy_name_state', 'legacy-name-state');
        $draft = $profile->getDraftData();
        $draft['firstName'] = 'PRIVATE_CANARY_FIRST';
        $draft['lastName'] = 'PRIVATE_CANARY_LAST';
        $draft['visibility']['firstName'] = false;
        $draft['visibility']['lastName'] = false;
        $stored = ['profileType' => 'person', 'id' => $profile->getPublicId(), 'handle' => $profile->getHandle(), 'url' => 'https://profiles.example/legacy-name-state'] + $nameFields;
        $profile->setDraftData($draft)->setPublishedData($stored);
        $publishedAt = $profile->getPublishedAt()->format(DATE_ATOM);
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner)] as $entity) $em->persist($entity);
        $em->flush();

        $boot = $this->workspace($client, $owner, 'per_legacy_name_state');
        $bootPublished = $boot['states'][$boot['currentRef']]['published'];
        self::assertSame($expected, $bootPublished['payload']['displayName']);
        self::assertSame($bootPublished, $boot['personal']['published']);
        self::assertStringNotContainsString('PRIVATE_CANARY', json_encode($bootPublished, JSON_THROW_ON_ERROR));
        self::assertSame('PRIVATE_CANARY_FIRST', $boot['personal']['draft']['firstName']);
        self::assertSame($stored, $profile->getPublishedData(), 'Reading the bootstrap must not mutate a stored snapshot.');

        $client->request('GET', '/legacy-name-state');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.card-name', $expected);
        self::assertStringNotContainsString('PRIVATE_CANARY', $client->getResponse()->getContent());
        $client->request('GET', '/legacy-name-state.json');
        self::assertResponseIsSuccessful();
        self::assertSame($bootPublished['payload'], json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'preserve'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $ack = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($bootPublished, $ack['published']);
        self::assertSame($expected, $ack['published']['payload']['displayName']);
        self::assertStringNotContainsString('PRIVATE_CANARY', json_encode($ack['published'], JSON_THROW_ON_ERROR));
        self::assertSame('PRIVATE_CANARY_FIRST', $ack['draft']['firstName']);
        self::assertSame($publishedAt, $ack['publishedAt']);
        $em->clear();
        $reloaded = self::getContainer()->get(ProfileRepository::class)->findOneBy(['publicId' => 'per_legacy_name_state']);
        self::assertSame($stored, $reloaded->getPublishedData(), 'A preserve acknowledgement must not rewrite the stored publication.');
    }

    public static function legacyPublishedNames(): iterable
    {
        yield 'explicit empty parts override old formatted alias' => [['firstName' => '', 'lastName' => '', 'displayName' => 'Old Name'], 'legacy-name-state'];
        yield 'absent parts retain a legacy public formatted name' => [['displayName' => 'Legacy public name'], 'Legacy public name'];
    }

    public function testProfileQuotaCountsPreviouslyDeletedProfiles(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('quota-owner');
        $em->persist($owner);
        for ($i = 0; $i < 50; ++$i) {
            $profile = $this->profile('org_quota_'.$i, 'quota-profile-'.$i, ProfileType::Organization);
            if ($i > 0) $profile->softDelete();
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        }
        $em->flush();
        $boot = $this->workspace($client, $owner, 'org_quota_0');
        $client->jsonRequest('POST', '/api/organizations', ['name' => 'Over quota', 'handle' => 'quota-extra'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['organizationCreate']]);
        self::assertResponseStatusCodeSame(409);
        self::assertNull(self::getContainer()->get(ProfileRepository::class)->findOneBy(['handle' => 'quota-extra']));
    }

    public function testHandleHistoryQuotaAllowsReusingAlreadyOwnedAddresses(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('history-owner');
        $profile = $this->profile('per_quota_history', 'history-profile-0');
        for ($i = 1; $i < 100; ++$i) $profile->setHandle('history-profile-'.$i);
        $draft = $profile->getDraftData();
        $draft['handle'] = $profile->getHandle();
        $profile->setDraftData($draft);
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner)] as $entity) $em->persist($entity);
        $em->flush();
        $boot = $this->workspace($client, $owner, 'per_quota_history');
        $draft['handle'] = 'history-profile-new';
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('history-profile-99', self::getContainer()->get(ProfileRepository::class)->findOneBy(['publicId' => 'per_quota_history'])->getHandle());
        $draft['handle'] = 'history-profile-0';
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $updated = self::getContainer()->get(ProfileRepository::class)->findOneBy(['publicId' => 'per_quota_history']);
        self::assertSame('history-profile-0', $updated->getHandle());
        self::assertCount(100, $updated->getHandles());
    }

    public function testWriteLimitsApplyPerAccountWithoutTreatingOrdinarySavesAsRenames(): void
    {
        [$client, $em] = $this->clientWithSchema();
        self::getContainer()->set(ProfileWriteLimiter::class, new ProfileWriteLimiter(
            new RateLimiterFactory(['id' => 'state', 'policy' => 'fixed_window', 'limit' => 3, 'interval' => '1 minute'], new InMemoryStorage()),
            new RateLimiterFactory(['id' => 'rename', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage()),
        ));
        $owner = $this->user('write-owner');
        $other = $this->user('write-other');
        $profile = $this->profile('per_write_owner', 'write-owner');
        $second = $this->profile('per_write_other', 'write-other');
        foreach ([$owner, $other, $profile, $second,
            new ProfileMembership($owner, $profile, MembershipRole::Owner),
            new ProfileMembership($other, $second, MembershipRole::Owner),
        ] as $entity) $em->persist($entity);
        $em->flush();
        $boot = $this->workspace($client, $owner, 'per_write_owner');
        $draft = $profile->getDraftData();
        $draft['handle'] = 'write-renamed';
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        // No address change: the exhausted rename budget must not reject this.
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $draft['handle'] = 'write-blocked';
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertStringContainsString('address changes', $client->getResponse()->getContent());
        self::assertSame('write-renamed', self::getContainer()->get(ProfileRepository::class)->findOneBy(['publicId' => 'per_write_owner'])->getHandle());
        $draft['handle'] = 'write-renamed';
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertStringContainsString('profile saves', $client->getResponse()->getContent());

        $boot = $this->workspace($client, $other, 'per_write_other');
        $draft = $second->getDraftData();
        $draft['handle'] = 'write-other-renamed';
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
    }

    public function testJsonBodiesAreBoundedAndMalformedRequestsDoNotChangeState(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('body-owner');
        $profile = $this->profile('per_body_owner', 'body-owner');
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner)] as $entity) $em->persist($entity);
        $em->flush();
        $original = $profile->getDraftData();
        $boot = $this->workspace($client, $owner, 'per_body_owner');
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']];
        $client->request('PUT', $boot['api']['sync'], [], [], $headers, str_repeat('!', 3 * 1024 * 1024 + 1));
        self::assertResponseStatusCodeSame(413);
        self::assertSame(['error' => 'The request body is too large.'], json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));
        foreach (['{', '[]', 'false'] as $body) {
            $client->request('PUT', $boot['api']['sync'], [], [], $headers, $body);
            self::assertResponseStatusCodeSame(400);
            self::assertSame(['error' => 'Send a valid JSON object.'], json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));
        }
        $unchanged = self::getContainer()->get(ProfileRepository::class)->findOneBy(['publicId' => 'per_body_owner']);
        self::assertSame($original, $unchanged->getDraftData());
        self::assertNull($unchanged->getPublishedData());

        $headers['HTTP_X_CSRF_TOKEN'] = $boot['csrf']['organizationCreate'];
        $client->request('POST', $boot['api']['organizationCreate'], [], [], $headers, str_repeat('!', 16 * 1024 + 1));
        self::assertResponseStatusCodeSame(413);
        $client->request('POST', $boot['api']['organizationCreate'], [], [], $headers, '[');
        self::assertResponseStatusCodeSame(400);
        self::assertSame(1, self::getContainer()->get(ProfileRepository::class)->countOwnedByUserIncludingDeleted($owner));
    }

    public function testTenLinksSurviveSaveVerificationAndExportsWithPrivateRowsCountingTowardsTheLimit(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('link-owner');
        $profile = $this->profile('per_link_owner', 'link-owner');
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner)] as $entity) $em->persist($entity);
        $em->flush();
        $boot = $this->workspace($client, $owner, 'per_link_owner');
        $draft = $profile->getDraftData();
        foreach (range(1, 11) as $i) {
            $draft['links'][] = ['id' => 'link-'.$i, 'label' => 'Link '.$i, 'url' => 'https://site'.$i.'.example.org/', 'public' => true];
        }
        $headers = ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']];
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'publish'], $headers);
        self::assertResponseIsSuccessful();
        $ack = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $ten = array_slice($draft['links'], 0, 10);
        self::assertSame($ten, $ack['draft']['links']);
        self::assertSame(array_column($ten, 'url'), array_column($ack['published']['payload']['links'], 'url'));
        $em->clear();
        $client->request('GET', $boot['api']['verification']);
        self::assertResponseIsSuccessful();
        $websites = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['websites'];
        self::assertSame(array_column($ten, 'id'), array_column($websites, 'id'));
        self::assertTrue($websites[9]['checkable']);

        $draft['links'][6]['public'] = false;
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'publish'], $headers);
        self::assertResponseIsSuccessful();
        $client->getCookieJar()->clear();
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/link-owner'.$suffix);
            self::assertResponseIsSuccessful();
            $body = $client->getResponse()->getContent();
            self::assertStringContainsString('site10.example.org', $body, $suffix);
            self::assertStringNotContainsString('site7.example.org', $body, $suffix);
            self::assertStringNotContainsString('site11.example.org', $body, $suffix);
        }
    }

    public function testRegionPrivacyAndStateAcknowledgementsFollowSavePublishAndUnpublish(): void
    {
        [$client, $em] = $this->clientWithSchema();
        $owner = $this->user('region-owner');
        $profile = $this->profile('per_region_owner', 'region-owner');
        foreach ([$owner, $profile, new ProfileMembership($owner, $profile, MembershipRole::Owner)] as $entity) $em->persist($entity);
        $em->flush();
        $boot = $this->workspace($client, $owner, 'per_region_owner');
        $draft = $profile->getDraftData();
        $draft['city'] = 'Cologne';
        $draft['country'] = 'Germany';
        $draft['region'] = 'Nordrhein-Westfalen';
        $draft['visibility']['location'] = true;
        $draft['visibility']['region'] = false;
        $draft['emails'] = [
            ['id' => 'hidden', 'address' => 'hidden@example.org', 'label' => 'Home', 'public' => false],
            ['id' => 'public', 'address' => 'public@example.org', 'label' => 'Home', 'public' => true],
        ];
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'publish'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $ack = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertMatchesRegularExpression('/^server-[0-9]+$/', $ack['generation']);
        self::assertSame('Nordrhein-Westfalen', $ack['draft']['region']);
        self::assertSame(['Private', 'Private'], array_column($ack['draft']['emails'], 'label'));
        self::assertSame('public@example.org', $ack['published']['payload']['email']);
        self::assertCount(1, $ack['published']['payload']['emails']);
        self::assertArrayNotHasKey('region', $ack['published']['payload']['location']);
        self::assertSame($ack['publishedAt'], $ack['published']['at']);
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $client->getCookieJar()->clear();
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/region-owner'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Nordrhein-Westfalen', $client->getResponse()->getContent(), $suffix);
            self::assertStringNotContainsString('hidden@example.org', $client->getResponse()->getContent(), $suffix);
        }

        $em->clear(); // Reload the actual persisted precision, not the managed PHP timestamp.
        $boot = $this->workspace($client, $owner, 'per_region_owner');
        self::assertSame($ack['generation'], $boot['states'][$boot['currentRef']]['generation']);
        $draft = $ack['draft'];
        $draft['visibility']['region'] = true;
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => 'preserve'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $saved = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($saved['draft']['visibility']['region']);
        self::assertSame($ack['published'], $saved['published'], 'Saving must acknowledge the existing publication, not the pending draft.');
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $saved['draft'], 'publicationAction' => 'publish'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $published = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Nordrhein-Westfalen', $published['published']['payload']['location']['region']);
        $client->getCookieJar()->clear();
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/region-owner'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Nordrhein-Westfalen', $client->getResponse()->getContent(), $suffix);
            self::assertStringNotContainsString('hidden@example.org', $client->getResponse()->getContent(), $suffix);
            if ($suffix === '') {
                self::assertSelectorTextContains('[itemprop="addressRegion"]', 'Nordrhein-Westfalen');
                self::assertSelectorCount(0, '.card-location br');
                self::assertSelectorTextContains('.card-location', 'Cologne, Nordrhein-Westfalen, Germany');
            }
        }

        $boot = $this->workspace($client, $owner, 'per_region_owner');
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $published['draft'], 'publicationAction' => 'unpublish'], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        $unpublished = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($unpublished['published']);
        self::assertSame($published['draft'], $unpublished['draft']);
        $client->getCookieJar()->clear();
        $client->request('GET', '/region-owner');
        self::assertResponseStatusCodeSame(404);
    }

    /** @return array{KernelBrowser, EntityManagerInterface} */
    private function clientWithSchema(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::1']);
        $client->disableReboot();
        self::getContainer()->set(ProfilePhotoStorage::class, new ProfilePhotoStorage($this->directory.'/photos', 'https://profiles.example'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        // Separate databases may share the test cache. Account IDs therefore
        // need a distinct range so previous tests cannot consume this budget.
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (:name, :seq)', ['name' => 'app_user', 'seq' => random_int(1_000_000, 900_000_000)]);
        return [$client, $em];
    }

    private function user(string $name): User
    {
        return (new User())->setEmail($name.'@example.org')->setPassword('unused-test-password-hash')->setVerified(true);
    }

    private function profile(string $id, string $handle, ProfileType $type = ProfileType::Person): Profile
    {
        return (new Profile($id, $type, $handle))->setDraftData(self::getContainer()->get(ProfileDraftFactory::class)->create($type, $handle, 'Public Person'));
    }

    private function workspace(KernelBrowser $client, User $user, string $ref): array
    {
        $client->loginUser($user);
        $client->request('GET', '/editor?profile='.$ref);
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match("/window\\.__OPENPROFILE_BOOTSTRAP__ = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        return json_decode(json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
