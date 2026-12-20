<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Profiler\Profiler;

/** One-use challenge credentials must not be persisted by the development profiler. */
final class RegistrationPrivacySubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%env(bool:OPENPROFILE_TURNSTILE_ENABLED)%')] private readonly bool $turnstileEnabled = false,
        #[Autowire(service: 'profiler')] private readonly ?Profiler $profiler = null,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 4096]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        $registration = $this->turnstileEnabled && in_array($request->getPathInfo(), ['/register', '/register.html'], true);
        if ($registration || $request->request->has('cf-turnstile-response') || preg_match('~^/(?:account|login/passkey)(?:/|$)~', $request->getPathInfo())) {
            $this->profiler?->disable();
        }
    }
}
