<?php
/** Run without Composer: php bin/test-mcp-protocol.php */
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Mcp/ProfileReference.php';
require_once dirname(__DIR__).'/src/Mcp/ProfileTools.php';
require_once dirname(__DIR__).'/src/Mcp/Protocol.php';
use App\Mcp\ProfileReference;
use App\Mcp\ProfileTools;
use App\Mcp\Protocol;
$count = 0;
function check(bool $ok, string $message): void { global $count; ++$count; if (!$ok) throw new RuntimeException($message); }
$base = 'https://profiles.example';
foreach (['cammie','CAMMIE','https://profiles.example/cammie','profiles.example/cammie/','https://profiles.example/cammie.jscontact.json'] as $ref) check(ProfileReference::parse($ref,$base) === ['kind'=>'handle','value'=>'cammie'], 'Handle: '.$ref);
foreach (['per_example','https://profiles.example/id/per_example.json','profiles.example/id/per_example.vcf'] as $ref) check(ProfileReference::parse($ref,$base) === ['kind'=>'id','value'=>'per_example'], 'ID: '.$ref);
check(ProfileReference::parse('https://profiles.example/sub/id/org_example.json',$base.'/sub') === ['kind'=>'id','value'=>'org_example'],'Subpath');
foreach (['https://evil.example/cammie','https://profiles.example.evil.example/cammie','https://profiles.example@evil.example/cammie','https://evil@profiles.example/cammie','https://profiles.example:8080/cammie','http://profiles.example/cammie','https://profiles.example/cammie?x=1','https://profiles.example/cammie#x','https://profiles.example/../cammie','https://profiles.example/%70oolie','https://profiles.example/id/per_example/other','file:///etc/passwd','127.0.0.1/cammie','per_','*','aa','https://profiles.example/cammie'."\n".'oops'] as $ref) check(ProfileReference::parse($ref,$base) === null,'Rejected reference: '.$ref);
foreach ([null,$base,$base.':443'] as $origin) check(ProfileReference::allowsOrigin($origin,$base),'Allowed origin');
foreach (['null','https://evil.example','https://profiles.example/','https://profiles.example:8443','https://evil@profiles.example','http://profiles.example','https://profiles.example https://evil.example',''] as $origin) check(!ProfileReference::allowsOrigin($origin,$base),'Rejected origin');
$publication = ['id'=>'per_example','handle'=>'new-name','url'=>$base.'/new-name','displayName'=>'Nora Example','profileType'=>'person','jobTitle'=>'Engineer','emails'=>[['address'=>'public@example.org']],'bio'=>'Public bio','extensions'=>['career'=>['enabled'=>true,'experience'=>[['role'=>'Engineer']],'skills'=>['PHP']],'interests'=>['enabled'=>true,'items'=>[['name'=>'Photography']]],'projects'=>['enabled'=>false,'items'=>[['name'=>'Hidden']]]],'proofs'=>[]];
$calls=0;
$read = static function(string $tool,string $ref) use (&$calls,$publication,$base): ?array { ++$calls; $parsed=ProfileReference::parse($ref,$base); if ($parsed===null) throw new InvalidArgumentException(); if (!in_array($parsed['value'],['per_example','old-name','new-name'],true)) return null; return ProfileTools::project($tool,$publication,$base); };
$rpc = static function(string $method,array $params=[],?string $version='2025-11-25',bool $modern=false,?string $nameHeader=null) use ($read): array {
    if ($modern) $params['_meta']=['io.modelcontextprotocol/protocolVersion'=>Protocol::MODERN,'io.modelcontextprotocol/clientCapabilities'=>(object)[]];
    return Protocol::dispatch(json_encode(['jsonrpc'=>'2.0','id'=>7,'method'=>$method,'params'=>(object)$params],JSON_THROW_ON_ERROR),$version,$modern?$method:null,$nameHeader,$read);
};
$release = trim(file_get_contents(dirname(__DIR__).'/VERSION'));
check((bool) preg_match('/^[0-9]+[.][0-9]+[.][0-9]+$/D', $release), 'Release version');
foreach (Protocol::LEGACY as $version) {
    [$status,$payload]=$rpc('initialize',['protocolVersion'=>$version,'capabilities'=>(object)[],'clientInfo'=>['name'=>'test','version'=>'1']],null);
    check($status===200 && $payload['result']->protocolVersion===$version,'Negotiation');
    check($payload['result']->serverInfo['version'] === $release, 'Server version');
}
[$status,$payload]=$rpc('server/discover',[],Protocol::MODERN,true);
check($status===200 && $payload['result']->supportedVersions===Protocol::VERSIONS,'Modern discovery');
check($payload['result']->_meta['io.modelcontextprotocol/serverInfo']['version'] === $release, 'Discovery server version');
[$status,$payload]=$rpc('tools/list',[],Protocol::MODERN,true); $defs=$payload['result']->tools; check($status===200 && array_column($defs,'name')===['get_profile','get_contact','get_expertise','get_experience','get_projects','get_services','get_team','get_verifications','get_profile_formats'],'Tool discovery');
foreach ($defs as $def) {
    check($def['annotations']['readOnlyHint'] && !$def['annotations']['destructiveHint'] && $def['inputSchema']['additionalProperties']===false,'Safe metadata');
    foreach (['2025-11-25',Protocol::MODERN] as $version) {
        [$status,$payload]=$rpc('tools/call',['name'=>$def['name'],'arguments'=>['reference'=>'per_example']],$version,$version===Protocol::MODERN,$def['name']);
        $r=$payload['result']; check($status===200 && $payload['id']===7 && !$r->isError && $r->structuredContent->id==='per_example','Tool call '.$def['name']);
        check(json_decode($r->content[0]['text'],true,flags:JSON_THROW_ON_ERROR) === (array)$r->structuredContent,'Text fallback matches structured data');
    }
}
[$status,$payload]=$rpc('tools/call',['name'=>'get_profile_formats','arguments'=>['reference'=>'old-name']]); check($payload['result']->structuredContent->formats['json']===$base.'/id/per_example.json','Stable data URL');
[$status,$payload]=$rpc('tools/call',['name'=>'get_projects','arguments'=>['reference'=>'per_example']]); check($payload['result']->structuredContent->projects===[],'Disabled extension excluded');
[$status,$payload]=$rpc('tools/call',['name'=>'get_profile','arguments'=>['reference'=>'missing']]); check($payload['result']->isError && $payload['result']->content[0]['text']==='This OpenProfile is not available.','Missing profile');
$before=$calls;
foreach ([[],['reference'=>['per_example']],['reference'=>'per_example','private'=>true],['reference'=>str_repeat('a',513)]] as $args) { [$status,$payload]=$rpc('tools/call',['name'=>'get_profile','arguments'=>$args]); check($payload['result']->isError,'Invalid tool arguments'); }
[$status,$payload]=$rpc('tools/call',['name'=>'update_profile','arguments'=>['reference'=>'per_example']]); check($payload['error']['code']===-32602,'No write tool');
[$status,$payload]=$rpc('tools/call',['name'=>'get_profile','arguments'=>['reference'=>'per_example']],Protocol::MODERN,true,'get_contact'); check($status===400 && $payload['error']['code']===-32020,'Mismatched header rejected');
check($before===$calls,'Malformed and write calls never reach data layer');
[$status,$payload]=Protocol::dispatch('{',null,null,null,$read); check($status===400 && $payload['error']['code']===-32700,'JSON parse error');
[$status,$payload]=Protocol::dispatch('[]',null,null,null,$read); check($status===400 && $payload['error']['code']===-32600,'No batch requests');
[$status,$payload]=Protocol::dispatch('{"jsonrpc":"2.0","method":"notifications/initialized"}',null,null,null,$read); check($status===202 && $payload===null,'Empty notification response');
[$status,$payload]=Protocol::dispatch('{"jsonrpc":"2.0","method":"tools/call","params":{"name":"get_profile","arguments":{"reference":"per_example"}}}',null,null,null,$read); check($status===400 && $before===$calls,'No idless tool execution');
[$status,$payload]=$rpc('ping',[], '2099-01-01'); check($status===400 && $payload['error']['code']===-32022,'Unsupported version');
[$status,$payload]=$rpc('resources/list',[],Protocol::MODERN,true); check($status===404 && $payload['error']['code']===-32601,'No undeclared resources');
[$status,$payload]=$rpc('ping'); check($status===200 && json_encode($payload['result'])==='{}','Legacy ping response');
[$status,$payload]=$rpc('tools/call',['name'=>'get_contact','arguments'=>['reference'=>'per_example']],'2025-03-26'); check(!property_exists($payload['result'],'structuredContent'),'Older clients receive text fallback');
echo "OK ($count MCP protocol, reference and projection checks)\n";
