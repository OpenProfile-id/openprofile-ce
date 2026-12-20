<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Profile;
use App\Entity\ProfileVerification;
use App\Entity\WorkEmailChallenge;
use App\Repository\ProfileAffiliationRepository;
use App\Repository\ProfileVerificationRepository;
use App\Repository\WorkEmailChallengeRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Current, explicitly shared evidence is joined at read time, never copied from a draft. */
final class ProfileVerificationManager
{
    private const KINDS = ['github', 'linkedin', 'orcid', 'website'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProfileVerificationRepository $records,
        private readonly ProfileAffiliationRepository $affiliations,
        private readonly WorkEmailChallengeRepository $mailChallenges,
        private readonly string $baseUrl,
    ) {}

    public function findFor(Profile $profile, string $kind, string $subject): ?ProfileVerification { return in_array($kind, self::KINDS, true) ? $this->records->forSubject($profile, $kind, $subject) : null; }
    public function findByIdFor(Profile $profile, string $id): ?ProfileVerification
    {
        $record = $this->records->findOneBy(['id' => $id, 'profile' => $profile]);
        return $record !== null && in_array($record->getKind(), self::KINDS, true) ? $record : null;
    }

    /** @param array<string, mixed> $details */
    public function upsertVerified(Profile $profile, string $kind, string $subject, array $details, \DateTimeImmutable $expiresAt): ProfileVerification
    {
        if ($expiresAt <= new \DateTimeImmutable()) throw new \InvalidArgumentException('Evidence expiry must be in the future.');
        $record = $this->record($profile, $kind, $subject);
        $externalKey = in_array($kind, ['github', 'linkedin', 'orcid'], true) ? $kind.':'.hash('sha256', $subject) : null;
        if ($externalKey !== null) {
            $bound = $this->records->findOneBy(['externalKey' => $externalKey]);
            if ($bound !== null && $bound->getId() !== $record->getId()) {
                if ($bound->isCurrent()) throw new ConflictHttpException('This provider account is already connected to another OpenProfile. Disconnect it there first.');
                $this->em->remove($bound);
                $this->flush();
            }
            // A profile has one current account per provider. Replacing it does
            // not transfer an earlier public opt-in to a different account.
            foreach ($this->records->findBy(['profile' => $profile, 'kind' => $kind]) as $other) {
                if ($other->getId() !== $record->getId()) $this->em->remove($other);
            }
        }
        $record->verify($details, $expiresAt, $externalKey);
        $this->flush();
        return $record;
    }

    public function setVisibility(ProfileVerification $record, bool $public): void
    {
        if (!in_array($record->getKind(), self::KINDS, true)) throw new BadRequestHttpException('This confirmation type is no longer available.');
        if ($public && !$this->isCurrent($record)) throw new ConflictHttpException('Recheck this evidence before making it public.');
        $record->setPublic($public);
        $this->flush();
    }

    public function revoke(ProfileVerification $record): void { $this->em->remove($record); $this->flush(); }

