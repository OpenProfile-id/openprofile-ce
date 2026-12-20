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
use Symfony\Component\HttpFoundation\Response;

final class WebFingerTest extends WebTestCase
{
    private const PATH = '/.well-known/webfinger';
    private const PERSON = 'acct:nora-winter@profiles.example';
    private const PAGE = 'http://webfinger.net/rel/profile-page';
    private const AVATAR = 'http://webfinger.net/rel/avatar';
    private const PHOTO = 'https://profiles.example/id/per_nora/embed/photo';
    private KernelBrowser $client;
    private User $owner;
    private array $previous = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('WebFinger HTTP tests require pdo_sqlite.');
        }
        self::ensureKernelShutdown();
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'APP_BASE_URL' => 'https://profiles.example'] as $name => $value) {
            $this->previous[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv($name.'='.$value);
        }
        $this->client = self::createClient([], ['HTTP_HOST' => 'profiles.example', 'HTTPS' => 'on']);
        $this->client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(\Doctrine\DBAL\Platforms\SQLitePlatform::class, $em->getConnection()->getDatabasePlatform());
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $this->owner = (new User())->setEmail('private-login@profiles.example')->setPassword('unused')->setVerified(true);
        $em->persist($this->owner);
        foreach ([
            ['per_nora', ProfileType::Person, 'nora-winter'],
            ['org_acme', ProfileType::Organization, 'acme'],
            ['org_private', ProfileType::Organization, 'draft-only'],
        ] as [$id, $type, $handle]) {
            $profile = new Profile($id, $type, $handle);
            $draft = self::getContainer()->get(ProfileDraftFactory::class)->create($type, $handle, 'Example');
            if ($handle !== 'draft-only') {
                $data = self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile, $draft);
                if ($type === ProfileType::Person) $data['photo'] = 'data:image/png;base64,'.base64_encode(PhotoFixture::squarePng());
                $profile->setPublishedData($data);
            }
            $draft['bio'] = 'Never share a draft';
            $draft['photo'] = 'data:image/png;base64,'.base64_encode(PhotoFixture::squarePng(true));
            $profile->setDraftData($draft);
            $em->persist($profile);
            $em->persist(new ProfileMembership($this->owner, $profile, MembershipRole::Owner));
        }
        $em->flush();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->previous as $name => [$server, $env, $process]) {
            if ($server === null) unset($_SERVER[$name]); else $_SERVER[$name] = $server;
            if ($env === null) unset($_ENV[$name]); else $_ENV[$name] = $env;
            $process === false ? putenv($name) : putenv($name.'='.$process);
        }
    }

    private function get(string $resource, string $extra = '', array $headers = []): Response
    {
        $this->client->request('GET', self::PATH.'?resource='.rawurlencode($resource).$extra, [], [], $headers);
        return $this->client->getResponse();
    }

    private function document(string $resource, string $extra = ''): array
    {
        $response = $this->get($resource, $extra, ['HTTP_ORIGIN' => 'https://contacts.example']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/jrd+json');
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        self::assertResponseHeaderSame('Access-Control-Expose-Headers', 'ETag');
        self::assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        self::assertFalse($response->headers->has('Set-Cookie'));
        self::assertStringNotContainsString('private-login', $response->getContent());
        self::assertStringNotContainsString('Never share a draft', $response->getContent());
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testPublishedProfileAndOrganizationLinkToTheirActualRepresentations(): void
    {
        foreach (['nora-winter' => 'per_nora', 'acme' => 'org_acme'] as $handle => $id) {
            $account = 'acct:'.$handle.'@profiles.example';
            $page = 'https://profiles.example/'.$handle;
            $stable = 'https://profiles.example/id/'.$id;
            $doc = $this->document($account);
            self::assertSame($account, $doc['subject']);
            self::assertSame([$page, $stable], $doc['aliases']);
            self::assertSame($doc, $this->document($page));
            self::assertSame($doc, $this->document($stable));
            self::assertSame($doc, $this->document(strtoupper($account)));
            $types = [
                'text/html' => $page, 'application/json' => $stable.'.json', 'application/ld+json' => $stable.'.jsonld',
                'text/vcard' => $stable.'.vcf', 'application/jscontact+json' => $stable.'.jscontact.json',
                'text/markdown' => $stable.'.md',
            ];
            if ($id === 'per_nora') $types['image/png'] = self::PHOTO;
            self::assertSame($types, array_column($doc['links'], 'href', 'type'));
            foreach ($doc['links'] as $link) {
                $this->client->request('GET', $link['href']);
                self::assertResponseIsSuccessful();
                self::assertStringStartsWith($link['type'], $this->client->getResponse()->headers->get('Content-Type'));
            }
        }
    }

    public function testMultipleRelationFiltersKeepTheSubjectAndAliases(): void
    {
        $all = $this->document(self::PERSON);
        $some = $this->document(self::PERSON, '&rel=self&rel='.rawurlencode(self::PAGE).'&rel=self');
        self::assertSame([self::PAGE, 'self'], array_column($some['links'], 'rel'));
        self::assertSame([$all['links'][1]], $this->document(self::PERSON, '&rel=self')['links']);
        self::assertSame(['application/ld+json', 'text/vcard', 'application/jscontact+json', 'text/markdown'],
            array_column($this->document(self::PERSON, '&rel=alternate')['links'], 'type'));
        self::assertSame(array_replace($all, ['links' => []]), $this->document(self::PERSON, '&rel=unknown'));
        self::assertSame([], $this->document('acct:acme@profiles.example', '&rel='.self::AVATAR)['links']);
    }

    public function testInvalidQueriesAreRejectedWithoutEchoingTheInput(): void
    {
        $valid = 'resource='.self::PERSON;
        foreach (['', 'rel=self', 'resource=', 'resource=private-login', 'resource=acct:invalid', 'resource=https://',
                  'resource=acct:private-login%ZZ@profiles.example', 'resource[]=bad', $valid.'&resource=other',
                  $valid.'&res%6furce='.self::PERSON, $valid.'&rel[]=self'] as $query) {
            $this->client->request('GET', self::PATH.'?'.$query);
            self::assertResponseStatusCodeSame(400);
            self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
            self::assertJsonStringEqualsJsonString('{"error":"invalid_request"}', $this->client->getResponse()->getContent());
        }
    }

    public function testLoginEmailAndUnpublishedForeignOrUnknownResourcesAreIndistinguishable(): void
    {
        $this->client->loginUser($this->owner);
        foreach (['acct:private-login@profiles.example', 'mailto:private-login@profiles.example',
                  'acct:draft-only@profiles.example', 'https://profiles.example/id/org_private',
                  'acct:unknown@profiles.example', 'acct:nora-winter@elsewhere.example',
                  'https://elsewhere.example/nora-winter', 'https://profiles.example@elsewhere.example/nora-winter',
                  'https://profiles.example/nora-winter?other=1', 'https://profiles.example/editor'] as $resource) {
            $response = $this->get($resource);
            self::assertResponseStatusCodeSame(404);
            self::assertJsonStringEqualsJsonString('{"error":"resource_not_found"}', $response->getContent());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertFalse($response->headers->has('ETag'));
            self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        }
    }

    public function testRenamesPhotoRemovalAndUnpublishingRevalidateBeforeReturning304(): void
    {
        $etag = $this->get(self::PERSON)->getEtag();
        self::assertNotNull($etag);
        $conditional = ['HTTP_IF_NONE_MATCH' => $etag];
        self::assertSame(304, $this->get(self::PERSON, '', $conditional)->getStatusCode());
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $person = $em->getRepository(Profile::class)->findOneBy(['handle' => 'nora-winter']);
        $data = $person->getPublishedData();
        unset($data['photo']);
        $person->setPublishedData($data);
        $em->flush();
        $response = $this->get(self::PERSON, '', $conditional);
        self::assertResponseStatusCodeSame(200);
        self::assertNotSame($etag, $response->getEtag());
        self::assertSame([], $this->document(self::PERSON, '&rel='.self::AVATAR)['links']);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $person = $em->getRepository(Profile::class)->findOneBy(['handle' => 'nora-winter']);
        $person->setHandle('nora-new');
        $person->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        $renamed = $this->document(self::PERSON, '&rel=self');
        self::assertSame('acct:nora-new@profiles.example', $renamed['subject']);
        self::assertSame('https://profiles.example/id/per_nora.json', $renamed['links'][0]['href']);
        self::assertSame($renamed, $this->document($renamed['subject'], '&rel=self'));

        $etag = $this->get(self::PERSON)->getEtag();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(Profile::class)->findOneBy(['handle' => 'nora-new'])->setPublishedData(null);
        $em->getRepository(Profile::class)->findOneBy(['handle' => 'acme'])->softDelete();
        $em->flush();
        foreach ([self::PERSON, $renamed['subject'], 'https://profiles.example/id/per_nora', 'acct:acme@profiles.example'] as $ref) {
            $response = $this->get($ref, '', ['HTTP_IF_NONE_MATCH' => $etag]);
            self::assertResponseStatusCodeSame(404);
            self::assertNull($response->getEtag());
        }
    }

    public function testHeadAndPreflightArePublicAndWritesAreRejected(): void
    {
        $this->client->request('OPTIONS', self::PATH, [], [], ['HTTP_ORIGIN' => 'https://contacts.example']);
        self::assertResponseStatusCodeSame(204);
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        self::assertResponseHeaderSame('Access-Control-Allow-Methods', 'GET, HEAD, OPTIONS');
        self::assertResponseHeaderSame('Access-Control-Allow-Headers', 'Accept, If-None-Match');
        $this->client->request('HEAD', self::PATH.'?resource='.self::PERSON);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('', $this->client->getResponse()->getContent());
        $this->client->request('POST', self::PATH.'?resource='.self::PERSON);
        self::assertResponseStatusCodeSame(405);
    }

    public function testWebFingerFollowsQrAndDoesNotAppearInOtherFormatOutputs(): void
    {
        $this->client->loginUser($this->owner);
        foreach (['', '?format=json', '?format=jsonld', '?format=md', '?format=vcf', '?format=jscontact', '?format=qr'] as $query) {
            $this->client->request('GET', '/formats'.$query);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-code-format="qr"] + a[data-code-format="webfinger"][href="/formats?format=webfinger"]');
            self::assertSelectorExists('[data-standard-format-output]');
            self::assertSelectorNotExists('#webfinger-format-panel, #webfinger-address, [data-action="copy-webfinger-address"]');
        }
    }

    public function testWebFingerPanelShowsOnlyTheSelectedPublishedAddress(): void
    {
        $this->client->loginUser($this->owner);
        foreach (['personal' => 'nora-winter', 'org_acme' => 'acme', 'org_private' => null] as $ref => $handle) {
            $this->client->request('GET', '/formats?format=webfinger&profile='.$ref);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-code-format="webfinger"][aria-current="true"]');
            self::assertSelectorNotExists('[data-standard-format-output], #qr-format-panel, #format-code');
            self::assertSelectorTextContains('#webfinger-format-panel', 'find your public profile');
            self::assertSelectorTextContains('#webfinger-format-panel', 'can’t receive email');
            if ($handle === null) {
                self::assertSelectorNotExists('#webfinger-address, [data-action="copy-webfinger-address"]');
                self::assertSelectorTextContains('#webfinger-status:not([hidden])', 'Publish your profile');
            } else {
                self::assertSelectorTextSame('#webfinger-address', $handle.'@profiles.example');
                self::assertSelectorCount(1, '[data-action="copy-webfinger-address"]');
                self::assertSelectorExists('#webfinger-status[hidden]');
            }
        }
    }

    public function testWebFingerLinksPreserveTheSelectedOrganizationAndPublishedSource(): void
    {
        $this->client->loginUser($this->owner);
        $context = '&source=published&profile=org_acme';
        $this->client->request('GET', '/formats?format=qr'.$context);
        self::assertSelectorExists('[data-code-format="webfinger"][href="/formats?format=webfinger'.$context.'"]');
        $this->client->request('GET', '/formats?format=webfinger'.$context);
        self::assertSelectorTextSame('#webfinger-address', 'acme@profiles.example');
        self::assertSelectorExists('[data-code-format="json"][href="/formats?format=json'.$context.'"]');
    }
}
