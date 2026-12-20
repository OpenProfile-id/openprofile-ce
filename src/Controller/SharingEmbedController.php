<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ProfileRepository;
use App\Service\ProfileSharing;
use App\Service\ProfileThumbnail;
use App\Service\PublicResponseRevalidation;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Anonymous, read-only embedding; existing HTML embeds remain supported. */
final class SharingEmbedController extends AbstractController
{
    #[Route('/id/{publicId}/embed', name: 'public_profile_embed', requirements: ['publicId' => ProfileSharing::ID_PATTERN], methods: ['GET'], stateless: true)]
    public function card(string $publicId, Request $request, ProfileRepository $profiles, ProfileSharing $sharing): Response
    {
        $profile = $profiles->findPublishedByPublicId($publicId);
        $card = $profile === null ? null : $sharing->card($profile);
        $theme = ProfileSharing::theme(is_string($request->query->all()['theme'] ?? null) ? $request->query->all()['theme'] : 'light');
        // Only this deliberately isolated template may be framed, including its
        // generic unavailable state. Error pages and the rest of the site may not.
        $response = $this->render('public/embed.html.twig', ['card' => $card, 'theme' => $theme, 'publicId' => $publicId], new Response('', $card === null ? 404 : 200, ['Content-Type' => 'text/html; charset=UTF-8']));
        $request->attributes->set('_openprofile_public_embed', true);
        $request->attributes->set('_disable_toolbar', true);
        return $response;
    }

    #[Route('/id/{publicId}/embed.json', name: 'public_profile_embed_data', requirements: ['publicId' => ProfileSharing::ID_PATTERN], methods: ['GET'], stateless: true)]
    public function data(string $publicId, Request $request, ProfileRepository $profiles, ProfileSharing $sharing): JsonResponse
    {
        $profile = $profiles->findPublishedByPublicId($publicId);
        $card = $profile === null ? null : $sharing->card($profile);
        $response = new JsonResponse($card ?? ['error' => 'profile_unavailable'], $card === null ? 404 : 200, self::publicHeaders());
        PublicResponseRevalidation::apply($request, $response);
        return $response;
    }

    #[Route('/id/{publicId}/embed/photo', name: 'public_profile_embed_photo', requirements: ['publicId' => ProfileSharing::ID_PATTERN], methods: ['GET'], stateless: true)]
    public function photo(string $publicId, Request $request, ProfileRepository $profiles, ProfileSharing $sharing, ProfileThumbnail $thumbnails): Response
    {
        $profile = $profiles->findPublishedByPublicId($publicId);
        $photo = $profile === null ? null : $sharing->publishedPhoto($profile);
        if ($photo === null) return new Response('Photo not available.', 404, ['Content-Type' => 'text/plain; charset=UTF-8', ...self::publicHeaders()]);
        $photo = $thumbnails->forDisplay($photo, ($request->query->all()['size'] ?? null) === '320');
        $headers = ['Content-Type' => $photo['mime'], ...self::publicHeaders()];
        $response = isset($photo['path'])
            ? new BinaryFileResponse($photo['path'], 200, $headers, false, null, false, false)
            : new Response($photo['bytes'], 200, $headers);
        return PublicResponseRevalidation::apply($request, $response);
    }

    /** CORS is intentionally limited to the public card's allowlisted data and photo. */
    private static function publicHeaders(): array
    {
        return ['Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive'];
    }
}
