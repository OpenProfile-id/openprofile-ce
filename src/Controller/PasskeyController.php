<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Passkey;
use App\Entity\User;
use App\Security\PasskeyService;
use App\Security\TwoFactorSession;
use App\Service\AccountRequestLimiter;
use App\Service\ProfileEmojiPolicy;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

final class PasskeyController extends AbstractController
{
    public function __construct(
        private readonly PasskeyService $passkeys,
        private readonly EntityManagerInterface $em,
        private readonly AccountRequestLimiter $limiter,
        private readonly UserPasswordHasherInterface $hasher,
        #[Autowire(service: 'limiter.passkey_login_ip')] private readonly RateLimiterFactory $loginLimiter,
    ) {}

    #[Route('/login/passkey/{step}', name: 'app_passkey_login', requirements: ['step' => 'options|verify'], methods: ['POST'], priority: 100)]
    public function login(string $step, Request $request, Security $security): JsonResponse
    {
        if ($this->getUser() !== null || !$this->validRequest($request, 'passkey_login')) {
            return $this->expiredForm();
        }
        $limit = $this->loginLimiter->create(hash('sha256', $request->getClientIp() ?? 'unknown'))->consume();
        if (!$limit->isAccepted()) {
            return new JsonResponse(['error' => 'Too many attempts. Please try again later.'], 429,
                ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
        }

        $session = $request->getSession();
        if ($step === 'options') return JsonResponse::fromJsonString($this->passkeys->beginLogin($session));

        try {
            $user = $this->passkeys->finishLogin($session, $request->request->getString('credential'));
        } catch (OptimisticLockException) {
            $user = null;
        }
        if (!$user) return new JsonResponse(['error' => 'Could not verify this passkey. Try again or use your password.'], 401);

        // Use the existing firewall and its session migration and two-factor listeners.
        $security->login($user, 'form_login', 'main');
        $next = $user->isTwoFactorEnabled() ? 'app_two_factor_challenge' : 'app_workspace_home';
        return new JsonResponse(['next' => $this->generateUrl($next)]);
    }

    #[Route('/account/passkeys/{step}', name: 'app_passkey_register', requirements: ['step' => 'options|verify'], methods: ['POST'], priority: 100)]
    public function register(string $step, Request $request): JsonResponse
    {
        $user = $this->account();
        if (!$user->isVerified() || !$this->validRequest($request, 'passkey_register')) return $this->expiredForm();

        if ($step === 'options') {
            if (!$this->confirmPassword($request, $user)) {
                return new JsonResponse(['error' => 'The current password is not correct.'], 403);
            }
            $label = trim($request->request->getString('label'));
            if ($label === '' || !mb_check_encoding($label, 'UTF-8') || mb_strlen($label) > 60
                || preg_match('/[\p{C}]/u', $label) || ProfileEmojiPolicy::containsEmoji($label)) {
                return new JsonResponse(['error' => 'Enter a passkey name of 1–60 characters without emojis.'], 422);
            }
            try {
                return JsonResponse::fromJsonString($this->passkeys->beginRegistration($request->getSession(), $user, $label));
            } catch (\LengthException) {
                return new JsonResponse(['error' => 'Remove a passkey before adding another one.'], 409);
            }
        }

        $key = $this->passkeys->finishRegistration($request->getSession(), $user, $request->request->getString('credential'));
        if (!$key) return new JsonResponse(['error' => 'Could not add this passkey. Check your saved passkeys and try again.'], 422);
        try {
            $this->em->persist($key);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'This passkey is already registered.'], 409);
        }
        $this->addFlash('success', 'Passkey added. You can now sign in without your password.');
        return new JsonResponse(['next' => $this->generateUrl('app_account_passkeys')]);
    }

    #[Route('/account/passkeys/{id}/remove', name: 'app_passkey_remove', requirements: ['id' => '[a-f0-9]{64}'], methods: ['POST'], priority: 100)]
    public function remove(string $id, Request $request, TwoFactorSession $twoFactor): Response
    {
        $user = $this->account();
        if (!$this->isCsrfTokenValid('passkey_remove_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('The security form expired.');
        }
        $key = $this->em->getRepository(Passkey::class)->findOneBy(['user' => $user, 'id' => $id]);
        if (!$key) throw $this->createNotFoundException();
        if (!$this->confirmPassword($request, $user)) {
            $this->addFlash('error', 'The current password is not correct. Your passkey was kept.');
            return $this->redirectToRoute('app_account_passkeys', status: 303);
        }

        $this->em->remove($key);
        $user->invalidateSessions();
        $this->em->flush();
        if ($user->isTwoFactorEnabled()) $twoFactor->markVerified($request->getSession(), $user);
        $this->addFlash('success', 'Passkey removed. Other sessions have been signed out.');
        return $this->redirectToRoute('app_account_passkeys', status: 303);
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || $user->isSuspended() || !$this->isGranted('IS_AUTHENTICATED_FULLY')) {
            throw $this->createAccessDeniedException();
        }
        return $user;
    }

    private function confirmPassword(Request $request, User $user): bool
    {
        $this->limiter->accountAction($request, $user);
        return $this->hasher->isPasswordValid($user, $request->request->getString('current_password'));
    }

    private function validRequest(Request $request, string $token): bool
    {
        return $this->passkeys->accepts($request)
            && $this->isCsrfTokenValid($token, $request->request->getString('_token'));
    }

    private function expiredForm(): JsonResponse
    {
        return new JsonResponse(['error' => 'Open this page at the secure sign-in address and refresh it to try again.'], 403);
    }
}
