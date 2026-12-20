<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Profile;
use App\Service\BoundedJsonBody;
use App\Service\ProfileVerificationManager;
use App\Service\PublicProfileProofs;
use App\Service\VerificationProviderConfig;
use App\Service\VerificationRequestGuard;
use App\Service\WebsiteVerification;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/profiles/{publicId}/verification')]
final class VerificationController extends AbstractController
{
    public function __construct(
        private readonly VerificationRequestGuard $guard,
        private readonly ProfileVerificationManager $verification,
        private readonly VerificationProviderConfig $providers,
        private readonly BoundedJsonBody $bodies,
        private readonly WebsiteVerification $websites,
    ) {}

    #[Route('', name: 'api_profile_verification', methods: ['GET'])]
    public function index(string $publicId, Request $request): JsonResponse
    {
        return $this->state($this->guard->profile($publicId, $request, false, false));
    }

    #[Route('/evidence/{id}', name: 'api_profile_verification_visibility', requirements: ['id' => '[a-f0-9]{32}'], methods: ['PATCH'])]
    public function visibility(string $publicId, string $id, Request $request): JsonResponse
    {
        $profile = $this->guard->profile($publicId, $request, true, false);
        $body = $this->bodies->read($request, 2048);
        if (!is_bool($body['public'] ?? null)) throw new BadRequestHttpException('Public must be true or false.');
        if ($body['public']) $this->guard->user();
        $record = $this->verification->findByIdFor($profile, $id);
        if ($record === null) return $this->json(['error' => 'Evidence not found.'], 404);
        $this->verification->setVisibility($record, $body['public']);
        return $this->state($profile);
    }

    #[Route('/evidence/{id}', name: 'api_profile_verification_revoke', requirements: ['id' => '[a-f0-9]{32}'], methods: ['DELETE'])]
    public function revoke(string $publicId, string $id, Request $request): JsonResponse
    {
        $profile = $this->guard->profile($publicId, $request, true, false);
        $this->bodies->readRaw($request, 2048);
        $record = $this->verification->findByIdFor($profile, $id);
        if ($record === null) return $this->json(['error' => 'Evidence not found.'], 404);
        $this->verification->revoke($record);
        return $this->state($profile);
    }

    private function state(Profile $profile): JsonResponse
    {
        $evidence = $this->verification->evidenceFor($profile);
        $websites = $this->websites->savedLinks($profile);
        foreach ($websites as &$link) {
            $link['evidenceIds'] = [];
            $url = PublicProfileProofs::websiteUrl($link['url']);
            if ($url === null) continue;
            foreach ($evidence as $proof) {
                if ($proof['kind'] === 'website' && $proof['status'] !== 'revoked'
                    && $url === PublicProfileProofs::websiteUrl($proof['url'] ?? null)
                    && $url === PublicProfileProofs::websiteUrl($proof['subject'] ?? null)) {
                    $link['evidenceIds'][] = $proof['id'];
                }
            }
        }
        unset($link);
        return $this->json(['providers' => $this->providers->status(), 'evidence' => $evidence, 'websites' => $websites]);
    }
}
