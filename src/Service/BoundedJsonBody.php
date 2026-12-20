<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Read a bounded input stream before allocating a decoded JSON structure. */
final class BoundedJsonBody
{
    private const MAX_DEPTH = 64;

    /** @return array<string, mixed> */
    public function read(Request $request, int $maxBytes): array
    {
        $body = $this->readRaw($request, $maxBytes);
        try {
            $data = json_decode($body, true, self::MAX_DEPTH, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('Send a valid JSON object.');
        }
        // Associative decoding represents both {} and [] as PHP arrays. Check
        // the original root token so a list/scalar cannot act as an API object.
        if (!is_array($data) || !str_starts_with(ltrim($body, " \t\r\n"), '{')) {
            throw new BadRequestHttpException('Send a valid JSON object.');
        }
        return $data;
    }

    /** Also bounds endpoints that accept an empty body without parsing JSON. */
    public function readRaw(Request $request, int $maxBytes): string
    {
        if ($maxBytes < 1) throw new \InvalidArgumentException('The body limit must be positive.');
        $declared = $request->headers->get('Content-Length');
        if (is_string($declared) && ctype_digit($declared) && (int) $declared > $maxBytes) {
            throw new HttpException(413, 'The request body is too large.');
        }

        // Content-Length may be absent or inaccurate. Inspect at most limit+1
        // bytes and never call getContent() without the resource flag here.
        $stream = $request->getContent(true);
        if (!is_resource($stream)) throw new BadRequestHttpException('The request body could not be read.');
        $body = stream_get_contents($stream, $maxBytes + 1);
        if ($body === false) throw new BadRequestHttpException('The request body could not be read.');
        if (strlen($body) > $maxBytes) throw new HttpException(413, 'The request body is too large.');
        return $body;
    }
}
