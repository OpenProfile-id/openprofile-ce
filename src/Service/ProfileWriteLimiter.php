<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class ProfileWriteLimiter
{
    public function __construct(
        #[Autowire(service: 'limiter.profile_state_write')] private readonly RateLimiterFactory $stateWrites,
        #[Autowire(service: 'limiter.profile_handle_rename')] private readonly RateLimiterFactory $handleRenames,
    ) {}

    public function state(User $user): void
    {
        $this->consume($this->stateWrites, $user, 'Too many profile saves. Please wait before trying again.');
    }

    public function rename(User $user): void
    {
        $this->consume($this->handleRenames, $user, 'Too many profile address changes. Please wait before trying again.');
    }

    private function consume(RateLimiterFactory $factory, User $user, string $message): void
    {
        $limit = $factory->create('user:'.$user->getId())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), $message);
        }
    }
}
