<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Repository\ProfileRepository;
use App\Service\AccountRequestLimiter;
use App\Service\BoundedJsonBody;
use App\Service\HandlePolicy;
use App\Service\ProfileAccess;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileEmojiPolicy;
use App\Service\ProfileIdGenerator;
use App\Service\ProfileLimits;
use App\Service\ProfilePhotoStorage;
use App\Service\ProfileSocialImage;
use App\Service\ProfileStateSanitizer;
use App\Service\ProfileWriteLimiter;
use App\Service\PublicProfilePayload;
use App\Service\ProfileVerificationManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api')]
final class ProfileApiController extends AbstractController
{
    #[Route('/profiles/{publicId}/state', name: 'api_profile_state', methods: ['PUT'])]
    public function state(
        string $publicId,
        Request $request,
        ProfileRepository $profiles,
        ProfileAccess $access,
        ProfileStateSanitizer $sanitizer,
        HandlePolicy $handles,
        ProfileLimits $limits,
        ProfileWriteLimiter $limiter,
        BoundedJsonBody $bodies,
        EntityManagerInterface $em,
        string $baseUrl,
        PublicProfilePayload $publicPayload,
        ProfileSocialImage $socialImages,
    ): JsonResponse {
        $profile = $profiles->findOneBy(['publicId' => $publicId]);
        if (!$profile instanceof Profile) return $this->json(['error' => 'Profile not found.'], Response::HTTP_NOT_FOUND);
        $user = $this->requireUser();
        $access->assertCanEdit($user, $profile);
        if (!$this->isCsrfTokenValid('profile_state_'.$publicId, (string) $request->headers->get('X-CSRF-TOKEN'))) {
            return $this->json(['error' => 'The request token is invalid. Reload the page and try again.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $limiter->state($user);
            $data = $bodies->read($request, 3 * 1024 * 1024);
            $publicationAction = (string) ($data['publicationAction'] ?? 'preserve');
            if (!in_array($publicationAction, ['preserve', 'publish', 'unpublish'], true)) {
                return $this->json(['error' => 'Invalid publication action.'], Response::HTTP_BAD_REQUEST);
            }
            if ($publicationAction === 'unpublish') {
                // Unpublishing must work even when a draft fails validation.
                $profile->setPublishedData(null);
            } else {
                $draft = $sanitizer->sanitizeDraft($profile, is_array($data['draft'] ?? null) ? $data['draft'] : []);
                $newHandle = $handles->normalize((string) ($draft['handle'] ?? $profile->getHandle()));
                if (!$profiles->isHandleAvailable($newHandle, $profile)) {
                    return $this->json(['error' => 'This OpenProfile address is already in use.', 'field' => 'handle'], Response::HTTP_CONFLICT);
                }
                if ($profile->getHandle() !== $newHandle) {
                    $limits->assertCanRename($profile, $newHandle);
                    $limiter->rename($user);
                    $profile->setHandle($newHandle);
                    $profile->refreshPublishedAddress($baseUrl);
                }
                $draft['handle'] = $newHandle;
                $profile->setDraftData($draft);

                // A rename updates only the address. Rebuild public data from the
                // private draft exclusively on an explicit publication request.
                if ($publicationAction === 'publish') {
                    $profile->setPublishedData($sanitizer->publishFromDraft($profile, $draft));
                }
            }
            $em->flush();
            if ($publicationAction === 'publish') $socialImages->warm($profile);

            // Return the same public data as the public routes and bootstrap.
            // This canonicalizes a copy, never the stored publication or draft.
            $published = $publicPayload->forProfile($profile);

            return $this->json([
                'ok' => true,
                'profileId' => $profile->getPublicId(),
                'handle' => $profile->getHandle(),
                // Doctrine's DATETIME mapping persists seconds, so the token
                // must match a newly hydrated bootstrap after this response.
                'generation' => 'server-'.$profile->getUpdatedAt()->format('U').'000000',
                'draft' => $profile->getDraftData(),
                'published' => $published === null ? null : [
                    'payload' => $published,
                    'theme' => $profile->getPublishedTheme(),
                    'at' => $profile->getPublishedAt()?->format(DATE_ATOM) ?? $profile->getUpdatedAt()->format(DATE_ATOM),
                ],
                'savedAt' => $profile->getUpdatedAt()->format(DATE_ATOM),
                'publishedAt' => $profile->getPublishedAt()?->format(DATE_ATOM),
            ]);
        } catch (UniqueConstraintViolationException) {
            // The registry constraint also protects simultaneous claims after
            // both requests passed the availability check.
            return $this->json(['error' => 'This OpenProfile address is already in use.', 'field' => 'handle'], Response::HTTP_CONFLICT);
        } catch (BadRequestHttpException|\JsonException|\InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (HttpExceptionInterface $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode(), $exception->getHeaders());
        }
    }

    #[Route('/profiles/{publicId}', name: 'api_profile_delete', methods: ['DELETE'])]
    public function delete(
        string $publicId,
        Request $request,
        ProfileRepository $profiles,
        ProfileAccess $access,
        ProfilePhotoStorage $photos,
        ProfileVerificationManager $verifications,
        EntityManagerInterface $em,
    ): JsonResponse {
        $profile = $profiles->findOneBy(['publicId' => $publicId]);
        if (!$profile instanceof Profile) return $this->json(['error' => 'Profile not found.'], Response::HTTP_NOT_FOUND);
        $access->assertCanDelete($this->requireUser(), $profile);
        if (!$this->isCsrfTokenValid('profile_delete_'.$publicId, (string) $request->headers->get('X-CSRF-TOKEN'))) {
            return $this->json(['error' => 'The request token is invalid.'], Response::HTTP_FORBIDDEN);
        }
        $photos->purge($profile);
        $verifications->purge($profile);
        $profile->softDelete();
        $em->flush();
        return $this->json(['ok' => true]);
    }

    #[Route('/organizations', name: 'api_organization_create', methods: ['POST'])]
    public function createOrganization(
        Request $request,
        ProfileRepository $profiles,
        ProfileIdGenerator $ids,
        ProfileDraftFactory $drafts,
        HandlePolicy $handles,
        ProfileLimits $limits,
        AccountRequestLimiter $limiter,
        BoundedJsonBody $bodies,
        EntityManagerInterface $em,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('organization_create', (string) $request->headers->get('X-CSRF-TOKEN'))) {
            return $this->json(['error' => 'The request token is invalid.'], Response::HTTP_FORBIDDEN);
        }
        try {
            $user = $this->requireUser();
            $limiter->profileCreation($request, $user);
            $limits->assertCanCreate($user);
            $data = $bodies->read($request, 16 * 1024);
        } catch (\JsonException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (HttpExceptionInterface $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode(), $exception->getHeaders());
        }
        $name = trim((string) ($data['name'] ?? ''));
        $handle = $handles->normalize((string) ($data['handle'] ?? ''));
        if ($name === '' || mb_strlen($name) > 200) return $this->json(['error' => 'Enter an organization name.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        if (ProfileEmojiPolicy::containsEmoji($name)) return $this->json(['error' => ProfileEmojiPolicy::MESSAGE, 'field' => 'name'], Response::HTTP_UNPROCESSABLE_ENTITY);
        if (($error = $handles->error($handle)) !== null) return $this->json(['error' => $error], Response::HTTP_UNPROCESSABLE_ENTITY);
        if (!$profiles->isHandleAvailable($handle)) return $this->json(['error' => 'This OpenProfile address is already in use.'], Response::HTTP_CONFLICT);

        $profile = new Profile($ids->generate(ProfileType::Organization), ProfileType::Organization, $handle);
        $profile->setDraftData($drafts->create(ProfileType::Organization, $handle, $name));
        $membership = new ProfileMembership($user, $profile, MembershipRole::Owner);
        $em->persist($profile);
        $em->persist($membership);
        try {
            $em->flush();
        } catch (UniqueConstraintViolationException) {
            return $this->json(['error' => 'This OpenProfile address is already in use.', 'field' => 'handle'], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'ok' => true,
            'profile' => [
                'id' => $profile->getPublicId(),
                'profileId' => $profile->getPublicId(),
                'type' => 'organization',
                'name' => $name,
                'handle' => $handle,
            ],
        ], Response::HTTP_CREATED);
    }

    private function requireUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        return $user;
    }
}
