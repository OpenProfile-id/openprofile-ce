<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Profiler\Profiler;

/** A development profiler must not persist one-use verification credentials. */
final class VerificationPrivacySubscriber implements EventSubscriberInterface
{
    public function __construct(#[Autowire(service: 'profiler')] private readonly ?Profiler $profiler = null) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => [['onRequest', 4096], ['onSessionRequest', -64]]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && preg_match('~^/(?:mcp$|api/profiles/[^/]+/verification(?:/|$)|verification/oauth(?:/|$)|id/(?:per|org)_[a-z0-9_]{1,36}/embed(?:/photo|\.json)?$)~', $event->getRequest()->getPathInfo())) {
            $this->profiler?->disable();
        }
    }

    public function onSessionRequest(RequestEvent $event): void
    {
        if ($this->profiler === null || !$event->isMainRequest()) return;
        $request = $event->getRequest();
        // The isolated public embed must remain stateless even when the owner
        // previews it from an authenticated workspace with a session cookie.
        if (in_array($request->attributes->get('_route'), ['public_profile_embed', 'public_profile_embed_photo', 'public_profile_embed_data', 'public_mcp'], true)) return;
        // A second tab opened during OAuth must not make the session collector
        // persist the still-live PKCE verifier on an unrelated editor request.
        // Run after SessionListener; never create a session for a public visit.
        if (!$request->hasPreviousSession() || !$request->hasSession()) return;
        $pending = $request->getSession()->get('openprofile.verification.oauth');
        if (is_array($pending) && ($pending['expiresAt'] ?? 0) > time()) $this->profiler->disable();
    }
}
