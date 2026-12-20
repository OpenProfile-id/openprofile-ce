<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Browser protections belong on error responses as well as successful pages. */
final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire(param: 'kernel.environment')] private readonly string $applicationEnvironment,
        private readonly RequestStack $requestStack,
        #[Autowire('%env(bool:OPENPROFILE_TURNSTILE_ENABLED)%')] private readonly bool $turnstileEnabled = false,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 2048],
            KernelEvents::RESPONSE => ['onResponse', -1024],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getRequest()->attributes->set('_csp_nonce', base64_encode(random_bytes(32)));
        } elseif ($mainRequest = $this->requestStack->getMainRequest()) {
            // Symfony renders errors in a subrequest with fresh attributes.
            // Its inline scripts must use the nonce from the main response CSP.
            $nonce = $mainRequest->attributes->get('_csp_nonce');
            if (is_string($nonce) && $nonce !== '') {
                $event->getRequest()->attributes->set('_csp_nonce', $nonce);
            }
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        $response = $event->getResponse();
        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'no-referrer');
        if (preg_match('~^/(?:admin|account|login/passkey)(?:/|$)~', $request->getPathInfo())) $headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        $route = (string) $request->attributes->get('_route', '');
        $html = str_starts_with((string) $headers->get('Content-Type', ''), 'text/html');
        if ($route === 'public_profile_embed' && $request->attributes->get('_openprofile_public_embed') === true
            && in_array($response->getStatusCode(), [200, 404], true) && $html) {
            // Deliberate exception for one anonymous, script-free representation.
            // Never enable framing of authenticated pages or generic errors.
            $headers->remove('X-Frame-Options');
            $headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
            $headers->set('Content-Security-Policy', "default-src 'none'; style-src 'self'; img-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors *; sandbox allow-popups allow-popups-to-escape-sandbox");
            $headers->set('Cache-Control', 'private, no-store');
            $headers->remove('ETag');
            $headers->remove('Last-Modified');
            return;
        }
        $turnstile = $this->turnstileEnabled && $route === 'app_register';

        // The Symfony development toolbar injects scripts without our nonce.
        // Production and test use the strict policy; development remains usable.
        $scripts = $this->applicationEnvironment === 'dev'
            ? "'self' 'unsafe-inline'"
            : "'self' 'nonce-".$request->attributes->get('_csp_nonce', '')."'";
        $challengeScripts = $turnstile ? ' https://challenges.cloudflare.com' : '';
        $challengeFrames = $turnstile ? "frame-src https://challenges.cloudflare.com; " : '';
        $headers->set('Content-Security-Policy',
            "default-src 'self'; script-src ".$scripts.$challengeScripts."; style-src 'self' 'unsafe-inline'; "
            ."img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; "
            .$challengeFrames."object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'"
        );

        $private = str_starts_with($route, 'api_')
            || str_starts_with($route, 'app_')
            || preg_match('~^/(?:api(?:/|$)|admin(?:/|$)|login$|logout$|register$|forgot-password$|reset-password(?:/|$)|verify-email(?:/|$))~', $request->getPathInfo());
        // HTML contains a per-response nonce. Never reuse that nonce via a cache.
        // Public machine-readable representations retain their existing policy.
        // Errors and redirects on public data routes must not be cached.
        $publicData = str_starts_with($route, 'public_profile_') || $route === 'profile_photo';
        if ($private || $html || ($publicData && !in_array($response->getStatusCode(), [200, 206, 304], true))) {
            $headers->set('Cache-Control', 'private, no-store');
            $headers->remove('ETag');
            $headers->remove('Last-Modified');
        }
        // Clear-Site-Data is emitted by Symfony's validated LogoutEvent via
        // security.firewalls.main.logout.clear_site_data, never inferred from
        // an arbitrary response status or route name.
    }
}
