<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class MailjetPrivacySubscriberTest extends KernelTestCase
{
    public function testMailjetSmtpDisablesTrackingForEachMessage(): void
    {
        $email = $this->email();
        $email->getHeaders()->addTextHeader('X-Mailjet-TrackClick', '1');
        $transport = Transport::fromDsn('smtp://user:pass@in-v3.mailjet.com:587?require_tls=true');
        $event = new MessageEvent($email, Envelope::create($email), (string) $transport);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);

        foreach (['X-Mailjet-TrackClick', 'X-Mailjet-TrackOpen'] as $name) {
            self::assertCount(1, iterator_to_array($email->getHeaders()->all($name)));
            self::assertSame('0', $email->getHeaders()->get($name)->getBodyAsString());
        }
    }

    public function testOtherTransportsKeepTheirOriginalHeaders(): void
    {
        $email = $this->email();
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        foreach (['smtp://127.0.0.1:1025', 'smtp://in-v3.mailjet.com.example:587', 'null://null'] as $transport) {
            $dispatcher->dispatch(new MessageEvent($email, Envelope::create($email), $transport));
            self::assertFalse($email->getHeaders()->has('X-Mailjet-TrackClick'));
            self::assertFalse($email->getHeaders()->has('X-Mailjet-TrackOpen'));
        }
    }

    private function email(): Email
    {
        return (new Email())->from('portal@profiles.example')->to('reader@example.org')->text('Confirm your account');
    }
}
