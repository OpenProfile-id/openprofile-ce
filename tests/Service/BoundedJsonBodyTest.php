<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\BoundedJsonBody;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class BoundedJsonBodyTest extends TestCase
{
    public function testAcceptsObjectWithNestedArraysAtTheExactByteLimit(): void
    {
        $body = '{"name":"Müller","items":[1,true],"large":18446744073709551616}';
        $reader = new BoundedJsonBody();
        self::assertSame(['name' => 'Müller', 'items' => [1, true], 'large' => '18446744073709551616'], $reader->read(new Request(content: $body), strlen($body)));
        self::assertSame([], $reader->read(new Request(content: '{}'), 2));
        self::assertSame('', $reader->readRaw(new Request(content: ''), 1));
    }

    public function testOversizedMalformedStreamStopsBeforeReadingOrDecodingTheRest(): void
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, str_repeat('invalid-json-', 10_000));
        rewind($stream);
        $request = new Request(server: ['CONTENT_LENGTH' => '1'], content: $stream);
        try {
            (new BoundedJsonBody())->read($request, 32);
            self::fail('An oversized body must be rejected before JSON parsing.');
        } catch (HttpExceptionInterface $exception) {
            self::assertSame(413, $exception->getStatusCode());
            self::assertSame(33, ftell($stream), 'Only limit+1 bytes may be consumed even when Content-Length understates the body.');
        } finally {
            fclose($stream);
        }
    }

    public function testDeclaredOversizeCanBeRejectedWithoutReadingTheStream(): void
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, '{}');
        rewind($stream);
        try {
            (new BoundedJsonBody())->read(new Request(server: ['CONTENT_LENGTH' => '10000'], content: $stream), 32);
            self::fail('An oversized declared body must be rejected.');
        } catch (HttpExceptionInterface $exception) {
            self::assertSame(413, $exception->getStatusCode());
            self::assertSame(0, ftell($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testInvalidSyntaxWrongRootAndExcessiveDepthReturnGenericBadRequest(): void
    {
        $invalid = ['', '{PRIVATE_BODY_CANARY', '[]', 'null', 'true', '42', '"text"', "{\"invalid\":\"\xFF\"}", str_repeat('{"nested":', 80).'1'.str_repeat('}', 80)];
        foreach ($invalid as $body) {
            try {
                (new BoundedJsonBody())->read(new Request(content: $body), 2048);
                self::fail('Invalid JSON or a non-object root must be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertSame(400, $exception->getStatusCode());
                self::assertSame('Send a valid JSON object.', $exception->getMessage());
            }
        }
    }
}
