<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\User;
use App\Entity\WorldIdVerification;
use App\Enum\MembershipRole;
use App\Repository\ProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Account erasure must not silently remove another owner's organization. */
final class AdminDeletion
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProfileRepository $profiles,
        private readonly ProfileVerificationManager $verifications,
        private readonly ProfilePhotoStorage $photos,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return array{delete:list<Profile>,retain:list<Profile>,blocked:list<Profile>,revision:string} */
    public function plan(User $user): array
    {
        $plan = ['delete' => [], 'retain' => [], 'blocked' => []];
        $scope = [];
        foreach ($this->profiles->findForUser($user) as $profile) {
            $otherOwner = false;
            $otherMember = false;
            $owns = false;
            $members = [];
            foreach ($profile->getMemberships() as $membership) {
                $member = $membership->getUser();
                if ($member === null) continue;
                $owner = $membership->getRole() === MembershipRole::Owner;
                $members[(string) $member->getId()] = $membership->getRole()->value;
                if ($member->getId() === $user->getId()) $owns = $owner;
                else { $otherMember = true; $otherOwner = $otherOwner || $owner; }
            }
            ksort($members);
            $kind = $otherOwner ? 'retain' : (!$otherMember && $owns ? 'delete' : 'blocked');
            $plan[$kind][] = $profile;
            $scope[$profile->getPublicId()] = [$kind, $profile->getHandle(), $members];
        }
        ksort($scope);
        $plan['revision'] = hash('sha256', serialize([$user->getId(), $user->getEmail(), $scope]));
        return $plan;
    }

    /** Schedule erasure in the same ORM flush as the administrative audit record. */
    public function eraseProfile(Profile $profile): void
    {
        if ($profile->isDeleted()) throw new BadRequestHttpException('This profile has already been deleted.');
        $this->verifications->purge($profile);
        foreach ($this->em->getRepository(WorldIdVerification::class)->findBy(['profile' => $profile]) as $record) $this->em->remove($record);
        foreach ($profile->getMemberships()->toArray() as $membership) $this->em->remove($membership);
        $profile->softDelete();
    }

    /** @return list<Profile> profiles whose photo storage should be purged after commit */
    public function eraseAccount(User $user, array $plan): array
    {
        if (in_array('ROLE_ADMIN', $user->getRoles(), true)) throw new BadRequestHttpException('Administrator accounts are protected.');
        if ($plan['blocked'] !== []) throw new BadRequestHttpException('Resolve profiles without a remaining owner before deleting this account.');
        foreach ($plan['delete'] as $profile) $this->eraseProfile($profile);
        // Account tokens and memberships are removed by their mapped cascades.
        // Foreign keys cascade deletion to user-linked verification records.
        $this->em->remove($user);
        return $plan['delete'];
    }

    /** Public access has already been revoked when this is called. A failed disk cleanup is retryable. */
    public function purgePhotos(Profile $profile): bool
    {
        if (!$profile->isDeleted()) throw new \LogicException('Erase the profile before purging its photos.');
        try {
            $this->photos->purge($profile);
            return true;
        } catch (\Throwable) {
            $this->logger->error('Administrative profile photo cleanup failed.', ['profileId' => $profile->getPublicId()]);
            return false;
        }
    }
}
