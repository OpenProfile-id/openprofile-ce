<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class AccountRequestLimiter
{
    public function __construct(
        #[Autowire(service: 'limiter.account_registration')] private readonly RateLimiterFactory $registration,
        #[Autowire(service: 'limiter.account_mail_ip')] private readonly RateLimiterFactory $mailIp,
        #[Autowire(service: 'limiter.account_mail_recipient')] private readonly RateLimiterFactory $mailRecipient,
        #[Autowire(service: 'limiter.account_action_ip')] private readonly RateLimiterFactory $actionIp,
        #[Autowire(service: 'limiter.account_action_user')] private readonly RateLimiterFactory $actionUser,
        #[Autowire(service: 'limiter.profile_creation')] private readonly RateLimiterFactory $profileCreation,
    ) {}

    public function registration(Request $request): void
    {
        $this->assertAccepted([$this->registration->create($this->ipKey($request))->consume()]);
    }

    public function profileCreation(Request $request, User $user): void
    {
        $this->assertAccepted([
            $this->profileCreation->create($this->ipKey($request))->consume(),
            $this->profileCreation->create('user:'.$user->getId())->consume(),
        ]);
    }

    public function accountAction(Request $request, User $user): void
    {
        // Apply before checking the current password, including failed attempts.
        $this->assertAccepted([
            $this->actionIp->create($this->ipKey($request))->consume(),
            $this->actionUser->create('user:'.$user->getId())->consume(),
        ]);
    }

    public function allowEmail(Request $request, string $recipient): bool
    {
        // Apply the limits even for unknown accounts; callers keep reset
        // responses identical to avoid turning the limiter into an email oracle.
        // Stop at the IP limit before allocating more recipient cache entries.
        $ip = $this->mailIp->create($this->ipKey($request))->consume();
        if (!$ip->isAccepted()) return false;
        $email = $this->mailRecipient->create('email:'.hash('sha256', mb_strtolower(trim($recipient))))->consume();
        return $email->isAccepted();
    }

    private function ipKey(Request $request): string
    {
        return 'ip:'.hash('sha256', $request->getClientIp() ?? 'unknown');
    }

    /** @param list<RateLimit> $limits */
    private function assertAccepted(array $limits): void
    {
        $retryAfter = 0;
        foreach ($limits as $limit) {
            if (!$limit->isAccepted()) $retryAfter = max($retryAfter, $limit->getRetryAfter()->getTimestamp() - time(), 1);
        }
        if ($retryAfter > 0) throw new TooManyRequestsHttpException($retryAfter, 'Too many account requests. Please wait before trying again.');
    }
}
