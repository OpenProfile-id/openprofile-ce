<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\PublicResponseRevalidation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PublicResponseRevalidationTest extends TestCase
{
    public function testWeakComparisonListsWildcardAndUnchangedResponse(): void
    {
        $tag = $this->response()->headers->get('ETag');
        self::assertMatchesRegularExpression('~^W/"[a-f0-9]{64}"$~', (string) $tag);
        foreach ([$tag, substr($tag, 2), '"other", '.$tag, '*'] as $condition) {
            foreach (['GET', 'HEAD'] as $method) {
                $response = $this->response(['HTTP_IF_NONE_MATCH' => $condition], method: $method);
                self::assertSame(304, $response->getStatusCode());
                self::assertSame('', $response->getContent());
                self::assertSame($tag, $response->headers->get('ETag'));
                self::assertTrue($response->headers->hasCacheControlDirective('private'));
                self::assertTrue($response->headers->hasCacheControlDirective('no-cache'));
                self::assertFalse($response->headers->hasCacheControlDirective('no-store'));
            }
        }
        $response = $this->response(['HTTP_IF_NONE_MATCH' => '"other"']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Example body', $response->getContent());
    }

    public function testChangedBodyAndMetadataAndTimestampAloneCannotReturn304(): void
    {
        $tag = $this->response()->headers->get('ETag');
        foreach ([['Changed body', 'text/plain', 'inline'], ['Example body', 'application/json', 'inline'], ['Example body', 'text/plain', 'attachment']] as [$body, $type, $disposition]) {
            $response = $this->response(['HTTP_IF_NONE_MATCH' => $tag], $body, $type, $disposition);
            self::assertSame(200, $response->getStatusCode());
            self::assertNotSame($tag, $response->headers->get('ETag'));
        }
        $response = $this->response(['HTTP_IF_MODIFIED_SINCE' => 'Tue, 01 Jan 2030 00:00:00 GMT']);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('Last-Modified'));
    }

    public function testUnsuccessfulOrNonReadResponsesRemainUncacheable(): void
    {
        foreach ([['GET', 404], ['GET', 301], ['POST', 200], ['GET', 403], ['GET', 500]] as [$method, $status]) {
            $request = Request::create('/example', $method, server: ['HTTP_IF_NONE_MATCH' => '*']);
            $response = new Response('Not a public read', $status, ['Cache-Control' => 'private, no-store']);
            PublicResponseRevalidation::apply($request, $response);
            self::assertSame($status, $response->getStatusCode());
            self::assertFalse($response->headers->has('ETag'));
            self::assertFalse($response->headers->has('Last-Modified'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
    }

    public function testImmutablePhotoUsesRealFileTimeAndTagPrecedence(): void
    {
        $directory = sys_get_temp_dir().'/openprofile-etag-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $bytes = 'Test image representation';
        $file = $directory.'/'.hash('sha256', $bytes).'.png';
        file_put_contents($file, $bytes);
        $timestamp = time() - 300;
        touch($file, $timestamp);
        clearstatcache(true, $file);
        $get = static function (array $headers = [], bool $immutable = true) use ($file): Response {
            return PublicResponseRevalidation::apply(Request::create('/example.png', 'GET', server: $headers), new BinaryFileResponse($file, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store'], false, null, false, false), $immutable);
        };
        try {
            $response = $get();
            $tag = $response->headers->get('ETag');
            $modified = $response->headers->get('Last-Modified');
            self::assertNotEmpty($tag);
            self::assertSame($timestamp, strtotime((string) $modified));
            self::assertSame(304, $get(['HTTP_IF_MODIFIED_SINCE' => $modified])->getStatusCode());
            self::assertSame(304, $get(['HTTP_IF_NONE_MATCH' => $tag])->getStatusCode());
            self::assertSame(200, $get(['HTTP_IF_NONE_MATCH' => '"unrelated"', 'HTTP_IF_MODIFIED_SINCE' => $modified])->getStatusCode());
            self::assertFalse($get([], false)->headers->has('Last-Modified'));
            self::assertSame(200, $get(['HTTP_IF_MODIFIED_SINCE' => $modified], false)->getStatusCode());
            file_put_contents($file, 'Changed bytes');
            clearstatcache(true, $file);
            $response = $get(['HTTP_IF_NONE_MATCH' => $tag]);
            self::assertSame(200, $response->getStatusCode());
            self::assertNotSame($tag, $response->headers->get('ETag'));
            self::assertFalse($response->headers->has('Last-Modified'));
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    private function response(array $headers = [], string $body = 'Example body', string $type = 'text/plain', string $disposition = 'inline', string $method = 'GET'): Response
    {
        return PublicResponseRevalidation::apply(Request::create('/example', $method, server: $headers), new Response($body, 200, ['Content-Type' => $type, 'Content-Disposition' => $disposition, 'Cache-Control' => 'private, no-store']));
    }
}
