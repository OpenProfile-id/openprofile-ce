<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\User;
use App\Repository\ProfileRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class VerificationRequestGuard
{
    public function __construct(
        private readonly Security $security,
        private readonly ProfileRepository $profiles,
        private readonly ProfileAccess $access,
        private readonly CsrfTokenManagerInterface $csrf,
        #[Autowire(service: 'limiter.verification_action')] private readonly RateLimiterFactory $limiter,
    ) {}

    public function user(bool $requireVerified = true): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) throw new AccessDeniedHttpException('Sign in before managing verification.');
        if ($requireVerified && !$user->isVerified()) throw new AccessDeniedHttpException('Confirm your OpenProfile account email before adding verification.');
        return $user;
    }

    public function profile(string $publicId, Request $request, bool $mutate = true, bool $requireVerified = true): Profile
    {
        $user = $this->user($requireVerified);
        $profile = $this->profiles->findOneBy(['publicId' => $publicId]);
        if (!$profile instanceof Profile) throw new NotFoundHttpException('Profile not found.');
        $this->access->assertCanEdit($user, $profile);
        if ($mutate) {
            if (!$this->csrf->isTokenValid(new CsrfToken('verification_'.$publicId, (string) $request->headers->get('X-CSRF-TOKEN', '')))) throw new AccessDeniedHttpException('The security token expired. Reload the page before trying again.');
            foreach (['user:'.$user->getId(), 'ip:'.hash('sha256', $request->getClientIp() ?? 'unknown')] as $key) {
                $limit = $this->limiter->create($key)->consume();
                if (!$limit->isAccepted()) throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many verification requests. Please try again later.');
            }
        }
        return $profile;
    }
}