    /** @return list<array<string, mixed>> */
    public function evidenceFor(Profile $profile): array
    {
        $rows = [];
        foreach ($this->records->forProfile($profile) as $record) {
            if ($record->getStoredStatus() === 'revoked') continue;
            $row = $this->projection($record);
            if ($row === null) continue;
            $row['status'] = $record->getStatus();
            if ($row['status'] === 'verified' && !$this->isCurrent($record)) $row['status'] = 'expired';
            if ($row['kind'] === 'website' && $row['status'] === 'verified') {
                $renewal = $record->getDetails()['renewal'] ?? null;
                if (in_array($renewal, ['renewed', 'failed'], true)) $row['renewal'] = $renewal;
            }
            $row['public'] = $record->isPublic();
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function publicFor(Profile $profile): array
    {
        if (!$profile->isPublished()) return [];
        $rows = [];
        foreach ($this->records->forProfile($profile) as $record) {
            if (!$record->isPublic() || !$this->isCurrent($record)) continue;
            $row = $this->projection($record);
            if ($row !== null) $rows[] = $row;
        }
        return $rows;
    }

    /** Remove evidence and both sides of relationships when a profile is deleted. Caller flushes. */
    public function purge(Profile $profile): void
    {
        foreach ($this->records->forProfile($profile) as $record) $this->em->remove($record);
        foreach ($this->affiliations->forProfile($profile) as $affiliation) $this->em->remove($affiliation);
        foreach ($this->mailChallenges->forProfile($profile) as $challenge) $this->em->remove($challenge);
        // Work-email evidence belongs to another person, but its organization
        // dependency and private metadata must also disappear on deletion.
        if ($profile->isOrganization()) {
            foreach ($this->records->findBy(['kind' => 'work_email', 'subjectHash' => hash('sha256', $profile->getPublicId())]) as $record) $this->em->remove($record);
        }
    }

    /** Bounded capability lifetimes also bound their database retention. */
    public function cleanupChallenges(): int
    {
        $now = new \DateTimeImmutable();
        $mail = $this->em->createQueryBuilder()->delete(WorkEmailChallenge::class, 'c')
            ->where('c.consumedAt IS NOT NULL OR c.expiresAt <= :now')->setParameter('now', $now)->getQuery()->execute();
        $pending = $this->em->createQueryBuilder()->delete(ProfileVerification::class, 'v')
            ->where('v.status = :status AND v.expiresAt <= :now')->setParameter('status', 'pending')->setParameter('now', $now)->getQuery()->execute();
        return (int) $mail + (int) $pending;
    }

    public function isCurrent(ProfileVerification $record): bool
    {
        if (!in_array($record->getKind(), self::KINDS, true) || !$record->isCurrent()) return false;
        if ($record->getKind() === 'website') return ($record->getDetails()['profileUrl'] ?? null) === rtrim($this->baseUrl, '/').'/'.rawurlencode($record->getProfile()->getHandle());
        return true;
    }

    /** @return array<string, mixed>|null */
    private function projection(ProfileVerification $record): ?array
    {
        $details = $record->getDetails();
        $row = ['id' => $record->getId(), 'kind' => $record->getKind(), 'label' => '', 'subject' => '', 'verifiedAt' => $record->getVerifiedAt()?->format(DATE_ATOM), 'expiresAt' => $record->getExpiresAt()->format(DATE_ATOM)];
        switch ($record->getKind()) {
            case 'github':
                $row['label'] = 'GitHub';
                $row['subject'] = (string) ($details['login'] ?? 'GitHub account');
                if (is_string($details['url'] ?? null) && preg_match('~\Ahttps://github\.com/[A-Za-z0-9][A-Za-z0-9-]{0,38}\z~D', $details['url'])) $row['url'] = $details['url'];
                break;
            case 'linkedin':
                $row['label'] = 'LinkedIn';
                $row['subject'] = 'LinkedIn account';
                // OIDC confirms account control, not a public profile address.
                // Navigation may reuse an already published social link only.
                foreach (($record->getProfile()->getPublicPayload()['links'] ?? []) as $link) {
                    if (!is_array($link) || ($link['public'] ?? true) !== true) continue;
                    $url = PublicProfileProofs::linkedInProfileUrl($link['url'] ?? null);
                    if ($url === null) continue;
                    $row['profileLink'] = $url;
                    $row['profileLinkSource'] = 'self_published';
                    break;
                }
                break;
            case 'orcid':
                $url = OrcidIdentifier::url($record->getSubject());
                if ($url === null || ($details['url'] ?? null) !== $url) return null;
                $row['label'] = 'ORCID';
                $row['subject'] = $record->getSubject();
                $row['url'] = $url;
                break;
            case 'website':
                $row['label'] = 'Website link confirmed';
                $row['subject'] = $record->getSubject();
                $row['url'] = $record->getSubject();
                break;
            default: return null;
        }
        return $row;
    }

    private function record(Profile $profile, string $kind, string $subject): ProfileVerification
    {
        if ($profile->isDeleted() || !in_array($kind, self::KINDS, true) || $subject === '' || strlen($subject) > 2048) throw new BadRequestHttpException('Invalid verification request.');
        if (in_array($kind, ['github', 'linkedin', 'orcid'], true) && !$profile->isPerson()) throw new BadRequestHttpException('This evidence is only available for personal profiles.');
        $record = $this->findFor($profile, $kind, $subject);
        if ($record !== null) return $record;
        $limit = $kind === 'website' ? 10 : 50;
        if ($this->records->count(['profile' => $profile, 'kind' => $kind]) >= $limit) throw new ConflictHttpException('The limit for this kind of evidence has been reached. Remove an existing record first.');
        $record = new ProfileVerification($profile, $kind, $subject);
        $this->em->persist($record);
        return $record;
    }

    private function flush(): void
    {
        try { $this->em->flush(); }
        catch (UniqueConstraintViolationException $error) { throw new ConflictHttpException('This evidence was connected in another request. Reload the page before trying again.', $error); }
    }
}
