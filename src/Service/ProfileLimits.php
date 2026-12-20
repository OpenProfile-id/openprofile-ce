<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\User;
use App\Repository\ProfileRepository;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Bound resources that remain reserved after profiles or addresses change. */
final class ProfileLimits
{
    public const MAX_PROFILES_PER_ACCOUNT = 50;
    public const MAX_HANDLES_PER_PROFILE = 100;

    public function __construct(private readonly ProfileRepository $profiles) {}

    public function assertCanCreate(User $user): void
    {
        if ($this->profiles->countOwnedByUserIncludingDeleted($user) >= self::MAX_PROFILES_PER_ACCOUNT) {
            throw new ConflictHttpException('This account has reached its profile limit. Contact the profile operator for help.');
        }
    }

    public function assertCanRename(Profile $profile, string $newHandle): void
    {
        // Reusing an address already reserved for this profile allocates nothing.
        foreach ($profile->getHandles() as $claimed) {
            if ($claimed->getHandle() === $newHandle) return;
        }
        if ($profile->getHandles()->count() >= self::MAX_HANDLES_PER_PROFILE) {
            throw new ConflictHttpException('This profile has reached its address history limit. Use a previous address or contact the profile operator.');
        }
    }
}
