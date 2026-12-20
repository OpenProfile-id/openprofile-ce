<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Profile;
use App\Entity\User;
use App\Repository\ProfileRepository;
use App\Service\ProfileAccess;
use App\Service\ProfileOrganizationDirectory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

final class ProfileOrganizationController extends AbstractController
{
    #[Route('/api/profiles/{publicId}/organizations/search', name: 'api_profile_organization_search', methods: ['GET'])]
    public function search(
        string $publicId,
        Request $request,
        ProfileRepository $profiles,
        ProfileAccess $access,
        ProfileOrganizationDirectory $directory,
        #[Autowire(service: 'limiter.profile_organization_search')] RateLimiterFactory $limiter,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        $profile = $profiles->findOneBy(['publicId' => $publicId]);
        if (!$profile instanceof Profile) return $this->json(['error' => 'Profile not found.'], 404);
        $access->assertCanEdit($user, $profile);
        if (!$profile->isPerson()) return $this->json(['error' => 'Company suggestions are only available for personal profiles.'], 404);
        $limit = $limiter->create('user:'.$user->getId())->consume();
        if (!$limit->isAccepted()) {
            return $this->json(['error' => 'Too many searches. Please try again in a moment.'], 429, ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
        }
        $query = trim((string) $request->query->get('q', ''));
        if (!mb_check_encoding($query, 'UTF-8') || mb_strlen($query) > 80) return $this->json(['error' => 'Search for a company name or username of up to 80 characters.'], 400);
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        if (str_starts_with($query, '/') || str_starts_with($query, '@')) $query = mb_substr($query, 1);
        if (mb_strlen($query) < 2) return $this->json(['results' => []]);
        return $this->json(['results' => $directory->search($query)]);
    }
}
