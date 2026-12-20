<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Security\TwoFactorSession;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/** Gate every application request after the firewall, not just the login UI. */
final class TwoFactorSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Security $security, private readonly TwoFactorSession $state, private readonly UrlGeneratorInterface $urls) {}
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['guard', -16], LoginSuccessEvent::class => ['login', 0]];
    }
    public function login(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->hasSession()) return;
        $this->state->clear($request->getSession());
        // A remembered login and a password login both start without a verified factor.
        // Preserve Symfony's target/remember-me response; the next request is gated.
    }
    public function guard(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route', '');
        if ($route === '' || in_array($route, ['app_logout', 'app_two_factor_challenge', 'public_profile_embed', 'public_profile_embed_photo', 'public_profile_embed_data', 'public_profile_webfinger', 'public_mcp', 'public_sitemap', 'public_sitemap_page', 'public_robots'], true)) return;
        // Resolve the lazy firewall before any application controller can run.
        $user = $this->security->getUser();
        if (!$user instanceof User) return;
        $admin = str_starts_with($route, 'admin_') || preg_match('~^/admin(?:/|$)~', $request->getPathInfo());
        if ($user->isTwoFactorEnabled() && (!$this->security->isGranted('IS_AUTHENTICATED_FULLY') || !$request->hasSession() || !$this->state->isVerified($request->getSession(), $user))) {
            if ($admin && $request->hasSession()) $request->getSession()->set(TwoFactorSession::ADMIN_TARGET, true);
            if (str_starts_with($route, 'api_') || str_starts_with($request->getPathInfo(), '/api/')) {
                $event->setResponse(new JsonResponse(['error' => 'two_factor_required'], 403, ['Cache-Control'=>'private, no-store']));
            } else {
                $event->setResponse(new RedirectResponse($this->urls->generate('app_two_factor_challenge'), 303, ['Cache-Control'=>'private, no-store']));
            }
            return;
        }
        if ($admin && in_array('ROLE_ADMIN', $user->getRoles(), true) && !$user->isTwoFactorEnabled()) {
            $request->getSession()->set(TwoFactorSession::ADMIN_TARGET, true);
            $event->setResponse(new RedirectResponse($this->urls->generate('app_two_factor_settings'), 303, ['Cache-Control'=>'private, no-store']));
        }
    }
}
