<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Fail closed for common accidental deployment of development configuration. */
final class ProductionSafetySubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire(param: 'kernel.environment')] private readonly string $applicationEnvironment,
        #[Autowire(param: 'kernel.debug')] private readonly bool $applicationDebug,
        #[Autowire(env: 'APP_SECRET'), \SensitiveParameter] private readonly string $appSecret,
        private readonly string $baseUrl,
        private readonly LoggerInterface $logger,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 1024]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $this->applicationEnvironment !== 'prod') return;
        $url = parse_url($this->baseUrl);
        $reason = match (true) {
            $this->applicationDebug => 'APP_DEBUG must be disabled in production.',
            strlen($this->appSecret) < 32 => 'APP_SECRET must be replaced with a strong random production secret of at least 32 characters.',
            !is_array($url) || ($url['scheme'] ?? null) !== 'https' || empty($url['host'])
                || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
                => 'APP_BASE_URL must be the canonical HTTPS installation URL.',
            default => null,
        };
        if ($reason !== null) {
            $this->logger->critical('Unsafe production configuration: {reason}', ['reason' => $reason]);
            $event->setResponse(new Response('This installation is not configured for production.', 503, ['Cache-Control' => 'private, no-store']));
            return;
        }
        $request = $event->getRequest();
        if (strcasecmp($request->getHost(), $url['host']) !== 0) {
            $event->setResponse(new Response('Invalid request host.', 400, ['Cache-Control' => 'private, no-store']));
            return;
        }
        if (!$request->isSecure()) {
            $event->setResponse(new Response('This installation requires HTTPS.', 400, ['Cache-Control' => 'private, no-store']));
        }
    }
}
