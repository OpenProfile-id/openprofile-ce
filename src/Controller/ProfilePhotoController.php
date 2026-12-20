<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Profile;
use App\Entity\User;
use App\Repository\ProfileMembershipRepository;
use App\Repository\ProfileRepository;
use App\Service\ProfileAccess;
use App\Service\ProfilePhotoStorage;
use App\Service\PublicResponseRevalidation;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class ProfilePhotoController extends AbstractController
{
    #[Route('/api/profiles/{publicId}/photo', name: 'api_profile_photo_upload', methods: ['POST'], requirements: ['publicId' => ProfilePhotoStorage::PROFILE_ID_PATTERN])]
    public function upload(
        string $publicId,
        Request $request,
        ProfileRepository $profiles,
        ProfileAccess $access,
        ProfilePhotoStorage $photos,
        #[Autowire(service: 'limiter.profile_photo')] RateLimiterFactory $photoLimiter,
    ): JsonResponse {
        $profile = $profiles->findOneBy(['publicId' => $publicId]);
        $user = $this->getUser();
        if (!$profile instanceof Profile || $profile->isDeleted() || !$user instanceof User) {
            return $this->uploadResponse(['error' => 'Profile not found.'], 404);
        }
        try {
            $access->assertCanEdit($user, $profile);
        } catch (AccessDeniedHttpException) {
            return $this->uploadResponse(['error' => 'Profile not found.'], 404);
        }
        if (!$this->isCsrfTokenValid('profile_state_'.$publicId, (string) $request->headers->get('X-CSRF-TOKEN'))) {
            return $this->uploadResponse(['error' => 'The request token is invalid. Reload the page and try again.'], 403);
        }
        $limit = $photoLimiter->create('user:'.$user->getId())->consume();
        if (!$limit->isAccepted()) {
            $response = $this->uploadResponse(['error' => 'Too many image uploads. Please wait before trying again.'], 429);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));
            return $response;
        }
        $upload = $request->files->get('photo');
        if (!$upload instanceof UploadedFile) {
            return $this->uploadResponse(['error' => 'Choose a JPG, PNG or WebP image to upload.'], 400);
        }
        try {
            return $this->uploadResponse(['ok' => true, 'photo' => $photos->store($profile, $upload)], 201);
        } catch (HttpExceptionInterface $exception) {
            return $this->uploadResponse(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (\InvalidArgumentException $exception) {
            return $this->uploadResponse(['error' => $exception->getMessage()], 422);
        }
    }

    #[Route('/media/profiles/{publicId}/{filename}', name: 'profile_photo', methods: ['GET', 'HEAD'], requirements: ['publicId' => ProfilePhotoStorage::PROFILE_ID_PATTERN, 'filename' => ProfilePhotoStorage::FILENAME_PATTERN])]
    public function image(
        string $publicId,
        string $filename,
        Request $request,
        ProfileRepository $profiles,
        ProfileMembershipRepository $memberships,
        ProfilePhotoStorage $photos,
    ): Response {
        $profile = $profiles->findOneBy(['publicId' => $publicId]);
        if (!$profile instanceof Profile || $profile->isDeleted()) return $this->imageNotFound();
        $path = $photos->resolve($profile, $filename);
        if ($path === null) return $this->imageNotFound();

        $isPublishedPhoto = $profile->isPublished()
            && ($profile->getPublishedData()['photo'] ?? null) === $photos->url($profile, $filename);
        if (!$isPublishedPhoto) {
            $user = $this->getUser();
            if (!$user instanceof User || $memberships->findMembership($user, $profile) === null) return $this->imageNotFound();
        }

        // Every request re-checks publication and membership, including a URL
        // that used to be public. Only a currently public file may return 304.
        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => $photos->mimeType($filename),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], false, ResponseHeaderBag::DISPOSITION_INLINE, false, false);
        return $isPublishedPhoto ? PublicResponseRevalidation::apply($request, $response, immutablePhoto: true) : $response;
    }

    private function uploadResponse(array $data, int $status): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }

    private function imageNotFound(): Response
    {
        return new Response('Photo not found.', 404, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
