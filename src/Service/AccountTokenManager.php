<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AccountToken;
use App\Entity\User;
use App\Enum\AccountTokenType;
use App\Repository\AccountTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

final class AccountTokenManager
{
    private readonly Address $sender;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccountTokenRepository $tokens,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        string $senderEmail,
        private readonly string $baseUrl,
        string $instanceName,
    ) {
        $address = Address::create($senderEmail);
        $this->sender = $address->getName() !== '' ? $address : new Address($address->getAddress(), $instanceName);
    }

    public function sendEmailVerification(User $user, ?string $recipientEmail = null): void
    {
        $recipient = $recipientEmail !== null ? mb_strtolower(trim($recipientEmail)) : $user->getEmail();
        $payload = $recipient !== $user->getEmail() ? ['email' => $recipient] : null;
        [$plain, $token] = $this->create($user, AccountTokenType::VerifyEmail, new \DateInterval('P1D'), $payload);
        $url = $this->emailUrl('app_verify_email', $plain);
        $this->mailer->send((new TemplatedEmail())
            ->from($this->sender)
            ->to($recipient)
            ->subject('Confirm your OpenProfile account')
            ->htmlTemplate('emails/verify_email.html.twig')
            ->context(['url' => $url, 'user' => $user]));
        $this->em->flush();
    }

    public function sendPasswordReset(User $user): void
    {
        [$plain, $token] = $this->create($user, AccountTokenType::ResetPassword, new \DateInterval('PT1H'));
        $url = $this->emailUrl('app_reset_password', $plain);
        $this->mailer->send((new TemplatedEmail())
            ->from($this->sender)
            ->to($user->getEmail())
            ->subject('Reset your OpenProfile password')
            ->htmlTemplate('emails/reset_password.html.twig')
            ->context(['url' => $url, 'user' => $user]));
        $this->em->flush();
    }

    /** @param array<string, mixed>|null $payload @return array{0:string,1:AccountToken} */
    private function create(User $user, AccountTokenType $type, \DateInterval $ttl, ?array $payload = null): array
    {
        $this->tokens->invalidateFor($user, $type);
        $plain = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $token = new AccountToken($user, $type, hash('sha256', $plain), (new \DateTimeImmutable())->add($ttl), $payload);
        $this->em->persist($token);
        return [$plain, $token];
    }

    private function emailUrl(string $route, string $token): string
    {
        // ABSOLUTE_URL trusts the current Host header; recovery links must use
        // the operator's configured origin even when requests arrive via aliases.
        $context = $this->urls->getContext();
        try {
            $this->urls->setContext(RequestContext::fromUri(rtrim($this->baseUrl, '/')));
            return $this->urls->generate($route, ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
        } finally {
            $this->urls->setContext($context);
        }
    }
}
