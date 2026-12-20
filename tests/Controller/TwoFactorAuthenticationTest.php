<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccountToken;
use App\Entity\User;
use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Enum\AccountTokenType;
use App\Enum\ProfileType;
use App\Enum\MembershipRole;
use App\Service\ProfileDraftFactory;
use App\Service\Totp;
use App\Service\TwoFactorSecrets;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class TwoFactorAuthenticationTest extends WebTestCase
{
    private const PASSWORD = 'mfa-test-password-2026';
    private const RECOVERY = '0123-4567-89AB-CDEF-0123-4567';
    private const RECOVERY2 = 'FEDC-BA98-7654-3210-FEDC-BA98';
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('Requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $this->databasePath = tempnam(sys_get_temp_dir(), 'openprofile-mfa-');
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

    public function testOptionalEnrollmentRequiresPasswordAndCodeThenShowsRecoveryOnce(): void
    {
        [$client, $user] = $this->fixture();
        $id = $user->getId();
        $client->loginUser($user);
        $overview = $client->request('GET', '/account/two-factor');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#settings-mfa-title', 'Two-factor authentication');
        self::assertSelectorNotExists('.mfa-qr, .mfa-key');
        $crawler = $client->click($overview->filter('.settings-mfa-actions a[href="/account/two-factor/manage"]')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control', ''));
        $secret = trim($crawler->filter('.mfa-key')->text());
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        self::assertStringStartsWith('data:image/svg+xml;base64,', $crawler->filter('.mfa-qr img')->attr('src'));
        $code = (new Totp())->code($secret, intdiv(time(),30));
        $client->submit($crawler->filter('#mfa-enable')->form(['current_password'=>'wrong', 'code'=>$code]));
        self::assertResponseIsSuccessful();
        self::assertFalse($this->fresh($id)->isTwoFactorEnabled());
        $crawler = $client->request('GET', '/account/two-factor/manage');
        $secret = trim($crawler->filter('.mfa-key')->text());
        $code = (new Totp())->code($secret, intdiv(time(),30));
        $crawler = $client->submit($crawler->filter('#mfa-enable')->form(['current_password'=>self::PASSWORD,'code'=>$code]));
        self::assertResponseIsSuccessful();
        self::assertCount(10, $crawler->filter('#mfa-recovery-codes li'));
        $codes = $crawler->filter('#mfa-recovery-codes code')->each(static fn($node)=>trim($node->text()));
        $fresh = $this->fresh($id);
        self::assertTrue($fresh->isTwoFactorEnabled());
        self::assertSame(1, $fresh->getAuthVersion());
        self::assertStringNotContainsString($secret, $fresh->getTwoFactorSecret());
        self::assertCount(10, $fresh->getTwoFactorRecoveryHashes());
        $serialized = serialize($fresh);
        self::assertStringNotContainsString($fresh->getTwoFactorSecret(), $serialized);
        foreach ($fresh->getTwoFactorRecoveryHashes() as $hash) self::assertStringNotContainsString($hash, $serialized);
        foreach ($codes as $plain) self::assertNotContains($plain, $fresh->getTwoFactorRecoveryHashes());
        $client->request('GET', '/account/two-factor/manage');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#mfa-recovery-codes');
        self::assertStringNotContainsString($secret, $client->getResponse()->getContent());
    }

    public function testAdminEnrollmentIsRequiredAndCannotBeBypassedViaDirectPost(): void
    {
        [$client, $user] = $this->fixture(admin:true);
        $client->loginUser($user);
        $client->request('GET', '/admin');
        self::assertResponseRedirects('/account/two-factor/manage', 303);
        $client->request('POST', '/admin/users/'.$user->getId(), ['action'=>'suspend','confirm'=>'1']);
        self::assertResponseRedirects('/account/two-factor/manage', 303);
        $client->request('GET', '/account/two-factor/manage');
        self::assertSelectorTextContains('.mfa-panel', 'required for administration');
    }

    public function testPasswordLoginCannotAccessWorkspaceApiOrAdminUntilFactorAndRecoveryIsOneUse(): void
    {
        [$client, $user] = $this->fixture(admin:true, enabled:true);
        $id = $user->getId();
        $this->signIn($client, $user->getEmail());
        $client->request('GET', '/account');
        self::assertResponseRedirects('/account/two-factor/challenge', 303);
        $client->request('PUT', '/api/profiles/per_mfa_test/state', [], [], ['CONTENT_TYPE'=>'application/json'], '{}');
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('two_factor_required', $client->getResponse()->getContent());
        $client->request('GET', '/admin');
        self::assertResponseRedirects('/account/two-factor/challenge', 303);
        $client->request('POST', '/account/two-factor/challenge', ['_token'=>'bad','code'=>self::RECOVERY]);
        self::assertResponseStatusCodeSame(403);
        $this->challenge($client, self::RECOVERY);
        self::assertResponseRedirects('/admin', 303);
        self::assertCount(1, $this->fresh($id)->getTwoFactorRecoveryHashes());
        $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/account/two-factor/manage');
        self::assertSelectorNotExists('#mfa-disable');
        $manager = self::getContainer()->get(\App\Service\TwoFactorManager::class);
        self::assertFalse($manager->disable($this->fresh($id), self::PASSWORD, self::RECOVERY2));
        $client->request('POST', '/account/two-factor/manage', ['action'=>'disable', '_token'=>'bad', 'code'=>self::RECOVERY2, 'current_password'=>self::PASSWORD]);
        self::assertResponseStatusCodeSame(403);
        $client->getCookieJar()->clear();
        $this->signIn($client, $user->getEmail());
        $this->challenge($client, self::RECOVERY);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.form-alert', 'already used');
        $this->challenge($client, self::RECOVERY2);
        self::assertResponseRedirects('/app', 303);
        self::assertCount(0, $this->fresh($id)->getTwoFactorRecoveryHashes());
    }

    public function testTotpReplayAndRecoveryRegenerationAndDisable(): void
    {
        [$client, $user, $secret] = $this->fixture(enabled:true);
        $id = $user->getId();
        $email = $user->getEmail();
        $this->signIn($client, $email);
        $code = (new Totp())->code($secret, intdiv(time(),30));
        $this->challenge($client, $code);
        self::assertResponseRedirects('/app', 303);
        $client->getCookieJar()->clear();
        $this->signIn($client, $email);
        $this->challenge($client, $code);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.form-alert', 'already used');
        $this->challenge($client, self::RECOVERY);
        self::assertResponseRedirects('/app', 303);
        $crawler = $client->request('GET', '/account/two-factor/manage');
        $crawler = $client->submit($crawler->filter('#mfa-regenerate')->form(['current_password'=>self::PASSWORD, 'code'=>self::RECOVERY2]));
        self::assertResponseIsSuccessful();
        $newCode = trim($crawler->filter('#mfa-recovery-codes code')->first()->text());
        self::assertCount(10, $this->fresh($id)->getTwoFactorRecoveryHashes());
        $crawler = $client->request('GET', '/account/two-factor/manage');
        $client->submit($crawler->filter('#mfa-disable')->form(['current_password'=>self::PASSWORD, 'code'=>$newCode]));
        self::assertResponseRedirects('/account/two-factor', 303);
        self::assertFalse($this->fresh($id)->isTwoFactorEnabled());
        self::assertCount(0, $this->fresh($id)->getTwoFactorRecoveryHashes());
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.settings-current-email strong', 'Not enabled');
    }

    public function testPasswordResetKeepsSecondFactorAndRememberMeDoesNotBypass(): void
    {
        [$client, $user] = $this->fixture(enabled:true);
        $id = $user->getId();
        $email = $user->getEmail();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new AccountToken($user, AccountTokenType::ResetPassword, hash('sha256','mfa-reset-test'), new \DateTimeImmutable('+1 hour')));
        $em->flush();
        $crawler = $client->request('GET', '/reset-password/mfa-reset-test');
        self::assertSelectorNotExists('script[data-openprofile-analytics], script[src*="plausible.io"]');
        self::assertStringNotContainsString('plausible.io', $client->getResponse()->headers->get('Content-Security-Policy'));
        $new = 'different-password-2026';
        $client->submit($crawler->filter('form')->form(['password_reset[plainPassword]'=>$new]));
        self::assertResponseRedirects('/login');
        self::assertTrue($this->fresh($id)->isTwoFactorEnabled());
        $this->signIn($client, $email, $new, true);
        $client->request('GET', '/account');
        self::assertResponseRedirects('/account/two-factor/challenge',303);
        // Remove the Symfony session cookie but preserve the remember-me cookie.
        $remember = null;
        foreach ($client->getCookieJar()->all() as $cookie) {
            if ($cookie->getName() === 'REMEMBERME') $remember = $cookie;
        }
        self::assertNotNull($remember);
        $client->getCookieJar()->clear();
        $client->getCookieJar()->set($remember);
        $client->request('GET', '/account');
        self::assertResponseRedirects('/account/two-factor/challenge',303);
        $client->followRedirect();
        self::assertSelectorTextContains('.mfa-panel', 'Sign in again.');
        self::assertSelectorNotExists('#mfa-challenge');
    }

    public function testSecondFactorAttemptsAreRateLimitedAcrossRequests(): void
    {
        [$client, $user] = $this->fixture(enabled:true);
        $this->signIn($client, $user->getEmail());
        for ($i = 0; $i < 5; ++$i) {
            $this->challenge($client, 'not-a-valid-code');
            self::assertResponseIsSuccessful();
        }
        $this->challenge($client, self::RECOVERY);
        self::assertResponseStatusCodeSame(429);
        self::assertCount(2, $this->fresh($user->getId())->getTwoFactorRecoveryHashes());
    }

    private function fixture(bool $admin = false, bool $enabled = false): array
    {
        $client = self::createClient([], ['HTTP_HOST'=>'profiles.example','HTTPS'=>'on','REMOTE_ADDR'=>'2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::1']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000,99999999)]);
        $user = (new User())->setEmail('mfa-'.bin2hex(random_bytes(5)).'@example.org')->setVerified(true);
        if ($admin) $user->setRoles(['ROLE_ADMIN']);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user,self::PASSWORD));
        $profile = new Profile('per_mfa_test', ProfileType::Person, 'mfa-test');
        $profile->setDraftData(self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person,'mfa-test'));
        $em->persist($user); $em->persist($profile); $em->persist(new ProfileMembership($user,$profile,MembershipRole::Owner)); $em->flush();
        $secret = (new Totp())->generateSecret();
        if ($enabled) {
            $keys = self::getContainer()->get(TwoFactorSecrets::class);
            $user->enableTwoFactor($keys->encrypt($user->getId(),$secret), [$keys->recoveryHash($user->getId(), self::RECOVERY),$keys->recoveryHash($user->getId(),self::RECOVERY2)],0);
            $em->flush();
        }
        return [$client,$user,$secret];
    }
    private function fresh(int $id): User { return self::getContainer()->get(EntityManagerInterface::class)->find(User::class,$id); }
    private function signIn(KernelBrowser $client, string $email, string $password = self::PASSWORD, bool $remember = false): void
    {
        $crawler = $client->request('GET','/login');
        $form = $crawler->filter('form[action="/login"]')->form(['email'=>$email,'password'=>$password]);
        if ($remember) $form['_remember_me']->tick();
        $client->submit($form);
        self::assertTrue($client->getResponse()->isRedirect());
    }
    private function challenge(KernelBrowser $client, string $code): void
    {
        $crawler = $client->request('GET','/account/two-factor/challenge');
        self::assertSelectorNotExists('script[data-openprofile-analytics], script[src*="plausible.io"]');
        self::assertStringNotContainsString('plausible.io', $client->getResponse()->headers->get('Content-Security-Policy'));
        $client->submit($crawler->filter('#mfa-challenge')->form(['code'=>$code]));
    }
}
