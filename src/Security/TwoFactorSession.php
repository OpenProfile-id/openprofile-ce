<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class TwoFactorSession
{
    private const VERIFIED = '_openprofile_mfa_verified';
    public const ENROLLMENT = '_openprofile_mfa_enrollment';
    public const ADMIN_TARGET = '_openprofile_mfa_admin_target';

    public function binding(User $user): string
    {
        return hash('sha256', $user->getId()."\0".$user->getAuthVersion()."\0".$user->getEmail()."\0".$user->getPassword());
    }
    public function isVerified(SessionInterface $session, User $user): bool
    {
        $marker = $session->get(self::VERIFIED);
        return $user->isTwoFactorEnabled() && is_array($marker) && is_string($marker['binding'] ?? null)
            && is_int($marker['expires'] ?? null) && $marker['expires'] >= time()
            && hash_equals($this->binding($user), $marker['binding']);
    }
    public function markVerified(SessionInterface $session, User $user): void
    {
        if (!$session->migrate(true)) throw new \RuntimeException('The security session could not be renewed. Sign in again.');
        $session->set(self::VERIFIED, ['binding' => $this->binding($user), 'expires' => time() + 43200]);
        $session->remove(self::ENROLLMENT);
    }
    public function clear(SessionInterface $session): void
    {
        $session->remove(self::VERIFIED);
        $session->remove(self::ENROLLMENT);
        $session->remove(self::ADMIN_TARGET);
    }
}
