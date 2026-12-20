<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Repository\ProfileMembershipRepository;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class ProfileAccess
{
    public function __construct(private readonly ProfileMembershipRepository $memberships) {}

    public function assertCanEdit(User $user, Profile $profile): void
    {
        if ($profile->isDeleted() || $this->memberships->findMembership($user, $profile) === null) {
            throw new AccessDeniedHttpException('You do not have access to this profile.');
        }
    }

    public function assertCanDelete(User $user, Profile $profile): void
    {
        if ($profile->isDeleted() || $this->memberships->findMembership($user, $profile)?->getRole() !== MembershipRole::Owner) {
            throw new AccessDeniedHttpException('Only a profile owner can delete this profile.');
        }
    }
}
