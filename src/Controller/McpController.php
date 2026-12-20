<?php

declare(strict_types=1);

namespace App\Controller;

use App\Mcp\ProfileReference;
use App\Mcp\ProfileTools;
use App\Mcp\Protocol;
use App\Repository\ProfileRepository;
use App\Service\BoundedJsonBody;
use App\Service\ProfileFormatter;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/** Public MCP is independent of every signed-in account and browser session. */
final class McpController extends AbstractController
{
    private const HEADERS = ['Cache-Control'=>'private, no-store','X-Robots-Tag'=>'noindex, nofollow, noarchive'];

    #[Route('/mcp', name:'public_mcp', methods:['POST','GET','DELETE'], priority:60, stateless:true)]
    public function endpoint(Request $request, ProfileTools $tools, BoundedJsonBody $body, string $baseUrl,
        #[Autowire(service:'limiter.public_mcp')] RateLimiterFactory $limiter, LoggerInterface $logger,
        ProfileRepository $profiles, ProfileFormatter $formatter, PublicProfileController $publicProfiles): Response
    {
        $request->attributes->set('_disable_toolbar', true);
        if (count($request->headers->all('origin')) > 1 || !ProfileReference::allowsOrigin($request->headers->get('Origin'), $baseUrl)) return $this->reply(Protocol::error(null,-32600,'Origin not allowed',403));
        if (!$request->isMethod('POST')) {
            // If mcp was assigned before this release, preserve its existing HTML URL
            // for ordinary browser visits, without treating it as the MCP endpoint.
            if (($request->isMethod('GET') || $request->isMethod('HEAD')) && !$request->headers->has('MCP-Protocol-Version')
                && !str_contains($request->headers->get('Accept',''), 'text/event-stream')
                && !str_contains($request->headers->get('Accept',''), 'application/json')
                && $profiles->findPublishedByCurrentOrPreviousHandle('mcp') !== null) {
                $request->attributes->set('_route', 'public_profile');
                $request->attributes->set('_route_params', ['handle'=>'mcp']);
                return $publicProfiles->profile('mcp',$profiles,$formatter);
            }
            return new Response('',405,['Allow'=>'POST', ...self::HEADERS]);
        }
        try {
            $limit = $limiter->create('ip:'.hash('sha256',$request->getClientIp() ?? 'unknown'))->consume();
            if (!$limit->isAccepted()) return $this->reply(Protocol::error(null,-32000,'Too many requests. Retry later.',429),['Retry-After'=>(string) max(1,$limit->getRetryAfter()->getTimestamp()-time())]);
            if (strtolower(trim(explode(';',$request->headers->get('Content-Type',''))[0])) !== 'application/json') return $this->reply(Protocol::error(null,-32600,'Use application/json',415));
            // JSON responses are used for both protocol eras; SSE is not required.
            $accept = $request->getAcceptableContentTypes();
            if ($accept !== [] && !in_array('application/json',$accept,true) && !in_array('*/*',$accept,true) && !in_array('application/*',$accept,true)) return $this->reply(Protocol::error(null,-32600,'Accept application/json',406));
            $raw = $body->readRaw($request,16384);
            return $this->reply(Protocol::dispatch($raw,$request->headers->get('MCP-Protocol-Version'),$request->headers->get('Mcp-Method'),$request->headers->get('Mcp-Name'),$tools->read(...)));
        } catch (HttpExceptionInterface $error) {
            return $this->reply(Protocol::error(null,-32600,'Invalid or oversized request body',$error->getStatusCode()));
        } catch (\Throwable $error) {
            // Do not log request parameters, contact data or credentials.
            $logger->error('Public MCP request failed.', ['exceptionClass'=>$error::class]);
            return $this->reply(Protocol::error(null,-32603,'Internal error',500));
        }
    }

    private function reply(array $result,array $headers=[]): Response
    {
        [$status,$payload] = $result;
        return $payload === null ? new Response('', $status,[...self::HEADERS,...$headers]) : new JsonResponse($payload,$status,[...self::HEADERS,...$headers]);
    }
}
