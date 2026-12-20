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

final class WalletPassRoutesTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];
    private ?string $credentialFile = null;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-wallet-');
        if ($path === false) throw new \RuntimeException('Could not create an isolated test database.');
        $this->databasePath = $path;
        $this->credentialFile = tempnam(sys_get_temp_dir(), 'openprofile-wallet-credentials-');
        file_put_contents($this->credentialFile, '{}'); // Readiness only; never send a real request.
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example',
            'OPENPROFILE_APPLE_WALLET_ENABLED' => '0', 'OPENPROFILE_GOOGLE_WALLET_ENABLED' => '1',
            'OPENPROFILE_GOOGLE_WALLET_ISSUER_ID' => '123', 'OPENPROFILE_GOOGLE_WALLET_CLASS_ID' => '123.test',
            'OPENPROFILE_GOOGLE_WALLET_SERVICE_ACCOUNT' => $this->credentialFile] as $key => $value) {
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
        if ($this->credentialFile !== null) @unlink($this->credentialFile);
    }

    public function testWalletTabAndPublicationGuard(): void
    {
        [$client, $owner] = $this->fixture();
        $client->request('GET', '/app/sharing?tab=wallet-pass');
        self::assertResponseRedirects('https://profiles.example/login');
        $client->loginUser($owner);
        $client->request('GET', '/app/sharing?tab=wallet-pass&profile=per_share_person');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.wallet-pass-preview');
        self::assertSelectorTextSame('.wallet-pass-name strong', 'Nora Winter');
        self::assertSelectorTextSame('.wallet-pass-qr span', 'profiles.example/nora-share');
        self::assertSelectorExists('form[action*="/app/sharing/wallet/google"]');
        self::assertSelectorNotExists('form[action*="/app/sharing/wallet/apple"]');
        $token = $client->getCrawler()->filter('form[action*="/app/sharing/wallet/google"] input[name="_token"]')->attr('value');
        self::assertNotEmpty($token);
        $client->request('POST', '/app/sharing/wallet/google?profile=per_share_person', ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/app/sharing/wallet/google?profile=per_not_owned', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person'])->setPublishedData(null);
        $em->flush();
        $client->request('POST', '/app/sharing/wallet/google?profile=per_share_person', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/app/sharing?tab=wallet-pass&profile=per_share_person');
        self::assertSelectorTextContains('.sharing-empty h2', 'Publish your profile first.');
        self::assertSelectorNotExists('.wallet-pass-preview');
    }

    public function testGoogleFailureShowsSafeReferenceWithoutProviderDetails(): void
    {
        [$client, $owner] = $this->fixture();
        $client->loginUser($owner);
        $client->request('GET', '/app/sharing?tab=wallet-pass&profile=per_share_person');
        $token = $client->getCrawler()->filter('form[action*="/app/sharing/wallet/google"] input[name="_token"]')->attr('value');
        // Fixture credentials contain only {}, so no external call is made.
        $client->request('POST', '/app/sharing/wallet/google?profile=per_share_person', ['_token' => $token]);
        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('.wallet-pass-result', 'google.credentials.invalid');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertStringNotContainsString($this->credentialFile, (string) $client->getResponse()->getContent());
    }

    public function testIdLinkFollowsRenameAndUnpublish(): void
    {
        [$client] = $this->fixture();
        $client->request('GET', '/id/per_share_person');
        self::assertResponseRedirects('/nora-share', 302);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $profile = $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person']);
        $profile->setHandle('renamed-wallet');
        $profile->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        $client->request('GET', '/id/per_share_person');
        self::assertResponseRedirects('/renamed-wallet', 302);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Profile::class)->findOneBy(['publicId' => 'per_share_person'])->softDelete();
        $em->flush();
        $client->request('GET', '/id/per_share_person');
        self::assertResponseStatusCodeSame(404);
    }

    private function fixture(): array
    {
        $client = self::createClient(['debug' => false], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $owner = (new User())->setEmail('login@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $em->persist($owner);
        $factory = self::getContainer()->get(ProfileDraftFactory::class);
        $sanitizer = self::getContainer()->get(ProfileStateSanitizer::class);
        foreach ([[ProfileType::Person, 'per_share_person', 'nora-share', 'Nora Winter'], [ProfileType::Organization, 'org_share_company', 'morgen-share', 'Studio Morgen']] as [$type, $id, $handle, $name]) {
            $profile = new Profile($id, $type, $handle);
            $draft = $factory->create($type, $handle, $name);
            $draft['bio'] = 'PRIVATE_BIO_CANARY';
            $draft['visibility']['bio'] = false;
            $draft['street'] = 'Private Street';
            $draft['visibility']['street'] = false;
            $draft['emails'] = [
                ['id' => 'private', 'label' => 'Other', 'address' => 'private@example.org', 'public' => false],
                ['id' => 'public', 'label' => 'Work', 'address' => 'public@example.org', 'public' => true],
            ];
            $draft['jobTitle'] = 'Product Designer';
            $draft['visibility']['jobTitle'] = true;
            $profile->setPublishedData($sanitizer->publishFromDraft($profile, $draft));
            $draft['firstName'] = 'UNPUBLISHED_NAME_CANARY';
            $profile->setDraftData($draft);
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner, $profile, MembershipRole::Owner));
        }
        $em->flush();
        return [$client, $owner];
    }
}
