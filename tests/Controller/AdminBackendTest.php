<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AdminAuditEntry;
use App\Entity\AccountToken;
use App\Entity\ProfileVerification;
use App\Enum\AccountTokenType;
use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use App\Service\TwoFactorSecrets;
use App\Service\Totp;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminBackendTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('Requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $this->databasePath = tempnam(sys_get_temp_dir(), 'openprofile-admin-');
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

    public function testAdminRoutesArePrivateAndNormalUsersCannotAccessOrWrite(): void
    {
        [$client, $admin, $user, $id] = $this->fixture();
        $client->request('GET', '/admin');
        self::assertResponseRedirects('https://profiles.example/login');
        $client->loginUser($user);
        foreach (['/admin', '/admin/users', '/admin/users/'.$user->getId(), '/admin/profiles', '/admin/profiles/'.$id, '/admin/activity'] as $url) {
            $client->request('GET', $url); self::assertResponseStatusCodeSame(403);
        }
        $client->request('POST', '/admin/users/'.$user->getId(), ['action'=>'suspend','confirm'=>'1']);
        self::assertResponseStatusCodeSame(403);
        $this->loginAdmin($client, $admin);
        foreach (['/admin', '/admin/users', '/admin/users?q=sample-person', '/admin/profiles?type=person', '/admin/activity'] as $url) {
            $client->request('GET', $url); self::assertResponseIsSuccessful();
            self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control', ''));
        }
        $client->request('GET', '/admin');
        self::assertSelectorTextContains('h1', 'Dashboard.');
        self::assertSelectorTextContains('#performance-heading', 'Public responses');
        self::assertSelectorTextContains('.admin-performance', 'Cache hit rate');
        self::assertStringContainsString('Total accounts', $client->getResponse()->getContent());
        $client->request('POST', '/admin/users/'.$user->getId(), ['action'=>'suspend','confirm'=>'1','_token'=>'wrong']);
        self::assertResponseStatusCodeSame(403);
        $fresh = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->getId());
        self::assertFalse($fresh->isSuspended());
    }

    public function testAdminCorrectionsAlsoEnforceTheBioOnlyEmojiRule(): void
    {
        [$client, $admin, , $id] = $this->fixture();
        $this->loginAdmin($client, $admin);
        $url = '/admin/profiles/'.$id;
        $form = $client->request('GET', $url)->selectButton('Save draft corrections')->form();
        $form['fields[jobTitle]'] = 'Artist 🎨';
        $client->submit($form);
        self::assertResponseRedirects($url, 303);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('body', 'Emojis are only allowed in the bio.');
        $form = $crawler->selectButton('Save draft corrections')->form();
        self::assertSame('Original title', $form['fields[jobTitle]']->getValue());
        $form['fields[bio]'] = 'Artist 🎨';
        $client->submit($form);
        self::assertResponseRedirects($url, 303);
        $profile = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        self::assertSame('Artist 🎨', $profile->getDraftData()['bio']);
    }

    public function testAdministrativeDraftEditDoesNotPublishPrivateValuesAndIsAudited(): void
    {
        [$client, $admin, $user, $id] = $this->fixture();
        $this->loginAdmin($client, $admin);
        $url = '/admin/profiles/'.$id;
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Save draft corrections')->form();
        $form['fields[jobTitle]'] = 'Corrected title';
        $form['contacts[emails][0]'] = 'corrected-private@example.org';
        $client->submit($form);
        self::assertResponseRedirects($url, 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId'=>$id]);
        self::assertSame('Corrected title', $profile->getDraftData()['jobTitle']);
        self::assertSame('corrected-private@example.org', $profile->getDraftData()['emails'][0]['address']);
        self::assertFalse($profile->getDraftData()['emails'][0]['public']);
        self::assertSame('Original title', $profile->getPublishedData()['jobTitle']);
        self::assertArrayNotHasKey('emails', $profile->getPublishedData());
        $audit = $em->getRepository(AdminAuditEntry::class)->findOneBy(['action'=>'edit_draft']);
        self::assertSame(['jobTitle','emails'], $audit->getFields());
        $client->getCookieJar()->clear();
        $client->request('GET', '/sample-person.json');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('corrected-private@example.org', $client->getResponse()->getContent());
        self::assertStringNotContainsString('Corrected title', $client->getResponse()->getContent());
    }

    public function testUnpublishIsExplicitAndKeepsDraftAndId(): void
    {
        [$client, $admin, $user, $id] = $this->fixture();
        $this->loginAdmin($client, $admin);
        $url = '/admin/profiles/'.$id;
        $form = $client->request('GET', $url)->selectButton('Unpublish profile')->form();
        $form['confirm']->tick();
        $client->submit($form);
        self::assertResponseRedirects($url, 303);
        $profile = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Profile::class)->findOneBy(['publicId'=>$id]);
        self::assertFalse($profile->isPublished());
        self::assertSame('Original title', $profile->getDraftData()['jobTitle']);
        $client->getCookieJar()->clear();
        $client->request('GET', '/id/'.$id.'.json'); self::assertResponseStatusCodeSame(404);
    }

    public function testSuspensionInvalidatesExistingSessionAndReactivationNeedsNewLogin(): void
    {
        [$adminClient, $admin, $user] = $this->fixture();
        $adminId = $admin->getId();
        $userId = $user->getId();
        $url = '/admin/users/'.$userId;
        $loginUrl = 'https://profiles.example/login';

        // Authenticate before shutting down the first kernel. Its session and
        // cookie jar remain available to that browser when its kernel reboots.
        $this->loginAdmin($adminClient, $admin);
        $adminClient->request('GET', '/admin');
        self::assertSame(200, $adminClient->getResponse()->getStatusCode());
        self::ensureKernelShutdown();

        // Symfony's supported multi-client setup: separate kernels, separate
        // cookie jars, and the same file-backed fixture database. The static
        // WebTestCase response helpers would target only the last created client.
        $userClient = self::createClient([], ['HTTP_HOST'=>'profiles.example', 'HTTPS'=>'on']);
        $fresh = $userClient->getContainer()->get(EntityManagerInterface::class)->find(User::class, $userId);
        self::assertInstanceOf(User::class, $fresh);
        $userClient->loginUser($fresh);
        $userClient->request('GET', '/account');
        self::assertSame(200, $userClient->getResponse()->getStatusCode());

        $form = $adminClient->request('GET', $url)->selectButton('Suspend account')->form();
        $form['confirm']->tick();
        $adminClient->submit($form);
        self::assertSame(303, $adminClient->getResponse()->getStatusCode());
        self::assertSame($url, $adminClient->getResponse()->headers->get('Location'));
        $userClient->request('GET', '/account');
        self::assertTrue($userClient->getResponse()->isRedirect($loginUrl));

        // A protected administrator has no suspension action in the UI;
        // a direct POST without a valid form token must also be rejected.
        $crawler = $adminClient->request('GET', '/admin/users/'.$adminId);
        self::assertSame(200, $adminClient->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->selectButton('Suspend account'));
        $adminClient->request('POST', '/admin/users/'.$adminId, ['action'=>'suspend','confirm'=>'1']);
        self::assertSame(403, $adminClient->getResponse()->getStatusCode());

        $form = $adminClient->request('GET', $url)->selectButton('Reactivate account')->form();
        $form['confirm']->tick();
        $adminClient->submit($form);
        self::assertSame(303, $adminClient->getResponse()->getStatusCode());
        self::assertSame($url, $adminClient->getResponse()->headers->get('Location'));
        $userClient->request('GET', '/account');
        self::assertTrue($userClient->getResponse()->isRedirect($loginUrl));
        $fresh = $userClient->getContainer()->get(EntityManagerInterface::class)->find(User::class, $userId);
        self::assertInstanceOf(User::class, $fresh);
        self::assertFalse($fresh->isSuspended());
        $userClient->loginUser($fresh);
        $userClient->request('GET', '/account');
        self::assertSame(200, $userClient->getResponse()->getStatusCode());
    }

    public function testRoleChangesAreConsoleOnlyAndRevokeOldAuthentication(): void
    {
        [$client, $admin, $user] = $this->fixture();
        $command = self::getContainer()->get(\App\Command\AdminRoleCommand::class);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(0, $tester->execute(['email' => $user->getEmail()]));
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertSame(1, $user->getAuthVersion());
        self::assertSame(0, $tester->execute(['email' => $user->getEmail(), '--revoke' => true]));
        self::assertNotContains('ROLE_ADMIN', $user->getRoles());
        self::assertSame(2, $user->getAuthVersion());
        self::assertSame(2, self::getContainer()->get(EntityManagerInterface::class)->getRepository(AdminAuditEntry::class)->count([]));
    }

    public function testVisibilityChangesCanBeSavedAndExplicitlyPublished(): void
    {
        [$client, $admin, $user, $id] = $this->fixture();
        $this->loginAdmin($client, $admin);
        $url = '/admin/profiles/'.$id;
        $form = $client->request('GET', $url)->selectButton('Save draft corrections')->form();
        $form['visibility[jobTitle]'] = 'private';
        $form['visibility[firstName]'] = 'private';
        $form['contact_visibility[emails][0]'] = 'public';
        $form['contacts[emails][0]'] = 'published@example.org';
        $client->submit($form);
        self::assertResponseRedirects($url, 303);
        $profile = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        self::assertFalse($profile->getDraftData()['visibility']['jobTitle']);
        self::assertTrue($profile->getDraftData()['emails'][0]['public']);
        self::assertSame('Original title', $profile->getPublishedData()['jobTitle']);
        self::assertArrayNotHasKey('emails', $profile->getPublishedData());

        $form = $client->request('GET', $url)->selectButton('Save & publish')->form();
        $client->submit($form);
        self::assertResponseStatusCodeSame(400);
        $form = $client->request('GET', $url)->selectButton('Save & publish')->form();
        $form['confirm_publish']->tick();
        $form['fields[bio]'] = 'Never expose this private biography.';
        $form['visibility[bio]'] = 'private';
        $client->submit($form);
        self::assertResponseRedirects($url, 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        self::assertArrayNotHasKey('jobTitle', $profile->getPublishedData());
        self::assertArrayNotHasKey('bio', $profile->getPublishedData());
        self::assertSame('', $profile->getPublishedData()['firstName']);
        self::assertSame('published@example.org', $profile->getPublishedData()['emails'][0]['address']);
        self::assertNotNull($em->getRepository(AdminAuditEntry::class)->findOneBy(['action' => 'publish_profile']));
        $client->getCookieJar()->clear();
        foreach (['/sample-person.json', '/id/'.$id.'.json', '/sample-person.md', '/sample-person.vcf'] as $publicUrl) {
            $client->request('GET', $publicUrl);
            self::assertResponseIsSuccessful();
            $body = $client->getResponse()->getContent();
            self::assertStringContainsString('published@example.org', $body);
            self::assertStringNotContainsString('Original title', $body);
            self::assertStringNotContainsString('Never expose this private biography.', $body);
        }
    }

    public function testDeleteProfileRetainsReservedAddressButRemovesContentAndProofs(): void
    {
        [$client, $admin, $user, $id] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        $proof = new ProfileVerification($profile, 'github', 'test-subject');
        $em->persist($proof); $em->flush();
        $this->loginAdmin($client, $admin);
        $url = '/admin/profiles/'.$id;
        $form = $client->request('GET', $url)->selectButton('Delete profile permanently')->form();
        $form['confirm_handle'] = 'wrong';
        $client->submit($form); self::assertResponseStatusCodeSame(400);
        $form = $client->request('GET', $url)->selectButton('Delete profile permanently')->form();
        $form['confirm_handle'] = 'sample-person';
        $client->submit($form); self::assertResponseRedirects($url, 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => $id]);
        self::assertTrue($profile->isDeleted());
        self::assertSame([], $profile->getDraftData());
        self::assertNull($profile->getPublishedData());
        self::assertCount(0, $profile->getMemberships());
        self::assertSame(0, $em->getRepository(ProfileVerification::class)->count(['profile' => $profile]));
        self::assertFalse($em->getRepository(Profile::class)->isHandleAvailable('sample-person'));
        self::assertNotNull($em->find(User::class, $user->getId()));
        $client->getCookieJar()->clear();
        foreach (['/sample-person.json', '/id/'.$id.'.json', '/sample-person.qr'] as $publicUrl) {
            $client->request('GET', $publicUrl); self::assertResponseStatusCodeSame(404);
        }
    }

    public function testDeleteAccountErasesSoleOwnedProfilesAndPreservesSharedOrganization(): void
    {
        [$client, $admin, $user, $id] = $this->fixture();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $org = $this->organization($em, 'shared-company', $user, $admin, MembershipRole::Owner);
        $orgId = $org->getPublicId();
        $userId = $user->getId();
        $em->persist(new AccountToken($user, AccountTokenType::ResetPassword, hash('sha256','test-only'), new \DateTimeImmutable('+1 hour')));
        $em->flush();
        $this->loginAdmin($client, $admin);
        $url = '/admin/users/'.$userId;
        $crawler = $client->request('GET', $url);
        self::assertSelectorTextContains('.admin-moderation', 'Profiles to retain');
        $form = $crawler->selectButton('Delete account permanently')->form();
        $form['confirm_email'] = 'ordinary@example.org';
        $client->submit($form); self::assertResponseRedirects('/admin/users', 303);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertNull($em->find(User::class, $userId));
        self::assertSame(0, $em->getRepository(AccountToken::class)->count([]));
        self::assertTrue($em->getRepository(Profile::class)->findOneBy(['publicId'=>$id])->isDeleted());
        $org = $em->getRepository(Profile::class)->findOneBy(['publicId'=>$orgId]);
        self::assertTrue($org->isPublished());
        self::assertCount(1, $org->getMemberships());
        self::assertSame($admin->getId(), $org->getMemberships()->first()->getUser()->getId());
        self::assertNotNull($em->getRepository(AdminAuditEntry::class)->findOneBy(['action'=>'delete_account']));
        $client->request('GET', $url); self::assertResponseStatusCodeSame(404);
    }

    public function testAccountDeletionBlockedWhenAnotherMemberWouldLoseTheOnlyOwner(): void
    {
        [$client, $admin, $user, $id] = $this->fixture();
        $this->loginAdmin($client, $admin);
        $url = '/admin/users/'.$user->getId();
        $old = $client->request('GET', $url)->selectButton('Delete account permanently')->form();
        $old['confirm_email'] = $user->getEmail();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->organization($em, 'blocked-company', $em->find(User::class, $user->getId()), $em->find(User::class, $admin->getId()), MembershipRole::Editor);
        $em->flush();
        $client->submit($old); self::assertResponseRedirects($url, 303);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.admin-moderation', 'Profiles blocking deletion');
        self::assertCount(0, $crawler->selectButton('Delete account permanently'));
        self::assertNotNull(self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->getId()));
        $client->request('GET', '/admin/users/'.$admin->getId());
        self::assertSelectorNotExists('input[name="confirm_email"]');
    }

    private function organization(EntityManagerInterface $em, string $handle, User $owner, User $other, MembershipRole $otherRole): Profile
    {
        $profile = new Profile('org_'.str_replace('-', '_', $handle), ProfileType::Organization, $handle);
        $draft = self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Organization, $handle, 'Shared Company');
        $profile->setDraftData($draft);
        $profile->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
        $em->persist($profile);
        $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        $em->persist(new ProfileMembership($other, $profile, $otherRole));
        return $profile;
    }

    private const ADMIN_RECOVERY = '0123-4567-89AB-CDEF-0123-4567';

    private function loginAdmin(KernelBrowser $client, User $admin): void
    {
        $client->loginUser($admin);
        $client->request('GET', '/admin');
        self::assertSame('/account/two-factor/challenge', $client->getResponse()->headers->get('Location'));
        $crawler = $client->followRedirect();
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $client->submit($crawler->filter('#mfa-challenge')->form(['code'=>self::ADMIN_RECOVERY]));
        self::assertSame('/admin', $client->getResponse()->headers->get('Location'));
    }

    private function fixture(): array
    {
        $client = self::createClient([], ['HTTP_HOST'=>'profiles.example', 'HTTPS'=>'on', 'REMOTE_ADDR'=>'2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::1']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $admin = (new User())->setEmail('admin@example.org')->setVerified(true)->setRoles(['ROLE_ADMIN']);
        $user = (new User())->setEmail('ordinary@example.org')->setVerified(true);
        foreach ([$admin,$user] as $account) { $account->setPassword($hasher->hashPassword($account, 'test-only-password-123')); $em->persist($account); }
        $id = 'per_admin_sample';
        $profile = new Profile($id, ProfileType::Person, 'sample-person');
        $draft = self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person, 'sample-person', 'Sample Person');
        $draft['jobTitle'] = 'Original title';
        $draft['visibility']['jobTitle'] = true;
        $draft['emails'][0]['address'] = 'private@example.org';
        $draft['emails'][0]['public'] = false;
        $profile->setDraftData($draft);
        $profile->setPublishedData(self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft));
        $em->persist($profile);
        $em->persist(new ProfileMembership($user, $profile, MembershipRole::Owner));
        $em->flush();
        $secrets = self::getContainer()->get(TwoFactorSecrets::class);
        $admin->enableTwoFactor($secrets->encrypt($admin->getId(), (new Totp())->generateSecret()), [$secrets->recoveryHash($admin->getId(), self::ADMIN_RECOVERY)], 0);
        $em->flush();
        return [$client,$admin,$user,$id];
    }
}
