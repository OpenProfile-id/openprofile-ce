<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class TwoFactorLimiter
{
    public function __construct(
        #[Autowire(service: 'limiter.two_factor_ip')] private readonly RateLimiterFactory $ip,
        #[Autowire(service: 'limiter.two_factor_user')] private readonly RateLimiterFactory $user,
    ) {}
    public function consume(Request $request, User $user): void
    {
        $ip = $this->ip->create(hash('sha256', $request->getClientIp() ?? 'unknown'))->consume();
        if (!$ip->isAccepted()) throw new TooManyRequestsHttpException(max(1, $ip->getRetryAfter()->getTimestamp() - time()), 'Too many verification attempts. Wait five minutes and try again.');
        $limit = $this->user->create((string) $user->getId())->consume();
        if (!$limit->isAccepted()) throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many verification attempts. Wait five minutes and try again.');
    }
}
