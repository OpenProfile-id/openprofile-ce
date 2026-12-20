<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;

/** Makes a safe publication copy and adds live, server-owned evidence. */
final class PublicProfilePayload
{
    public function __construct(private readonly ProfileVerificationManager $verifications) {}

    /** @return array<string, mixed>|null */
    public function forProfile(Profile $profile, bool $hasEvidence = true): ?array
    {
        $payload = $profile->getPublicPayload();
        if ($payload === null) return null;
        $payload = ProfileInterests::cleanPayload($payload, $profile->isPerson());

        // A saved JSON snapshot can never grant a verification. In particular,
        // revocations and expiry take effect without republishing the profile.
        unset($payload['proofs']);
        if (!$hasEvidence) return $payload;
        $proofs = PublicProfileProofs::read(['proofs' => $this->verifications->publicFor($profile)]);
        if ($proofs !== []) $payload['proofs'] = $proofs;

        return $payload;
    }
}
