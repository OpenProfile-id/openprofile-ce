<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ProfileAddressRedirector
{
    public function __construct(
        private readonly RequestStack $requests,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    public function redirect(Profile $profile, string $requestedHandle): ?RedirectResponse
    {
        if ($requestedHandle === $profile->getHandle()) return null;

        $request = $this->requests->getCurrentRequest();
        $route = $request?->attributes->get('_route');
        if (!is_string($route) || !str_starts_with($route, 'public_profile')) {
            throw new \LogicException('Profile redirects require a public profile route.');
        }

        $parameters = $request->attributes->get('_route_params', []);
        $parameters['handle'] = $profile->getHandle();
        // Route parameters win over query keys, so ?handle=... cannot change
        // the redirect target. Extension/format and unrelated queries survive.
        $parameters += $request->query->all();
        $location = $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);
        $response = new RedirectResponse($location, Response::HTTP_MOVED_PERMANENTLY);
        // 301 communicates a permanent address change. Revalidate the mapping
        // on future requests so another rename (or unpublish) never leaves a
        // cached redirect chain or a loop when the owner reclaims an old name.
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
