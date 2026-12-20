<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\User;
use App\Enum\ProfileType;
use App\Repository\ProfileRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ProfileResolver
{
    public function __construct(private readonly ProfileRepository $profiles, private readonly ProfileAccess $access) {}

    public function resolve(User $user, Request $request): Profile
    {
        $ref = trim((string) $request->query->get('profile', ''));
        $available = $this->profiles->findForUser($user);
        if ($available === []) throw new NotFoundHttpException('No profile is available for this account.');

        if ($ref !== '' && $ref !== 'personal') {
            foreach ($available as $profile) {
                if ($profile->getPublicId() === $ref || (string) $profile->getId() === $ref) {
                    $this->access->assertCanEdit($user, $profile);
                    return $profile;
                }
            }
            throw new NotFoundHttpException('The selected profile does not exist.');
        }

        foreach ($available as $profile) {
            if ($profile->getType() === ProfileType::Person) {
                $this->access->assertCanEdit($user, $profile);
                return $profile;
            }
        }

        $this->access->assertCanEdit($user, $available[0]);
        return $available[0];
    }
}
