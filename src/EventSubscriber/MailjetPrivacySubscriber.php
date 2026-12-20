<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;

/** Keep one-time account links out of click tracking and disable tracking pixels. */
final class MailjetPrivacySubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [MessageEvent::class => 'onMessage'];
    }

    public function onMessage(MessageEvent $event): void
    {
        $message = $event->getMessage();
        if ($event->isQueued() || !$message instanceof Email) return;

        $transport = parse_url($event->getTransport());
        if (!in_array($transport['scheme'] ?? '', ['smtp', 'smtps'], true)
            || strtolower($transport['host'] ?? '') !== 'in-v3.mailjet.com') {
            return;
        }

        $headers = $message->getHeaders();
        foreach (['X-Mailjet-TrackClick', 'X-Mailjet-TrackOpen'] as $name) {
            $headers->remove($name);
            $headers->addTextHeader($name, '0');
        }
    }
}
