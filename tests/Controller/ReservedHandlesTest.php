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

final class ReservedHandlesTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        }
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-handles-');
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

    public function testRegistrationAndWorkspaceReceiveTheSameNonceProtectedPolicyAsTheServer(): void
    {
        [$client, $owner] = $this->fixture();
        $expected = self::getContainer()->get(HandlePolicy::class)->reservedNames();
        $client->request('GET', '/register');
        self::assertResponseIsSuccessful();
        $this->assertBrowserPolicy($client, $expected);

        $client->loginUser($owner);
        foreach (['/editor', '/profile-id', '/formats', '/card'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            $this->assertBrowserPolicy($client, $expected);
        }
    }

    public function testRegistrationRejectsReservedNamesWithoutCreatingAnAccount(): void
    {
        $client = $this->emptyDatabase();
        foreach (['openprofile', 'team', 'contact', 'official', 'editor', 'wallet', 'mcp'] as $name) {
            $crawler = $client->request('GET', '/register?username='.$name);
            self::assertResponseIsSuccessful();
            $client->submit($crawler->filter('form')->form([
                'registration[handle]' => $name,
                'registration[email]' => $name.'@example.org',
                'registration[plainPassword]' => 'Long test password 2026!',
            ]));
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('form', 'This username is reserved for OpenProfile.');
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(0, $em->getRepository(User::class)->count([]));
        self::assertSame(0, $em->getRepository(Profile::class)->count([]));
    }

    public function testOrganizationCreationAndRenamingCannotBypassThePolicy(): void
    {
        [$client, $owner, $profile] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/editor');
        $boot = $this->inlineJson($client, '__OPENPROFILE_BOOTSTRAP__');
        foreach (['openprofile', 'wallet'] as $name) {
            $client->jsonRequest('POST', $boot['api']['organizationCreate'], ['name' => 'Test company', 'handle' => $name], [
                'HTTP_X_CSRF_TOKEN' => $boot['csrf']['organizationCreate'],
            ]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('This username is reserved for OpenProfile.', $this->responseJson($client)['error']);
        }
        $draft = $profile->getDraftData();
        $draft['handle'] = 'contact';
        $draft['currentHandle'] = 'contact';
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'currentHandle' => 'contact'], [
            'HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState'],
        ]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('This username is reserved for OpenProfile.', $this->responseJson($client)['error']);

        // Reservations are exact names, not a substring or prefix filter.
        unset($draft['currentHandle']);
        $draft['handle'] = 'official-fan';
        $this->save($client, $boot, $draft);
        self::assertResponseIsSuccessful();
        self::assertSame('official-fan', $this->responseJson($client)['handle']);
        self::assertSame(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Profile::class)->count([]));
    }

    public function testExistingReservedHandleRemainsEditableButCannotBeReclaimedAfterRenaming(): void
    {
        [$client, $owner, $profile] = $this->fixture('team');
        $client->loginUser($owner);
        $client->request('GET', '/editor');
        $boot = $this->inlineJson($client, '__OPENPROFILE_BOOTSTRAP__');
        $draft = $profile->getDraftData();
        $draft['firstName'] = 'Updated';
        $this->save($client, $boot, $draft, 'publish');
        self::assertResponseIsSuccessful();
        self::assertSame('team', $this->responseJson($client)['handle']);
        $client->request('GET', '/team');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.card-name', 'Updated');

        $draft['handle'] = 'official';
        $this->save($client, $boot, $draft);
        self::assertResponseStatusCodeSame(400);

        $draft['handle'] = 'team-member';
        $this->save($client, $boot, $draft, 'publish');
        self::assertResponseIsSuccessful();
        self::assertSame('team-member', $this->responseJson($client)['handle']);
        $draft['handle'] = 'team';
        $this->save($client, $boot, $draft);
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', '/team');
        self::assertResponseRedirects('/team-member', 301);
    }

    private function emptyDatabase(): KernelBrowser
    {
        $client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        return $client;
    }

    private function fixture(string $handle = 'handle-owner'): array
    {
        $client = $this->emptyDatabase();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = (new User())->setEmail('handles-owner@example.org')->setPassword('unused-test-password-hash')->setVerified(true);
        $profile = new Profile('per_reserved_handle_test', ProfileType::Person, $handle);
        $draft = self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person, $handle, 'Original Name');
        $profile->setDraftData($draft)->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
        $em->persist($owner);
        $em->persist($profile);
        $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        $em->flush();
        return [$client, $owner, $profile];
    }

    private function assertBrowserPolicy(KernelBrowser $client, array $expected): void
    {
        self::assertSame($expected, $this->inlineJson($client, 'OpenProfileReservedHandles'));
        $scripts = $client->getCrawler()->filter('script')->reduce(static fn ($node) => str_contains($node->text(), 'window.OpenProfileReservedHandles'));
        self::assertSame(1, $scripts->count());
        $nonce = $scripts->attr('nonce');
        self::assertNotEmpty($nonce);
        self::assertStringContainsString("'nonce-".$nonce."'", $client->getResponse()->headers->get('Content-Security-Policy', ''));
    }

    private function inlineJson(KernelBrowser $client, string $global): array
    {
        self::assertSame(1, preg_match('/window\\.'.preg_quote($global, '/')." = JSON\\.parse\\('([^']*)'\\);/", $client->getResponse()->getContent(), $match));
        $escaped = preg_replace('/\\\\x([0-9a-fA-F]{2})/', '\\u00$1', $match[1]);
        $json = json_decode('"'.$escaped.'"', true, 512, JSON_THROW_ON_ERROR);
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function responseJson(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function save(KernelBrowser $client, array $boot, array $draft, string $action = 'preserve'): void
    {
        $client->jsonRequest('PUT', $boot['api']['sync'], ['draft' => $draft, 'publicationAction' => $action], [
            'HTTP_X_CSRF_TOKEN' => $boot['csrf']['profileState'],
        ]);
    }
}
