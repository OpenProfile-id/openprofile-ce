<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Profile;
use App\Repository\ProfileRepository;
use App\Service\ProfileAddressRedirector;
use App\Service\ProfileFormatter;
use App\Service\ProfileQrCode;
use App\Service\ProfileSocialImage;
use App\Service\ProfileTeamDirectory;
use App\Service\PublicOutputCache;
use App\Service\PublicProfilePayload;
use App\Service\PublicProfileProofs;
use App\Service\PublicResponseRevalidation;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class PublicProfileController extends AbstractController
{
    private const HANDLE_REQUIREMENT = '[a-z0-9][a-z0-9-]{1,28}[a-z0-9]';
    private const PUBLIC_ID_REQUIREMENT = '(?:per|org)_[a-z0-9_]{1,36}';

    public function __construct(
        private readonly ProfileAddressRedirector $addresses,
        private readonly PublicProfilePayload $publicPayload,
        private readonly ProfileTeamDirectory $teams,
        private readonly PublicOutputCache $cache,
    ) {}

    /** A permanent, human-readable entry point for wallet QR codes. */
    #[Route('/id/{publicId}', name: 'public_profile_id_redirect', requirements: ['publicId' => self::PUBLIC_ID_REQUIREMENT], methods: ['GET'], priority: 40)]
    public function profileById(string $publicId, ProfileRepository $profiles): Response
    {
        $profile = $this->publishedById($publicId, $profiles);
        $response = $this->redirectToRoute('public_profile', ['handle' => $profile->getHandle()]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/id/{publicId}.qr', name: 'public_profile_id_qr', requirements: ['publicId' => self::PUBLIC_ID_REQUIREMENT], methods: ['GET'], priority: 40)]
    public function qrById(string $publicId, Request $request, ProfileRepository $profiles, ProfileQrCode $qr): Response
    {
        $profile = $this->publishedById($publicId, $profiles);
        return $this->qrResponse($profile, $request, $qr, $profile->getPublicId().'-qr.svg');
    }

    #[Route('/{handle}.qr', name: 'public_profile_qr', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 40)]
    public function qr(string $handle, Request $request, ProfileRepository $profiles, ProfileQrCode $qr): Response
    {
        $profile = $this->published($handle, $profiles);
        if (($redirect = $this->addresses->redirect($profile, $handle)) !== null) return $redirect;
        return $this->qrResponse($profile, $request, $qr, $profile->getHandle().'-qr.svg');
    }

    #[Route('/{handle}/social.png', name: 'public_profile_social_image', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 40)]
    public function socialImage(string $handle, Request $request, ProfileRepository $profiles, ProfileSocialImage $images): Response
    {
        $profile = $this->published($handle, $profiles);
        if (($redirect = $this->addresses->redirect($profile, $handle)) !== null) return $redirect;
        $png = $images->png($profile);
        if ($png === null) return new RedirectResponse(ProfileSocialImage::FALLBACK, 302, ['Cache-Control' => 'private, no-store']);

        return PublicResponseRevalidation::apply($request, new Response($png, 200, ['Content-Type' => 'image/png']));
    }

    #[Route('/id/{publicId}.jscontact.json', name: 'public_profile_id_jscontact', requirements: ['publicId' => self::PUBLIC_ID_REQUIREMENT], methods: ['GET'], priority: 40)]
    public function jsContactById(string $publicId, Request $request, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        [$profile, $evidence] = $this->publication($profiles, $publicId, byId: true);
        return $this->formattedResponse($request, $profile, $evidence, 'jscontact.json', $formatter, $profile->getPublicId().'.jscontact.json');
    }

    #[Route('/id/{publicId}.{format}', name: 'public_profile_id_format', requirements: ['publicId' => self::PUBLIC_ID_REQUIREMENT, 'format' => 'json|jsonld|md|vcf'], methods: ['GET'], priority: 30)]
    public function formatById(string $publicId, string $format, Request $request, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        [$profile, $evidence] = $this->publication($profiles, $publicId, byId: true);
        return $this->formattedResponse($request, $profile, $evidence, $format, $formatter, $profile->getPublicId().'.'.$format);
    }

    #[Route('/{handle}.asc', name: 'public_profile_pgp', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 40)]
    public function pgp(string $handle, Request $request, ProfileRepository $profiles): Response
    {
        [$profile, $evidence] = $this->publication($profiles, $handle);
        $payload = $this->publicPayload->forProfile($profile, $evidence) ?? [];
        $armored = (string) ($payload['pgp']['armored'] ?? $payload['pgp']['key'] ?? '');
        if ($armored === '') {
            throw $this->createNotFoundException('No public PGP key is published for this profile.');
        }
        if (($redirect = $this->addresses->redirect($profile, $handle)) !== null) return $redirect;

        return PublicResponseRevalidation::apply($request, $this->fileResponse(rtrim($armored)."\n", 'application/pgp-keys; charset=utf-8', $handle.'.asc'));
    }

    #[Route('/{handle}.jscontact.json', name: 'public_profile_jscontact', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 40)]
    public function jsContact(string $handle, Request $request, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        [$profile, $evidence] = $this->publication($profiles, $handle);
        if (($redirect = $this->addresses->redirect($profile, $handle)) !== null) return $redirect;
        return $this->formattedResponse($request, $profile, $evidence, 'jscontact.json', $formatter, $handle.'.jscontact.json');
    }

    #[Route('/{handle}.{format}', name: 'public_profile_format', requirements: ['handle' => self::HANDLE_REQUIREMENT, 'format' => 'json|jsonld|md|vcf'], methods: ['GET'], priority: 30)]
    public function format(string $handle, string $format, Request $request, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        [$profile, $evidence] = $this->publication($profiles, $handle);
        if (($redirect = $this->addresses->redirect($profile, $handle)) !== null) return $redirect;
        return $this->formattedResponse($request, $profile, $evidence, $format, $formatter, $handle.'.'.$format);
    }

    #[Route('/{handle}/career', name: 'public_profile_career', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 20)]
    public function career(string $handle, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        return $this->extension($handle, 'career', 'public/career.html.twig', $profiles, $formatter);
    }

    #[Route('/{handle}/wallet', name: 'public_profile_wallet', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 20)]
    public function wallet(string $handle, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        return $this->extension($handle, 'wallet', 'public/wallet.html.twig', $profiles, $formatter);
    }

    #[Route('/{handle}/projects', name: 'public_profile_projects', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 20)]
    public function projects(string $handle, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        return $this->extension($handle, 'projects', 'public/projects.html.twig', $profiles, $formatter);
    }

    #[Route('/{handle}/publications', name: 'public_profile_publications', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 20)]
    public function publications(string $handle, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        return $this->extension($handle, 'publications', 'public/publications.html.twig', $profiles, $formatter);
    }

    #[Route('/{handle}/services', name: 'public_profile_services', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 20)]
    public function services(string $handle, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        return $this->extension($handle, 'services', 'public/services.html.twig', $profiles, $formatter);
    }

    #[Route('/{handle}/team', name: 'public_profile_team', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 20)]
    public function team(string $handle, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        return $this->extension($handle, 'team', 'public/team.html.twig', $profiles, $formatter);
    }

    #[Route('/{handle}/imprint', name: 'public_profile_imprint', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: 20)]
    public function imprint(string $handle, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        [$profile, $evidence] = $this->publication($profiles, $handle);
        $payload = $this->publicPayload->forProfile($profile, $evidence) ?? [];
        if (empty($payload['legalNotice']['text'])) throw $this->createNotFoundException('No legal notice is published for this profile.');
        if (($redirect = $this->addresses->redirect($profile, $handle)) !== null) return $redirect;
        return $this->publicResponse($this->renderView('public/imprint.html.twig', [
            'profile' => $profile,
            'payload' => $payload,
            'jsonld' => $this->output($payload, 'jsonld', $formatter)[0],
        ]));
    }

    #[Route('/{handle}', name: 'public_profile', requirements: ['handle' => self::HANDLE_REQUIREMENT], methods: ['GET'], priority: -100)]
    public function profile(string $handle, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        [$profile, $evidence] = $this->publication($profiles, $handle);
        if (($redirect = $this->addresses->redirect($profile, $handle)) !== null) return $redirect;
        $payload = $this->publicPayload->forProfile($profile, $evidence) ?? [];
        return $this->publicResponse($this->renderView('public/profile.html.twig', [
            'profile' => $profile,
            'payload' => $payload,
            'profileHeader' => $this->header($profile, $payload, 'profile'),
            'websiteLinkProofs' => PublicProfileProofs::websiteLinks($payload),
            'jsonld' => $this->output($payload, 'jsonld', $formatter)[0],
        ]));
    }

    private function extension(string $handle, string $key, string $template, ProfileRepository $profiles, ProfileFormatter $formatter): Response
    {
        [$profile, $evidence] = $this->publication($profiles, $handle);
        $payload = $this->publicPayload->forProfile($profile, $evidence) ?? [];
        if ($key === 'team' && !$profile->isOrganization()) throw $this->createNotFoundException('Team pages are only available for organizations.');
        if (empty($payload['extensions'][$key]['enabled'])) throw $this->createNotFoundException('This profile extension is not published.');
        if (($redirect = $this->addresses->redirect($profile, $handle)) !== null) return $redirect;
        return $this->publicResponse($this->renderView($template, [
            'profile' => $profile,
            'payload' => $payload,
            'extension' => $payload['extensions'][$key],
            'profileHeader' => $this->header($profile, $payload, $key),
            'teamPhotos' => $key === 'team' ? $this->teams->photoUrls($payload['extensions']['team']['items'] ?? []) : [],
            'jsonld' => $this->output($payload, 'jsonld', $formatter)[0],
        ]));
    }

    private function published(string $handle, ProfileRepository $profiles): Profile
    {
        $profile = $profiles->findPublishedByCurrentOrPreviousHandle(mb_strtolower($handle));
        if (!$profile instanceof Profile) throw $this->createNotFoundException('This OpenProfile is not available.');
        return $profile;
    }

    private function publishedById(string $publicId, ProfileRepository $profiles): Profile
    {
        $profile = $profiles->findPublishedByPublicId($publicId);
        if (!$profile instanceof Profile) throw $this->createNotFoundException('This OpenProfile is not available.');
        return $profile;
    }

    /** @return array{Profile, bool} */
    private function publication(ProfileRepository $profiles, string $address, bool $byId = false): array
    {
        return $profiles->forPublicOutput($address, $byId) ?? throw $this->createNotFoundException('This OpenProfile is not available.');
    }

    private function publicResponse(string $body): Response
    {
        $response = new Response($body);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    private function formattedResponse(Request $request, Profile $profile, bool $evidence, string $format, ProfileFormatter $formatter, string $filename): Response
    {
        [$body, $type] = $this->output($this->publicPayload->forProfile($profile, $evidence) ?? [], $format, $formatter);
        return PublicResponseRevalidation::apply($request, $this->fileResponse($body, $type, $filename));
    }

    /** @param array<string,mixed> $payload */
    private function header(Profile $profile, array $payload, string $tab): \Twig\Markup
    {
        // This fragment has no nonce, session data or team photos. Paths can vary by mount.
        $path = $this->generateUrl('public_profile', ['handle' => $profile->getHandle()]);
        $html = $this->cache->remember('header-v3', [$profile->getPublicId(), $path, $tab, $payload],
            fn () => $this->renderView('public/_profile_header.html.twig', [
                'profile' => $profile, 'payload' => $payload, 'activeExtension' => $tab,
                'pathSuffix' => $tab === 'profile' ? '' : '/'.$tab,
            ])
        );
        return new \Twig\Markup($html, 'UTF-8');
    }

    /** @param array<string,mixed> $payload
     *  @return array{string,string}
     */
    private function output(array $payload, string $format, ProfileFormatter $formatter): array
    {
        return $this->cache->remember('export', [$format, $payload], static fn () => match ($format) {
            'json' => [$formatter->json($payload), 'application/json; charset=utf-8'],
            'jsonld' => [$formatter->jsonLd($payload), 'application/ld+json; charset=utf-8'],
            'md' => [$formatter->markdown($payload), 'text/markdown; charset=utf-8'],
            'vcf' => [$formatter->vCard($payload), 'text/vcard; charset=utf-8'],
            'jscontact.json' => [$formatter->jsContact($payload), 'application/jscontact+json; charset=utf-8'],
        }, minimumBytes: PublicOutputCache::MIN_FORMAT_BYTES);
    }

    private function qrResponse(Profile $profile, Request $request, ProfileQrCode $qr, string $filename): Response
    {
        $svg = $this->cache->remember('qr', [$profile->getHandle()], static fn () => $qr->svg($profile), 86400);
        $response = $this->fileResponse($svg, 'image/svg+xml; charset=utf-8', $filename);
        if (($request->query->all()['download'] ?? null) === '1') {
            $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename));
        }
        return PublicResponseRevalidation::apply($request, $response);
    }

    private function fileResponse(string $body, string $contentType, string $filename): Response
    {
        $response = new Response($body);
        $response->headers->set('Content-Type', $contentType);
        $response->headers->set('Content-Disposition', 'inline; filename="'.$filename.'"');
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
