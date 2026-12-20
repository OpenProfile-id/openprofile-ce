<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Apply only after a controller has resolved and authorized a live public representation. */
final class PublicResponseRevalidation
{
    public static function apply(Request $request, Response $response, bool $immutablePhoto = false): Response
    {
        if (!$request->isMethodCacheable() || $response->getStatusCode() !== 200) return $response;

        // Hash the actual representation, including its type and disposition.
        // Weak validators remain valid if the web server compresses the response.
        $digest = $response instanceof BinaryFileResponse
            ? @hash_file('sha256', $response->getFile()->getPathname())
            : hash('sha256', (string) $response->getContent());
        if ($digest === false) return $response;
        $tag = hash('sha256', $digest."\n".$response->headers->get('Content-Type')."\n".$response->headers->get('Content-Disposition'));
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->setEtag($tag, true);

        // Only a content-addressed, immutable public original has a dependable
        // modification date. A mutable publication (or stable embed photo URL)
        // can change due to expiry, revocation or multiple updates in one second.
        if ($immutablePhoto && $response instanceof BinaryFileResponse) {
            $path = $response->getFile()->getPathname();
            if (pathinfo($path, PATHINFO_FILENAME) === $digest) {
                $modified = @filemtime($path);
                if ($modified !== false && $modified <= time()) {
                    $response->setLastModified(new \DateTimeImmutable('@'.$modified));
                }
            }
        }

        // Symfony handles weak comparisons, tag lists, wildcard and date
        // validation, and removes the response body on a conditional 304.
        $response->isNotModified($request);
        return $response;
    }
}
