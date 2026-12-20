<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Profiler\Profiler;

/** Never collect private admin pages/forms in the Symfony development profiler. */
final class AdminPrivacySubscriber implements EventSubscriberInterface
{
    public function __construct(#[Autowire(service: 'profiler')] private readonly ?Profiler $profiler = null) {}
    public static function getSubscribedEvents(): array { return [KernelEvents::REQUEST => ['onRequest', 4096]]; }
    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && preg_match('~^/admin(?:/|$)~', $event->getRequest()->getPathInfo())) $this->profiler?->disable();
    }
}
