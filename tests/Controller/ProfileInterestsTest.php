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

final class ProfileInterestsTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-interests-');
        if ($path === false) throw new \RuntimeException('Could not create an isolated test database.');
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

    public function testSavedInterestsArePublishedExplicitlyAndOnlyPublicTopicsReachTheCardAndFormats(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/editor?section=extensions&extension=interests');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-extension-tab="interests"]');
        self::assertStringContainsString('Share your hobbies and favourite topics.', $client->getResponse()->getContent());
        $boot = $this->bootstrap($client);
        $draft = $person->getDraftData();
        $draft['extensions']['interests'] = ['enabled' => true, 'items' => [
            ['id' => 'photo', 'name' => 'Photography', 'public' => true],
            ['id' => 'private', 'name' => 'PRIVATE_INTEREST_CANARY', 'public' => false],
            ['id' => 'watch', 'name' => 'Horology <b>collecting</b>', 'public' => true],
            ['id' => 'invalid-consent', 'name' => 'STRING_PUBLIC_CANARY', 'public' => 'true'],
        ]];
        $saved = $this->save($client, $boot, $draft, 'preserve');
        self::assertCount(4, $saved['draft']['extensions']['interests']['items']);
        self::assertFalse($saved['draft']['extensions']['interests']['items'][3]['public']);
        self::assertArrayNotHasKey('interests', $saved['published']['payload']['extensions'] ?? []);
        $client->request('GET', '/interest-person.json');
        self::assertArrayNotHasKey('interests', $this->json($client)['extensions'] ?? []);

        $published = $this->save($client, $boot, $saved['draft'], 'publish')['published']['payload'];
        self::assertSame(['enabled' => true, 'items' => [
            ['id' => 'photo', 'name' => 'Photography'],
            ['id' => 'watch', 'name' => 'Horology <b>collecting</b>'],
        ]], $published['extensions']['interests']);
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/interest-person'.$suffix);
            self::assertResponseIsSuccessful();
            $body = $client->getResponse()->getContent();
            self::assertStringContainsString('Photography', $body, $suffix);
            self::assertStringContainsString('Horology', $body, $suffix);
            self::assertStringNotContainsString('PRIVATE_INTEREST_CANARY', $body, $suffix);
            self::assertStringNotContainsString('STRING_PUBLIC_CANARY', $body, $suffix);
        }
        $client->request('GET', '/interest-person');
        self::assertSelectorTextSame('#card-interests-heading', 'Interests');
        self::assertStringContainsString('Horology &lt;b&gt;collecting&lt;/b&gt;', $client->getResponse()->getContent());
        self::assertStringNotContainsString('<b>collecting</b>', $client->getResponse()->getContent());
        $client->request('GET', '/interest-person.jsonld');
        self::assertSame(['Photography', 'Horology <b>collecting</b>'], $this->json($client)['op:interests']);
        self::assertArrayNotHasKey('knowsAbout', $this->json($client), 'Hobbies do not assert professional expertise.');
    }

    public function testDisablingKeepsSavedTopicsButOnlyPublishingRemovesThePublicSection(): void
    {
        [$client, $owner, $person] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/editor');
        $boot = $this->bootstrap($client);
        $draft = $person->getDraftData();
        $draft['extensions']['interests'] = ['enabled' => true, 'items' => [['id' => 'hiking', 'name' => 'Hiking', 'public' => true]]];
        $draft = $this->save($client, $boot, $draft, 'publish')['draft'];
        $draft['extensions']['interests']['enabled'] = false;
        $saved = $this->save($client, $boot, $draft, 'preserve');
        self::assertSame('Hiking', $saved['draft']['extensions']['interests']['items'][0]['name']);
        self::assertFalse($saved['draft']['extensions']['interests']['enabled']);
        self::assertSame('Hiking', $saved['published']['payload']['extensions']['interests']['items'][0]['name']);
        $client->request('GET', '/interest-person');
        self::assertSelectorExists('#card-interests-heading');
        $published = $this->save($client, $boot, $saved['draft'], 'publish');
        self::assertCount(1, $published['draft']['extensions']['interests']['items']);
        self::assertArrayNotHasKey('interests', $published['published']['payload']['extensions'] ?? []);
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/interest-person'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Hiking', $client->getResponse()->getContent(), $suffix);
        }
        $client->request('GET', '/interest-person');
        self::assertSelectorCount(0, '#card-interests-heading');
    }

    public function testStoredExplicitlyPrivateInterestsAreFilteredFromReadsWithoutChangingTheStoredPublication(): void
    {
        [$client, , $person, $organization] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $publication = $person->getPublicPayload();
        $publication['extensions']['interests'] = ['enabled' => true, 'items' => [
            ['id' => 'visible', 'name' => 'Music'],
            ['id' => 'private', 'name' => 'PRIVATE_STORED_CANARY', 'public' => false],
            ['id' => 'string', 'name' => 'INVALID_STORED_CANARY', 'public' => 'true'],
        ]];
        $person->setPublishedData($publication);
        $orgPublication = $organization->getPublicPayload();
        $orgPublication['profileType'] = 'person';
        $orgPublication['extensions']['interests'] = ['enabled' => true, 'items' => [['id' => 'org', 'name' => 'ORGANIZATION_INTEREST_CANARY']]];
        $organization->setPublishedData($orgPublication);
        $em->flush();
        $personId = $person->getPublicId();
        foreach (['', '.json', '.jsonld', '.md', '.vcf', '.jscontact.json'] as $suffix) {
            $client->request('GET', '/interest-person'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Music', $client->getResponse()->getContent(), $suffix);
            self::assertStringNotContainsString('PRIVATE_STORED_CANARY', $client->getResponse()->getContent(), $suffix);
            self::assertStringNotContainsString('INVALID_STORED_CANARY', $client->getResponse()->getContent(), $suffix);
            $client->request('GET', '/interest-company'.$suffix);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('ORGANIZATION_INTEREST_CANARY', $client->getResponse()->getContent(), $suffix);
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $stored = $em->getRepository(Profile::class)->findOneBy(['publicId' => $personId]);
        self::assertSame($publication, $stored->getPublishedData(), 'Reads filter a response copy without changing stored data.');
    }

    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2))]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $owner = (new User())->setEmail('interests-owner@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $em->persist($owner);
        $profiles = [];
        foreach ([[ProfileType::Person, 'per_interests', 'interest-person'], [ProfileType::Organization, 'org_interests', 'interest-company']] as [$type, $id, $handle]) {
            $profile = new Profile($id, $type, $handle);
            $draft = (new ProfileDraftFactory())->create($type, $handle, $type === ProfileType::Person ? 'Interest Person' : 'Interest Company');
            $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
            $profiles[] = $profile;
        }
        $em->flush();
        return [$client, $owner, ...$profiles];
    }

    private function save(KernelBrowser $client, array $boot, array $draft, string $action): array
    {
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => $action], ['HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState']]);
        self::assertResponseIsSuccessful();
        return $this->json($client);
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
