<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/** Preserve actionable verification errors without returning debug HTML or a stack trace. */
final class VerificationApiExceptionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array { return [KernelEvents::EXCEPTION => ['onException', -64]]; }
    public function onException(ExceptionEvent $event): void
    {
        if (!preg_match('~\A/api/profiles/[^/]+/verification(?:/|$)~', $event->getRequest()->getPathInfo())) return;
        $error = $event->getThrowable();
        $status = $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500;
        $headers = $error instanceof HttpExceptionInterface ? $error->getHeaders() : [];
        $message = $status >= 400 && $status < 500 ? $error->getMessage() : 'Verification could not be completed. Please try again; if it continues, contact the profile operator.';
        $event->setResponse(new JsonResponse(['error' => $message], $status, $headers + ['Cache-Control' => 'no-store, private']));
    }
}
