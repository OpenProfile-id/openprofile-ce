<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;

/** Only an allowlist from the published snapshot. No photos, contact details, proofs or drafts. */
final class WalletPassData
{
    public function __construct(private readonly string $baseUrl, private readonly string $instanceName) {}

    public function stableUrl(Profile $profile): string
    {
        return rtrim($this->baseUrl, '/').'/id/'.rawurlencode($profile->getPublicId());
    }

    public function forProfile(Profile $profile): ?array
    {
        if (!$profile->isPublished()) return null;
        $published = $profile->getPublicPayload() ?? [];
        return [
            'id' => $profile->getPublicId(),
            'name' => self::text($profile->getPublicDisplayName(), 100) ?: $profile->getHandle(),
            'role' => self::text($published[$profile->isOrganization() ? 'tagline' : 'jobTitle'] ?? '', 100),
            'company' => $profile->isOrganization() ? '' : self::text($published['organization'] ?? '', 100),
            'url' => $this->stableUrl($profile),
            'profileUrl' => rtrim($this->baseUrl, '/').'/'.rawurlencode($profile->getHandle()),
            'brand' => self::text($this->instanceName, 50) ?: 'OpenProfile',
        ];
    }

    private static function text(mixed $value, int $max): string
    {
        if (!is_string($value)) return '';
        $value = trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value) ?? '');
        preg_match('/^.{0,'.$max.'}/us', $value, $match);
        return $match[0] ?? '';
    }
}
