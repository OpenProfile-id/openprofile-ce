<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\ProfileVerification;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Mcp\ProfileTools;
use App\Mcp\Protocol;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileStateSanitizer;
use App\Service\ProfileVerificationManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

final class McpTest extends WebTestCase
{
    private ?string $databasePath = null;
    private array $previousEnvironment = [];
    private string $clientIp;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) self::markTestSkipped('This HTTP regression requires pdo_sqlite.');
        self::ensureKernelShutdown();
        $path = tempnam(sys_get_temp_dir(), 'openprofile-mcp-');
        if ($path === false) throw new \RuntimeException('Could not create the isolated test database.');
        $this->databasePath = $path;
        foreach (['DATABASE_URL' => 'sqlite:///'.$path, 'APP_BASE_URL' => 'https://profiles.example'] as $key => $value) {
            $this->previousEnvironment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }
        $this->clientIp = '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2));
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

    public function testModernDiscoveryAndLegacyInitializationAreAnonymous(): void
    {
        [$client] = $this->fixture();
        // Catch a stale compiled router before testing the protocol itself.
        $match = self::getContainer()->get('router')->matchRequest(Request::create('https://profiles.example/mcp', 'POST'));
        self::assertSame('public_mcp', $match['_route'] ?? null, 'POST /mcp must resolve to the MCP endpoint. Clear var/cache/test after updating.');
        self::assertSame(\App\Controller\McpController::class.'::endpoint', $match['_controller'] ?? null);
        $result = $this->rpc($client,'server/discover',[],true)['result'];
        self::assertSame(Protocol::VERSIONS,$result['supportedVersions']);
        self::assertSame('openprofile',$result['_meta']['io.modelcontextprotocol/serverInfo']['name']);
        self::assertSame('complete',$result['resultType']);
        self::assertArrayHasKey('tools',$result['capabilities']);
        foreach (Protocol::LEGACY as $version) {
            $params=['protocolVersion'=>$version,'capabilities'=>(object)[],'clientInfo'=>['name'=>'test','version'=>'1.0']];
            $result=$this->rpc($client,'initialize',$params)['result'];
            self::assertSame($version,$result['protocolVersion']);
            self::assertSame('openprofile',$result['serverInfo']['name']);
            self::assertArrayNotHasKey('resultType',$result);
        }
        $client->jsonRequest('POST','/mcp',['jsonrpc'=>'2.0','method'=>'notifications/initialized']);
        self::assertSame(202,$client->getResponse()->getStatusCode());
        self::assertSame('',$client->getResponse()->getContent());
        foreach ([false,true] as $modern) {
            $tools=$this->rpc($client,'tools/list',[],$modern)['result']['tools'];
            self::assertSame(array_keys(ProfileTools::CATALOG),array_column($tools,'name'));
            foreach ($tools as $tool) {
                self::assertTrue($tool['annotations']['readOnlyHint']);
                self::assertFalse($tool['annotations']['destructiveHint']);
                self::assertFalse($tool['inputSchema']['additionalProperties']);
            }
        }
        $client->request('GET','/mcp',[],[],['HTTP_ACCEPT'=>'text/event-stream']);
        self::assertSame(405,$client->getResponse()->getStatusCode());
        self::assertSame('POST',$client->getResponse()->headers->get('Allow'));
        $client->request('DELETE','/mcp');
        self::assertSame(405,$client->getResponse()->getStatusCode());
    }

    public function testAllToolsUseOnlyThePublicationAndCurrentProofs(): void
    {
        [$client, $owner] = $this->fixture();
        $client->request('GET','/id/per_mcp_person.json');
        self::assertSame(200,$client->getResponse()->getStatusCode());
        $expected=$this->json($client);
        foreach (['mcp-person','MCP-PERSON','per_mcp_person','https://profiles.example/mcp-person','https://profiles.example/id/per_mcp_person.json'] as $ref) {
            self::assertSame($expected,$this->tool($client,'get_profile',$ref));
        }
        foreach (array_keys(ProfileTools::CATALOG) as $tool) {
            $data=$this->tool($client,$tool,'per_mcp_person');
            self::assertSame('per_mcp_person',$data['id']);
            foreach (['private-canary@example.org','private bio canary','unpublished job canary','login-canary@example.org','forged-proof-canary'] as $secret) self::assertStringNotContainsString($secret,$client->getResponse()->getContent());
        }
        $contact=$this->tool($client,'get_contact','per_mcp_person');
        self::assertSame('public@example.org',$contact['emails'][0]['address']);
        self::assertSame('Product Designer',$contact['jobTitle']);
        self::assertSame('https://profiles.example/id/per_mcp_person.vcf',$this->tool($client,'get_profile_formats','mcp-person')['formats']['vcard']);
        self::assertSame('org_mcp_company',$this->tool($client,'get_profile','org_mcp_company')['id']);
        self::assertSame('Public teammate',$this->tool($client,'get_team','org_mcp_company')['team'][0]['name']);
        self::assertStringNotContainsString('Private teammate',$client->getResponse()->getContent());
        self::assertSame([],$this->tool($client,'get_verifications','per_mcp_person')['proofs']);
        $em=self::getContainer()->get(EntityManagerInterface::class);
        $profile=$em->getRepository(Profile::class)->findOneBy(['publicId'=>'per_mcp_person']);
        $manager=self::getContainer()->get(ProfileVerificationManager::class);
        $proof=$manager->upsertVerified($profile,'github','1234',['login'=>'mcp-test','url'=>'https://github.com/mcp-test','accessToken'=>'secret-token'],new \DateTimeImmutable('+1 day'));
        $proofId=$proof->getId();
        $manager->setVisibility($proof,true);
        self::assertCount(1,$this->tool($client,'get_verifications','per_mcp_person')['proofs']);
        self::assertStringNotContainsString('secret-token',$client->getResponse()->getContent());
        $em=self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(ProfileVerificationManager::class)->revoke($em->find(ProfileVerification::class,$proofId));
        self::assertSame([],$this->tool($client,'get_verifications','per_mcp_person')['proofs']);
        $client->loginUser($owner);
        self::assertSame($expected,$this->tool($client,'get_profile','per_mcp_person'));
    }

    public function testIdAndHistoricalHandleSurviveRenameButUnpublishedAndDeletedStayUnavailable(): void
    {
        [$client,$owner] = $this->fixture();
        $em=self::getContainer()->get(EntityManagerInterface::class);
        $profile=$em->getRepository(Profile::class)->findOneBy(['publicId'=>'per_mcp_person']);
        $profile->setHandle('mcp-renamed')->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        foreach (['mcp-person','mcp-renamed','per_mcp_person'] as $ref) {
            $result=$this->tool($client,'get_profile',$ref);
            self::assertSame('mcp-renamed',$result['handle']);
            self::assertSame('https://profiles.example/mcp-renamed',$result['url']);
        }
        $em=self::getContainer()->get(EntityManagerInterface::class);
        $profile=$em->getRepository(Profile::class)->findOneBy(['publicId'=>'per_mcp_person']);
        $company=$em->getRepository(Profile::class)->findOneBy(['publicId'=>'org_mcp_company']);
        $publication=$company->getPublishedData();
        $profile->setPublishedData(null);
        $company->softDelete()->setPublishedData($publication);
        $em->flush();
        foreach (['per_mcp_person','org_mcp_company','per_missing','mcp-person'] as $ref) {
            $result=$this->rpc($client,'tools/call',['name'=>'get_profile','arguments'=>['reference'=>$ref]],true)['result'];
            self::assertTrue($result['isError']);
            self::assertSame('This OpenProfile is not available.',$result['content'][0]['text']);
            self::assertArrayNotHasKey('structuredContent',$result);
        }
        $client->loginUser($owner);
        $result=$this->rpc($client,'tools/call',['name'=>'get_profile','arguments'=>['reference'=>'per_mcp_person']],true)['result'];
        self::assertTrue($result['isError']);
    }

    public function testHttpGuardrailsRejectForeignOriginsWritesOversizedAndMalformedInput(): void
    {
        [$client] = $this->fixture();
        $client->jsonRequest('POST','/mcp',['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/list'],['HTTP_ORIGIN'=>'https://other.example']);
        self::assertSame(403,$client->getResponse()->getStatusCode());
        self::assertFalse($client->getResponse()->headers->has('Access-Control-Allow-Origin'));
        $client->request('POST','/mcp',[],[],['CONTENT_TYPE'=>'text/plain'],'{}');
        self::assertSame(415,$client->getResponse()->getStatusCode());
        $client->request('POST','/mcp',[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json'],str_repeat('x',16385));
        self::assertSame(413,$client->getResponse()->getStatusCode());
        $client->request('POST','/mcp',[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json'],'{');
        self::assertSame(400,$client->getResponse()->getStatusCode());
        self::assertSame(-32700,$this->json($client)['error']['code']);
        $result=$this->rpc($client,'tools/call',['name'=>'update_profile','arguments'=>['reference'=>'per_mcp_person']])['error'];
        self::assertSame(-32602,$result['code']);
        foreach (['https://other.example/mcp-person','https://profiles.example@other.example/mcp-person','http://127.0.0.1/mcp-person'] as $reference) {
            $result=$this->rpc($client,'tools/call',['name'=>'get_profile','arguments'=>['reference'=>$reference]])['result'];
            self::assertTrue($result['isError']);
        }
        $limit=self::getContainer()->get('limiter.public_mcp')->create('ip:'.hash('sha256',$this->clientIp));
        $limit->reset();
        self::assertTrue($limit->consume(120)->isAccepted());
        $client->jsonRequest('POST','/mcp',['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/list']);
        self::assertSame(429,$client->getResponse()->getStatusCode());
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
    }

    public function testPreexistingMcpUsernameStillHasItsPublicHtmlAddress(): void
    {
        [$client] = $this->fixture();
        $em=self::getContainer()->get(EntityManagerInterface::class);
        $profile=$em->getRepository(Profile::class)->findOneBy(['publicId'=>'per_mcp_person']);
        $profile->setHandle('mcp')->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        $client->request('GET','/mcp',[],[],['HTTP_ACCEPT'=>'text/html']);
        self::assertSame(200,$client->getResponse()->getStatusCode());
        self::assertStringContainsString('MCP Person',$client->getResponse()->getContent());
        self::assertSame('per_mcp_person',$this->tool($client,'get_profile','mcp')['id']);
        $em=self::getContainer()->get(EntityManagerInterface::class);
        $profile=$em->getRepository(Profile::class)->findOneBy(['publicId'=>'per_mcp_person']);
        $profile->setHandle('mcp-renamed')->refreshPublishedAddress('https://profiles.example');
        $em->flush();
        $client->request('GET','/mcp',[],[],['HTTP_ACCEPT'=>'text/html']);
        self::assertSame(301,$client->getResponse()->getStatusCode());
        self::assertSame('/mcp-renamed',$client->getResponse()->headers->get('Location'));
    }

    private function fixture(): array
    {
        $client=self::createClient(['debug'=>false],['HTTP_HOST'=>'profiles.example','HTTPS'=>'on','REMOTE_ADDR'=>$this->clientIp]);
        $em=self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $owner=(new User())->setEmail('login-canary@example.org')->setPassword('unused-test-hash')->setVerified(true);
        $em->persist($owner);
        foreach ([[ProfileType::Person,'per_mcp_person','mcp-person','MCP Person'],[ProfileType::Organization,'org_mcp_company','mcp-company','MCP Company']] as [$type,$id,$handle,$name]) {
            $profile=new Profile($id,$type,$handle);
            $draft=(new ProfileDraftFactory())->create($type,$handle,$name);
            $draft['jobTitle']='Product Designer';
            $draft['visibility']['jobTitle']=true;
            $draft['bio']='private bio canary';
            $draft['visibility']['bio']=false;
            $draft['emails']=[['id'=>'public-email','label'=>'Work','address'=>'public@example.org','public'=>true],['id'=>'private-email','label'=>'Home','address'=>'private-canary@example.org','public'=>false]];
            if ($type===ProfileType::Organization) $draft['extensions']['team']=['enabled'=>true,'items'=>[['id'=>'public-team','name'=>'Public teammate','position'=>'Designer','public'=>true],['id'=>'private-team','name'=>'Private teammate','position'=>'Manager','public'=>false]]];
            $publication=self::getContainer()->get(ProfileStateSanitizer::class)->publishFromDraft($profile,$draft);
            $publication['proofs']=[['kind'=>'github','subject'=>'forged-proof-canary']];
            $profile->setPublishedData($publication);
            $draft['jobTitle']='unpublished job canary';
            $profile->setDraftData($draft);
            $em->persist($profile);
            $em->persist(new ProfileMembership($owner,$profile,MembershipRole::Owner));
        }
        $em->flush();
        return [$client,$owner];
    }

    private function rpc(KernelBrowser $client,string $method,array $params=[],bool $modern=false): array
    {
        $headers=['HTTP_ACCEPT'=>'application/json, text/event-stream','HTTP_MCP_PROTOCOL_VERSION'=>$modern?Protocol::MODERN:'2025-11-25'];
        if ($modern) {
            $params['_meta']=['io.modelcontextprotocol/protocolVersion'=>Protocol::MODERN,'io.modelcontextprotocol/clientCapabilities'=>(object)[]];
            $headers['HTTP_MCP_METHOD']=$method;
            if ($method==='tools/call') $headers['HTTP_MCP_NAME']=$params['name'];
        }
        $client->jsonRequest('POST','/mcp',['jsonrpc'=>'2.0','id'=>42,'method'=>$method,'params'=>(object)$params],$headers);
        self::assertSame(200,$client->getResponse()->getStatusCode(),(string)$client->getResponse()->getContent());
        self::assertFalse($client->getResponse()->headers->has('Set-Cookie'));
        self::assertFalse($client->getResponse()->headers->has('Mcp-Session-Id'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff',$client->getResponse()->headers->get('X-Content-Type-Options'));
        $json=$this->json($client);
        self::assertSame(42,$json['id']);
        return $json;
    }
    private function tool(KernelBrowser $client,string $name,string $reference): array
    {
        $result=$this->rpc($client,'tools/call',['name'=>$name,'arguments'=>['reference'=>$reference]],true)['result'];
        self::assertFalse($result['isError'],json_encode($result,JSON_THROW_ON_ERROR));
        self::assertSame($result['structuredContent'],json_decode($result['content'][0]['text'],true,flags:JSON_THROW_ON_ERROR));
        return $result['structuredContent'];
    }
    private function json(KernelBrowser $client): array { return json_decode($client->getResponse()->getContent(),true,flags:JSON_THROW_ON_ERROR); }
}
