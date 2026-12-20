<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\AdminAuditEntry;
use App\Entity\Profile;
use App\Entity\ProfileVerification;
use App\Entity\User;
use App\Enum\ProfileType;
use App\Repository\AccountTokenRepository;
use App\Repository\ProfileRepository;
use App\Repository\UserRepository;
use App\Service\AccountRequestLimiter;
use App\Service\AccountTokenManager;
use App\Service\AdminProfileEditor;
use App\Service\AdminDeletion;
use App\Service\AdminStatistics;
use App\Service\ProfileSocialImage;
use App\Service\PublicPerformance;
use App\Security\TwoFactorSession;
use Symfony\Component\HttpFoundation\RequestStack;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin', name: 'admin_', priority: 100)]
#[IsGranted('ROLE_ADMIN')]
final class AdminController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly UserRepository $users, private readonly ProfileRepository $profiles, private readonly TwoFactorSession $twoFactor, private readonly RequestStack $requests) {}

    #[Route('', name: 'dashboard', methods: ['GET'])]
    public function dashboard(AdminStatistics $statistics, PublicPerformance $performance): Response
    {
        $this->admin();
        $recent = $this->users->findBy([], ['id' => 'DESC'], 8);
        return $this->render('admin/dashboard.html.twig', ['section' => 'dashboard', 'stats' => $statistics->snapshot(), 'performance' => $performance->snapshot(), 'recent' => $recent]);
    }

    #[Route('/users', name: 'users', methods: ['GET'])]
    public function users(Request $request): Response
    {
        $this->admin();
        $q = $this->search($request);
        $status = $this->filter($request, 'status', ['all','verified','unverified','suspended','active']);
        $qb = $this->users->createQueryBuilder('u');
        if ($q !== '') {
            // Search account email and associated current handle/ID without exposing private profile data in the list.
            $qb->andWhere('LOWER(u.email) LIKE :q OR EXISTS (SELECT m.id FROM App\\Entity\\ProfileMembership m JOIN m.profile p WHERE IDENTITY(m.user) = u.id AND (LOWER(p.handle) LIKE :q OR LOWER(p.publicId) LIKE :q))')->setParameter('q', '%'.mb_strtolower($q).'%');
        }
        match ($status) {
            'verified' => $qb->andWhere('u.verified = true'), 'unverified' => $qb->andWhere('u.verified = false'),
            'suspended' => $qb->andWhere('u.suspended = true'), 'active' => $qb->andWhere('u.suspended = false'), default => null,
        };
        return $this->render('admin/users.html.twig', ['section' => 'users', 'q' => $q, 'status' => $status, 'list' => $this->page($qb, 'u', $request)]);
    }

    #[Route('/users/{id}', name: 'user', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function user(int $id, AdminDeletion $deletion): Response
    {
        $actor = $this->admin(); $user = $this->findUser($id);
        $this->audit($actor, 'view_user', 'user', (string) $id);
        return $this->render('admin/user.html.twig', ['section' => 'users', 'user' => $user, 'profiles' => $this->profiles->findForUser($user), 'protected' => in_array('ROLE_ADMIN', $user->getRoles(), true), 'deletion' => $deletion->plan($user)]);
    }

    #[Route('/users/{id}', name: 'user_action', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function userAction(int $id, Request $request, AccountTokenManager $mailer, AccountTokenRepository $tokens, AccountRequestLimiter $limiter, AdminDeletion $deletion): Response
    {
        $actor = $this->admin(); $user = $this->findUser($id);
        $this->csrf($request, 'admin_user_'.$id);
        if ($actor->getId() === $user->getId() || in_array('ROLE_ADMIN', $user->getRoles(), true)) throw $this->createAccessDeniedException('Manage administrator accounts through the server console.');
        $action = $request->request->getString('action');
        if ($action === 'delete_account') {
            if ($request->request->getString('confirm_email') !== $user->getEmail()) throw new BadRequestHttpException('Enter the exact sign-in email to confirm permanent deletion.');
            $plan = $deletion->plan($user);
            if (!hash_equals($plan['revision'], $request->request->getString('deletion_revision'))) {
                $this->addFlash('error', 'The account or its profile memberships changed. Review the deletion scope again.');
                return $this->redirectToRoute('admin_user', ['id' => $id], Response::HTTP_SEE_OTHER);
            }
            if ($plan['blocked'] !== []) {
                $this->addFlash('error', 'Deletion blocked. Resolve the profiles without a remaining owner first.');
                return $this->redirectToRoute('admin_user', ['id' => $id], Response::HTTP_SEE_OTHER);
            }
            $removed = $deletion->eraseAccount($user, $plan);
            // Commit the profile tombstones, account removal and audit together.
            foreach ($removed as $profile) $this->em->persist(new AdminAuditEntry($actor->getId(), 'delete_profile', 'profile', $profile->getPublicId()));
            $this->audit($actor, 'delete_account', 'user', (string) $id);
            $failed = [];
            foreach ($removed as $profile) if (!$deletion->purgePhotos($profile)) $failed[] = $profile->getPublicId();
            $this->addFlash('success', 'Account deleted. Sole-owned profiles were deleted; profiles with another owner were retained.');
            if ($failed !== []) $this->addFlash('error', 'Photo cleanup failed for: '.implode(', ', $failed).'. Open the deleted profiles in Profiles and retry photo cleanup.');
            return $this->redirectToRoute('admin_users', [], Response::HTTP_SEE_OTHER);
        } elseif ($action === 'suspend' || $action === 'reactivate') {
            $suspended = $action === 'suspend';
            if ($user->isSuspended() !== $suspended) {
                if (!$request->request->getBoolean('confirm')) throw new BadRequestHttpException('Confirm the account status change.');
                $user->setSuspended($suspended);
                $tokens->invalidateAllFor($user);
                $this->audit($actor, $suspended ? 'suspend_user' : 'reactivate_user', 'user', (string) $id);
                $this->addFlash('success', $suspended ? 'Account suspended. Existing sign-in sessions are invalidated.' : 'Account reactivated. The user can sign in again.');
            }
        } elseif (in_array($action, ['reset_password','resend_verification','change_email'], true)) {
            if ($user->isSuspended()) throw new BadRequestHttpException('Reactivate the account before sending account emails.');
            $recipient = $user->getEmail();
            if ($action === 'resend_verification' && $user->isVerified()) throw new BadRequestHttpException('The email is already confirmed.');
            if ($action === 'change_email') {
                if (!$request->request->getBoolean('confirm')) throw new BadRequestHttpException('Confirm the email correction.');
                $recipient = mb_strtolower(trim($request->request->getString('email')));
                if (strlen($recipient) > 254 || !filter_var($recipient, FILTER_VALIDATE_EMAIL) || $recipient === $user->getEmail()) throw new BadRequestHttpException('Enter a different, valid sign-in email.');
                if ($this->users->findOneBy(['email' => $recipient]) !== null) throw new BadRequestHttpException('That email address is already in use.');
            }
            if (!$limiter->allowEmail($request, $recipient)) {
                $this->addFlash('error', 'Email limit reached. Try again in 15 minutes.');
            } else {
                // Record the request, not the recipient, token, or credentials. Existing confirmation flow owns the eventual change.
                $this->audit($actor, 'request_'.$action, 'user', (string) $id);
                try {
                    if ($action === 'reset_password') $mailer->sendPasswordReset($user);
                    else $mailer->sendEmailVerification($user, $recipient);
                    $this->addFlash('success', $action === 'change_email' ? 'Confirmation sent. The old sign-in email stays active until the new address confirms.' : 'Account email sent.');
                } catch (\Throwable) { $this->addFlash('error', 'Email delivery failed. No sign-in email was changed.'); }
            }
        } else throw new BadRequestHttpException('Unknown account action.');
        return $this->redirectToRoute('admin_user', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/profiles', name: 'profiles', methods: ['GET'])]
    public function profiles(Request $request): Response
    {
        $this->admin(); $q = $this->search($request);
        $status = $this->filter($request, 'status', ['all','published','unpublished','deleted']);
        $type = $this->filter($request, 'type', ['all','person','organization']);
        $qb = $this->profiles->createQueryBuilder('p');
        if ($q !== '') $qb->andWhere('LOWER(p.handle) LIKE :q OR LOWER(p.publicId) LIKE :q')->setParameter('q', '%'.mb_strtolower($q).'%');
        match ($status) {
            'published' => $qb->andWhere('p.deletedAt IS NULL AND p.publishedData IS NOT NULL'),
            'unpublished' => $qb->andWhere('p.deletedAt IS NULL AND p.publishedData IS NULL'),
            'deleted' => $qb->andWhere('p.deletedAt IS NOT NULL'), default => null,
        };
        if ($type !== 'all') $qb->andWhere('p.type = :type')->setParameter('type', $type);
        return $this->render('admin/profiles.html.twig', ['section' => 'profiles', 'q' => $q, 'type' => $type, 'status' => $status, 'list' => $this->page($qb, 'p', $request)]);
    }

    #[Route('/profiles/{publicId}', name: 'profile', requirements: ['publicId' => '(?:per|org)_[a-zA-Z0-9_-]{1,36}'], methods: ['GET'])]
    public function profile(string $publicId, AdminProfileEditor $editor): Response
    {
        $actor = $this->admin(); $profile = $this->findProfile($publicId);
        $this->audit($actor, 'view_profile', 'profile', $publicId);
        $proofs = $profile->isDeleted() ? [] : $this->em->getRepository(ProfileVerification::class)->findBy(['profile' => $profile], ['updatedAt' => 'DESC'], 50);
        return $this->render('admin/profile.html.twig', ['section' => 'profiles', 'profile' => $profile, 'fields' => $editor->fields($profile), 'visibility' => $editor->visibility($profile), 'contacts' => $editor->contacts($profile), 'contactKeys' => AdminProfileEditor::CONTACTS, 'contactLabels' => AdminProfileEditor::CONTACT_LABELS, 'revision' => $editor->revision($profile), 'proofs' => array_filter($proofs, static fn(ProfileVerification $p): bool => in_array($p->getKind(), ['github','linkedin','orcid','website'], true))]);
    }

    #[Route('/profiles/{publicId}', name: 'profile_action', requirements: ['publicId' => '(?:per|org)_[a-zA-Z0-9_-]{1,36}'], methods: ['POST'])]
    public function profileAction(string $publicId, Request $request, AdminProfileEditor $editor, AdminDeletion $deletion, ProfileSocialImage $socialImages): Response
    {
        $actor = $this->admin(); $profile = $this->findProfile($publicId);
        $this->csrf($request, 'admin_profile_'.$publicId);
        $action = $request->request->getString('action');
        if ($profile->isDeleted() && $action !== 'purge_photos') throw new BadRequestHttpException('Deleted profiles cannot be modified.');
        if (!$profile->isDeleted() && $action === 'purge_photos') throw new BadRequestHttpException('Only deleted profiles can be cleaned up.');
        if (!hash_equals($editor->revision($profile), $request->request->getString('revision'))) {
            $this->addFlash('error', 'The profile changed since you opened this page. Review the current data and try again.');
        } elseif (in_array($action, ['save_draft', 'publish'], true)) {
            if ($action === 'publish' && !$request->request->getBoolean('confirm_publish')) throw new BadRequestHttpException('Confirm that the whole public draft should be published.');
            try {
                $changes = $editor->edit($profile, $request->request->all('fields'), $request->request->all('contacts'), $request->request->all('visibility'), $request->request->all('contact_visibility'));
                if ($action === 'publish') $editor->publish($profile);
            } catch (BadRequestHttpException $error) {
                $this->addFlash('error', $error->getMessage());
                return $this->redirectToRoute('admin_profile', ['publicId' => $publicId], Response::HTTP_SEE_OTHER);
            }
            if ($action === 'publish') {
                $this->audit($actor, 'publish_profile', 'profile', $publicId, $changes);
                $socialImages->warm($profile);
                $this->addFlash('success', 'Profile saved and published. Only public fields are included.');
            } else {
                if ($changes !== []) $this->audit($actor, 'edit_draft', 'profile', $publicId, $changes);
                $this->addFlash('success', $changes === [] ? 'No changes to save.' : 'Draft saved. The published profile has not changed.');
            }
        } elseif ($action === 'delete_profile' || $action === 'purge_photos') {
            if ($request->request->getString('confirm_handle') !== $profile->getHandle()) throw new BadRequestHttpException('Enter the exact username to confirm deletion.');
            if ($action === 'delete_profile') {
                $deletion->eraseProfile($profile);
                $this->audit($actor, 'delete_profile', 'profile', $publicId);
            }
            $clean = $deletion->purgePhotos($profile);
            if ($action === 'purge_photos') $this->audit($actor, $clean ? 'purge_photos' : 'purge_photos_failed', 'profile', $publicId);
            $this->addFlash($clean ? 'success' : 'error', $clean ? 'Profile deleted. Content and photos erased; ID and usernames remain reserved.' : 'Profile is deleted and inaccessible, but photo storage cleanup failed. Retry photo cleanup on this page.');
        } elseif ($action === 'unpublish') {
            if (!$request->request->getBoolean('confirm')) throw new BadRequestHttpException('Confirm that the profile should be taken offline.');
            if ($profile->isPublished()) { $profile->setPublishedData(null); $this->audit($actor, 'unpublish_profile', 'profile', $publicId); }
            $this->addFlash('success', 'Profile is offline. Its draft has been kept.');
        } else throw new BadRequestHttpException('Unknown profile action.');
        return $this->redirectToRoute('admin_profile', ['publicId' => $publicId], Response::HTTP_SEE_OTHER);
    }

    #[Route('/activity', name: 'activity', methods: ['GET'])]
    public function activity(Request $request): Response
    {
        $this->admin();
        $qb = $this->em->createQueryBuilder()->select('a')->from(AdminAuditEntry::class, 'a');
        return $this->render('admin/activity.html.twig', ['section' => 'activity', 'list' => $this->page($qb, 'a', $request)]);
    }

    private function admin(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->isVerified() || $user->isSuspended() || !in_array('ROLE_ADMIN', $user->getRoles(), true)) throw $this->createAccessDeniedException();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');
        if (!$this->requests->getCurrentRequest()?->hasSession() || !$this->twoFactor->isVerified($this->requests->getSession(), $user)) throw $this->createAccessDeniedException('Two-factor authentication is required.');
        return $user;
    }
    private function findUser(int $id): User { return $this->users->find($id) ?? throw $this->createNotFoundException(); }
    private function findProfile(string $publicId): Profile { return $this->profiles->findOneBy(['publicId' => $publicId]) ?? throw $this->createNotFoundException(); }
    private function csrf(Request $request, string $key): void
    {
        if (!$this->isCsrfTokenValid($key, $request->request->getString('_token'))) throw $this->createAccessDeniedException('Invalid request token. Reload the page.');
    }
    private function audit(User $actor, string $action, string $type, string $id, array $fields = []): void
    {
        $this->em->persist(new AdminAuditEntry($actor->getId(), $action, $type, $id, $fields));
        $this->em->flush();
    }
    private function search(Request $request): string { return mb_substr(trim($request->query->getString('q')), 0, 254); }
    private function filter(Request $request, string $name, array $allowed): string
    {
        $value = $request->query->getString($name, 'all');
        return in_array($value, $allowed, true) ? $value : 'all';
    }
    private function page(QueryBuilder $qb, string $alias, Request $request): array
    {
        $count = (int) (clone $qb)->select('COUNT('.$alias.'.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($count / 30));
        $page = max(1, min($pages, $request->query->getInt('page', 1)));
        $items = $qb->orderBy($alias.'.id', 'DESC')->setFirstResult(($page - 1) * 30)->setMaxResults(30)->getQuery()->getResult();
        return ['items' => $items, 'total' => $count, 'page' => $page, 'pages' => $pages];
    }
}
