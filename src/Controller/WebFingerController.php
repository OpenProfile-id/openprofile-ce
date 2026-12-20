<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\PublicResponseRevalidation;
use App\Service\WebFinger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class WebFingerController
{
    private const HEADERS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Expose-Headers' => 'ETag',
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    #[Route('/.well-known/webfinger', name: 'public_profile_webfinger', methods: ['GET', 'OPTIONS'], schemes: ['https'], stateless: true)]
    public function __invoke(Request $request, WebFinger $webFinger): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return new Response(null, 204, self::HEADERS + [
                'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
                'Access-Control-Allow-Headers' => 'Accept, If-None-Match',
            ]);
        }

        $query = $this->parseQuery((string) $request->server->get('QUERY_STRING', ''));
        if ($query === null) {
            return new JsonResponse(['error' => 'invalid_request'], 400, self::HEADERS);
        }

        [$resource, $relations] = $query;
        $document = $webFinger->describe($resource, $relations);
        if ($document === null) {
            return new JsonResponse(['error' => 'resource_not_found'], 404, self::HEADERS);
        }

        $response = new JsonResponse($document, 200, self::HEADERS + ['Content-Type' => 'application/jrd+json']);
        return PublicResponseRevalidation::apply($request, $response);
    }

    /**
     * PHP collapses repeated keys. RFC 7033 requires exactly one resource
     * and permits repeated rel parameters, including percent-encoded URIs.
     *
     * @return array{string, list<string>}|null
     */
    private function parseQuery(string $query): ?array
    {
        $resource = null;
        $relations = [];
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = rawurldecode($key);
            if (str_starts_with($key, 'resource[') || str_starts_with($key, 'rel[')) return null;
            if ($key !== 'resource' && $key !== 'rel') continue;
            if (preg_match('/%(?![0-9a-f]{2})/i', $value)) return null;
            $value = rawurldecode($value);
            if ($key === 'rel') {
                $relations[] = $value;
                continue;
            }
            if ($resource !== null || !preg_match('/\A([a-z][a-z0-9+.-]*):[\x21-\x7e]+\z/i', $value, $matches)) return null;
            $scheme = strtolower($matches[1]);
            if ($scheme === 'acct' && !preg_match('~\Aacct:[^@/?#]+@[^@/?#]+\z~i', $value)) return null;
            if (in_array($scheme, ['http', 'https'], true) && !parse_url($value, PHP_URL_HOST)) return null;
            $resource = $value;
        }

        return $resource === null ? null : [$resource, $relations];
    }
}
