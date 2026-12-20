<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccountToken;
use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\AccountTokenType;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Repository\AccountTokenRepository;
use App\Repository\UserRepository;
use App\Service\AccountTokenManager;
use App\Service\AccountRequestLimiter;
use App\Service\ProfileDraftFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class AccountSecurityTest extends WebTestCase
{
    private const ORIGINAL_PASSWORD = 'Original password 123';
    private const NEW_PASSWORD = 'Recovered password 123';
    private ?string $databasePath = null;
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('The isolated account security tests require pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-auth-');
        if ($path === false) throw new \RuntimeException('Could not create the isolated test database.');
        $this->databasePath = $path;
        foreach ([
            'DATABASE_URL' => 'sqlite:///'.$path,
            'APP_BASE_URL' => 'https://profiles.example',
            'MAILER_DSN' => 'null://null',
            'MAILER_FROM' => 'portal@profiles.example',
            'OPENPROFILE_SUPPORT_EMAIL' => 'help@profiles.example',
            'OPENPROFILE_INSTANCE_NAME' => 'Profile Directory',
        ] as $key => $value) {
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

    public function testResetEmailUsesConfiguredOriginUnderAnUntrustedHost(): void
    {
        $client = $this->client('attacker.example');
        $user = $this->fixture();
        $crawler = $client->request('GET', '/forgot-password');
        $client->submit($crawler->filter('form')->form(['email' => $user->getEmail()]));
        self::assertResponseRedirects('/login');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertSame('portal@profiles.example', $email->getFrom()[0]->getAddress());
        self::assertSame('Profile Directory', $email->getFrom()[0]->getName());
        self::assertEmailHtmlBodyContains($email, 'https://profiles.example/reset-password/');
        self::assertEmailHtmlBodyNotContains($email, 'attacker.example');
        self::assertEmailHtmlBodyNotContains($email, 'credentialFingerprint');
        self::assertEmailHtmlBodyNotContains($email, $user->getPassword());
    }

    public function testVerificationEmailPreservesConfiguredPortAndBasePathAndRestoresRouterContext(): void
    {
        $this->client('attacker.example');
        $user = $this->fixture();
        $urls = self::getContainer()->get(UrlGeneratorInterface::class);
        $context = $urls->getContext();
        $context->setHost('attacker.example');
        $context->setBaseUrl('/untrusted-prefix');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(static function (TemplatedEmail $email): bool {
            self::assertStringStartsWith('https://profiles.example:8443/openprofile/verify-email/', $email->getContext()['url']);
            self::assertSame('support@example.org', $email->getFrom()[0]->getAddress());
            self::assertSame('Custom Sender', $email->getFrom()[0]->getName());
            return true;
        }));
        $manager = new AccountTokenManager(
            self::getContainer()->get(EntityManagerInterface::class),
            self::getContainer()->get(AccountTokenRepository::class),
            $mailer,
            $urls,
            'Custom Sender <support@example.org>',
            'https://profiles.example:8443/openprofile/',
            'Profile Directory',
        );
        $manager->sendEmailVerification($user);
        self::assertSame($context, $urls->getContext());
        self::assertSame('attacker.example', $urls->getContext()->getHost());
        self::assertSame('/untrusted-prefix', $urls->getContext()->getBaseUrl());
    }

    public function testAccountPasswordChangeRevokesPendingResetAndEmailChangeLinks(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $this->token($user, AccountTokenType::ResetPassword, 'old-reset-capability');
        $this->token($user, AccountTokenType::VerifyEmail, 'old-email-capability', ['email' => 'attacker@example.net']);
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account/password');
        $client->submit($crawler->filter('#settings-password-form')->form([
            'current_password' => self::ORIGINAL_PASSWORD,
            'new_password' => self::NEW_PASSWORD,
            'confirm_password' => self::NEW_PASSWORD,
        ]));
        self::assertResponseRedirects('/account/password');
        $client->request('GET', '/reset-password/old-reset-capability');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/verify-email/old-email-capability');
        self::assertResponseStatusCodeSame(404);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'attacker@example.net']));
        $this->assertPassword($user->getEmail(), self::NEW_PASSWORD);
    }

    public function testPasswordFormIsOnlyAcceptedOnThePasswordPage(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $client->loginUser($user);
        $page = $client->request('GET', '/account/password');
        $form = $page->filter('#settings-password-form')->form([
            'current_password' => self::ORIGINAL_PASSWORD,
            'new_password' => self::NEW_PASSWORD,
            'confirm_password' => self::NEW_PASSWORD,
        ]);
        $client->request('POST', '/account', $form->getPhpValues());
        self::assertResponseRedirects('/account');
        $client->followRedirect();
        self::assertSelectorExists('#settings-email-form');
        self::assertSelectorExists('.form-alert.error');
        $this->assertPassword($user->getEmail(), self::ORIGINAL_PASSWORD);
    }

    public function testPasswordRecoveryRevokesPendingEmailChangeAndCannotBeReplayed(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $this->token($user, AccountTokenType::ResetPassword, 'recovery-capability');
        $this->token($user, AccountTokenType::VerifyEmail, 'pending-attacker-email', ['email' => 'attacker@example.net']);
        $this->resetPassword($client, 'recovery-capability');
        $client->request('GET', '/verify-email/pending-attacker-email');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/reset-password/recovery-capability');
        self::assertResponseStatusCodeSame(404);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'attacker@example.net']));
        $this->assertPassword($user->getEmail(), self::NEW_PASSWORD);
    }

    public function testEmailChangeRevokesResetLinksSentToTheOldMailbox(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $this->token($user, AccountTokenType::ResetPassword, 'old-mailbox-reset');
        $this->token($user, AccountTokenType::VerifyEmail, 'new-mailbox-confirmation', ['email' => 'new-mailbox@example.net']);
        $client->request('GET', '/verify-email/new-mailbox-confirmation');
        self::assertResponseRedirects('/login');
        self::assertNotNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'new-mailbox@example.net']));
        $client->request('GET', '/reset-password/old-mailbox-reset');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/verify-email/new-mailbox-confirmation');
        self::assertResponseStatusCodeSame(404);
    }

    public function testPreviouslyLoadedCapabilityCannotBeClaimedTwice(): void
    {
        $this->client();
        $user = $this->fixture();
        $token = $this->token($user, AccountTokenType::ResetPassword, 'one-time-capability');
        $staleCopy = clone $token;
        $tokens = self::getContainer()->get(AccountTokenRepository::class);
        self::assertTrue($tokens->consumeIfUsable($token));
        self::assertTrue($staleCopy->isUsable());
        self::assertFalse($tokens->consumeIfUsable($staleCopy));
    }

    public function testTokensRequireCurrentCredentialsAndRejectLegacyUnboundCapabilities(): void
    {
        $this->client();
        $user = $this->fixture();
        $token = $this->token($user, AccountTokenType::ResetPassword, 'bound-capability');
        self::assertTrue($token->isUsable());
        $user->setPassword('different-password-hash');
        self::assertFalse($token->isUsable());
        $legacy = $this->token($user, AccountTokenType::VerifyEmail, 'legacy-capability');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('UPDATE account_token SET payload = NULL WHERE id = ?', [$legacy->getId()]);
        $em->clear();
        self::assertNull(self::getContainer()->get(AccountTokenRepository::class)->findUsable('legacy-capability', AccountTokenType::VerifyEmail));
    }

    public function testResetMailIsLimitedPerRecipientAcrossDifferentSourceAddresses(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        for ($request = 0; $request < 4; ++$request) {
            $client->setServerParameter('REMOTE_ADDR', '2001:db8:'.bin2hex(random_bytes(2)).'::1');
            $crawler = $client->request('GET', '/forgot-password');
            $client->submit($crawler->filter('form')->form(['email' => $user->getEmail()]));
            self::assertResponseRedirects('/login');
            self::assertEmailCount($request < 3 ? 1 : 0);
        }
        // An unknown address receives the same status and generic response.
        $crawler = $client->request('GET', '/forgot-password');
        $client->submit($crawler->filter('form')->form(['email' => 'unknown-'.bin2hex(random_bytes(8)).'@example.org']));
        self::assertResponseRedirects('/login');
        self::assertEmailCount(0);
    }

    public function testCurrentPasswordAttemptsAreLimitedPerAccountAcrossSourceAddresses(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account/password');
        $csrf = $crawler->filter('#settings-password-form input[name="_token"]')->attr('value');
        for ($request = 0; $request < 6; ++$request) {
            $client->setServerParameter('REMOTE_ADDR', '2001:db8:'.bin2hex(random_bytes(2)).'::2');
            $client->request('POST', '/account/password', [
                'action' => 'password', '_token' => $csrf,
                'current_password' => $request === 5 ? self::ORIGINAL_PASSWORD : 'wrong password',
                'new_password' => self::NEW_PASSWORD, 'confirm_password' => self::NEW_PASSWORD,
            ]);
            self::assertResponseStatusCodeSame($request < 5 ? 302 : 429);
        }
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        $this->assertPassword($user->getEmail(), self::ORIGINAL_PASSWORD);
    }

    public function testRegistrationFloodIsLimitedAndInvalidCsrfCannotSpendCreationQuota(): void
    {
        $client = $this->client();
        $this->fixture();
        for ($request = 0; $request < 6; ++$request) {
            $client->request('POST', '/register', []);
            self::assertResponseIsSuccessful();
        }
        self::assertSame(1, self::getContainer()->get(UserRepository::class)->count([]));
        for ($request = 0; $request < 6; ++$request) {
            $crawler = $client->request('GET', '/register');
            $identifier = 'rate-'.bin2hex(random_bytes(8));
            $client->submit($crawler->filter('form')->form([
                'registration[handle]' => $identifier,
                'registration[email]' => $identifier.'@example.org',
                'registration[plainPassword]' => self::ORIGINAL_PASSWORD,
            ]));
            self::assertResponseStatusCodeSame($request < 5 ? 302 : 429);
        }
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        self::assertSame(6, self::getContainer()->get(UserRepository::class)->count([]));
    }

    public function testMailFloodToDifferentRecipientsIsLimitedBySourceAddress(): void
    {
        $this->client();
        $limiter = self::getContainer()->get(AccountRequestLimiter::class);
        $request = Request::create('/forgot-password', 'POST', [], [], [], ['REMOTE_ADDR' => '2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::3']);
        for ($attempt = 0; $attempt < 11; ++$attempt) {
            self::assertSame($attempt < 10, $limiter->allowEmail($request, 'recipient-'.bin2hex(random_bytes(8)).'@example.org'));
        }
    }

    public function testAccountOffersResendOnlyUntilTheCurrentAddressIsConfirmed(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $user->setVerified(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($user);
        $client->request('POST', '/account', ['action' => 'resend-verification', '_token' => 'invalid']);
        self::assertResponseRedirects('/account');
        self::assertEmailCount(0);

        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.form-alert.error', 'The form expired.');
        self::assertSelectorTextSame('.settings-current-email strong', $user->getEmail());
        self::assertSelectorTextSame('.settings-current-email strong + form button', 'Resend confirmation email');
        $form = $crawler->selectButton('Resend confirmation email')->form();
        $client->submit($form);
        self::assertResponseRedirects('/account');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailAddressContains($email, 'To', $user->getEmail());
        self::assertSame(1, preg_match('~href="https://profiles\.example(/verify-email/[^"]+)"~', $email->getHtmlBody(), $link));
        $client->followRedirect();
        self::assertSelectorTextContains('.form-alert.success', 'A fresh confirmation link has been sent.');
        $client->request('GET', $link[1]);
        self::assertResponseRedirects('/login');
        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="action"][value="resend-verification"]');
        self::assertSelectorExists('#settings-email-form');
        $client->submit($form);
        self::assertEmailCount(0);
    }

    public function testResendingVerificationMailIsLimited(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $user->setVerified(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $client->submit($crawler->selectButton('Resend confirmation email')->form());
            self::assertResponseRedirects('/account');
            self::assertEmailCount($attempt < 3 ? 1 : 0);
            $crawler = $client->followRedirect();
        }
        self::assertSelectorTextContains('.form-alert.error', 'Please wait 15 minutes');
    }

    public function testExpiredAndWrongPurposeCapabilitiesAreRejected(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $this->token($user, AccountTokenType::ResetPassword, 'reset-only-capability');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new AccountToken($user, AccountTokenType::ResetPassword, hash('sha256', 'expired-capability'), new \DateTimeImmutable('-1 second')));
        $em->flush();
        $client->request('GET', '/verify-email/reset-only-capability');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/reset-password/expired-capability');
        self::assertResponseStatusCodeSame(404);
        $this->assertPassword($user->getEmail(), self::ORIGINAL_PASSWORD);
    }

    public function testInvalidCsrfCannotSendResetMailOrChangePassword(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $client->request('POST', '/forgot-password', ['email' => $user->getEmail(), '_token' => 'forged']);
        self::assertEmailCount(0);
        $client->loginUser($user);
        $client->request('POST', '/account/password', [
            'action' => 'password', '_token' => 'forged',
            'current_password' => self::ORIGINAL_PASSWORD,
            'new_password' => self::NEW_PASSWORD, 'confirm_password' => self::NEW_PASSWORD,
        ]);
        self::assertResponseRedirects('/account/password');
        $this->assertPassword($user->getEmail(), self::ORIGINAL_PASSWORD);
    }

    public function testPasswordRecoveryInvalidatesExistingSessionAndRememberMeCookie(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $this->token($user, AccountTokenType::ResetPassword, 'session-recovery');
        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            'email' => $user->getEmail(), 'password' => self::ORIGINAL_PASSWORD, '_remember_me' => '1',
        ]));
        self::assertResponseStatusCodeSame(302);
        $oldCookies = $client->getCookieJar()->all();
        $remember = null;
        foreach ($oldCookies as $cookie) if ($cookie->getName() === 'REMEMBERME') $remember = $cookie;
        self::assertNotNull($remember, 'A real successful login must issue the remember-me cookie.');
        $client->request('GET', '/editor');
        self::assertResponseIsSuccessful();

        $client->getCookieJar()->clear();
        $this->resetPassword($client, 'session-recovery');
        $client->getCookieJar()->clear();
        foreach ($oldCookies as $cookie) if ($cookie->getName() !== 'REMEMBERME') $client->getCookieJar()->set($cookie);
        $client->request('GET', '/editor');
        self::assertResponseRedirects('https://profiles.example/login');

        $client->getCookieJar()->clear();
        $client->getCookieJar()->set($remember);
        $client->request('GET', '/editor');
        self::assertResponseRedirects('https://profiles.example/login');
    }

    public function testOnlyCsrfValidatedLogoutClearsBrowserDataAndEndsTheSession(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        $client->loginUser($user);
        $crawler = $client->request('GET', '/account');
        $csrf = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');

        $client->request('POST', '/logout', ['_csrf_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($client->getResponse()->headers->has('Clear-Site-Data'));
        $client->request('GET', '/editor');
        self::assertResponseIsSuccessful();

        $client->request('POST', '/logout', ['_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(302);
        self::assertSame('"cache", "storage"', $client->getResponse()->headers->get('Clear-Site-Data'));
        $client->request('GET', '/editor');
        self::assertResponseRedirects('https://profiles.example/login');
    }

    public function testAuthenticationRedirectParametersCannotLeaveTheInstance(): void
    {
        $client = $this->client();
        $user = $this->fixture();
        foreach (['https://attacker.example/phishing', '//attacker.example/phishing', 'https://profiles.example.attacker.example/phishing', 'http://profiles.example/phishing'] as $target) {
            $client->request('POST', '/login', [
                'email' => 'invalid-'.bin2hex(random_bytes(8)).'@example.org', 'password' => 'wrong password',
                '_csrf_token' => 'forged', '_failure_path' => $target,
            ]);
            self::assertResponseStatusCodeSame(302);
            self::assertSame('profiles.example', parse_url($client->getResponse()->headers->get('Location'), PHP_URL_HOST));
            self::assertSame('https', parse_url($client->getResponse()->headers->get('Location'), PHP_URL_SCHEME));
        }
        $crawler = $client->request('GET', '/login');
        $client->request('POST', '/login', [
            'email' => $user->getEmail(), 'password' => self::ORIGINAL_PASSWORD,
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
            '_target_path' => 'https://attacker.example/phishing',
        ]);
        self::assertResponseRedirects('https://profiles.example/');
    }

    private function client(string $host = 'profiles.example'): KernelBrowser
    {
        return self::createClient([], ['HTTP_HOST' => $host, 'HTTPS' => 'on', 'REMOTE_ADDR' => '2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::1']);
    }

    private function fixture(): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        // Limiter caches outlive one HTTP request. Unique account IDs keep these
        // isolated SQLite fixtures independent from concurrently running tests.
        $em->getConnection()->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', ['app_user', random_int(10000000, 99999999)]);
        $user = (new User())->setEmail('auth-'.bin2hex(random_bytes(8)).'@example.org')->setVerified(true);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::ORIGINAL_PASSWORD));
        $profile = new Profile('per_auth_test', ProfileType::Person, 'auth-test');
        $profile->setDraftData(self::getContainer()->get(ProfileDraftFactory::class)->create(ProfileType::Person, 'auth-test'));
        $em->persist($user);
        $em->persist($profile);
        $em->persist(new ProfileMembership($user, $profile, MembershipRole::Owner));
        $em->flush();
        return $user;
    }

    private function token(User $user, AccountTokenType $type, string $plain, ?array $payload = null): AccountToken
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $token = new AccountToken($user, $type, hash('sha256', $plain), new \DateTimeImmutable('+1 hour'), $payload);
        $em->persist($token);
        $em->flush();
        return $token;
    }

    private function resetPassword(KernelBrowser $client, string $token): void
    {
        $crawler = $client->request('GET', '/reset-password/'.$token);
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('form')->form(['password_reset[plainPassword]' => self::NEW_PASSWORD]));
        self::assertResponseRedirects('/login');
    }

    private function assertPassword(string $email, string $password): void
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $password));
    }
}
