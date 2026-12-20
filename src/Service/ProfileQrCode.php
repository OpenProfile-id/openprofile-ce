<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/** Locally generated QR images contain only the canonical public profile URL. */
final class ProfileQrCode
{
    private readonly string $baseUrl;

    public function __construct(string $baseUrl)
    {
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || !is_string($parts['host'] ?? null) || $parts['host'] === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $baseUrl)
            || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('A valid configured public base URL is required for profile QR codes.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function svg(Profile $profile, bool $permanent = false): string
    {
        // Never encode a request Host, query parameter or draft/publication URL.
        // The current registry handle remains authoritative after a rename.
        $url = $permanent ? $this->baseUrl.'/id/'.rawurlencode($profile->getPublicId()) : $this->baseUrl.'/'.rawurlencode($profile->getHandle());
        // BaconQrCode's margin is measured in QR modules, not screen pixels.
        // Four white modules and unmodified square black modules aid scanning.
        $writer = new Writer(new ImageRenderer(new RendererStyle(512, 4), new SvgImageBackEnd()));
        return $writer->writeString($url, 'UTF-8', ErrorCorrectionLevel::M());
    }
}
