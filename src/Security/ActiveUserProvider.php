<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** Reject disabled accounts at login AND when Symfony refreshes an existing session. */
final class ActiveUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(private readonly UserRepository $users) {}

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $user = $this->users->findOneBy(['email' => mb_strtolower(trim($identifier))]);
        if (!$user instanceof User || $user->isSuspended()) $this->reject($identifier);
        return $user;
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof User) throw new UnsupportedUserException('Unsupported user class.');
        $fresh = $user->getId() === null ? null : $this->users->find($user->getId());
        if (!$fresh instanceof User || $fresh->isSuspended() || $fresh->getAuthVersion() !== $user->getAuthVersion()) {
            $this->reject($user->getUserIdentifier());
        }
        // Symfony additionally checks the password and identifier against the session.
        return $fresh;
    }

    public function supportsClass(string $class): bool { return is_a($class, User::class, true); }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        $this->users->upgradePassword($user, $newHashedPassword);
    }

    private function reject(string $identifier): never
    {
        $error = new UserNotFoundException('The account is unavailable.');
        $error->setUserIdentifier($identifier);
        throw $error;
    }
}
