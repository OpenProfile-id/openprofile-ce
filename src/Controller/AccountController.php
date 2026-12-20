<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Passkey;
use App\Entity\User;
use App\Repository\AccountTokenRepository;
use App\Repository\UserRepository;
use App\Service\AccountTokenManager;
use App\Service\AccountRequestLimiter;
use App\Service\WorkspaceBootstrapBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class AccountController extends AbstractController
{
    #[Route('/account', name: 'app_account', defaults: ['section' => 'email'], methods: ['GET', 'POST'])]
    #[Route('/account/password', name: 'app_account_password', defaults: ['section' => 'password'], methods: ['GET', 'POST'], priority: 100)]
    #[Route('/account/passkeys', name: 'app_account_passkeys', defaults: ['section' => 'passkeys'], methods: ['GET'], priority: 100)]
    #[Route('/account/two-factor', name: 'app_account_two_factor', defaults: ['section' => 'two-factor'], methods: ['GET'], priority: 100)]
    public function account(
        string $section,
        Request $request,
        UserRepository $users,
        UserPasswordHasherInterface $hasher,
        EntityManagerInterface $em,
        AccountTokenManager $tokens,
        WorkspaceBootstrapBuilder $bootstrap,
        AccountTokenRepository $accountTokens,
        AccountRequestLimiter $limiter,
    ): Response {
        $user = $this->requireUser();

        if ($request->isMethod('POST')) {
            $action = $request->request->getString('action');
            $route = $section === 'password' ? 'app_account_password' : 'app_account';
            $actions = $section === 'password' ? ['password'] : ['email', 'resend-verification'];
            if (!in_array($action, $actions, true) || !$this->isCsrfTokenValid('account_'.$action, $request->request->getString('_token'))) {
                $this->addFlash('error', 'The form expired. Please try again.');
                return $this->redirectToRoute($route);
            }

            $limiter->accountAction($request, $user);

            if ($action === 'email') {
                $newEmail = mb_strtolower(trim((string) $request->request->get('new_email')));
                $password = (string) $request->request->get('current_password');
                if (!$hasher->isPasswordValid($user, $password)) {
                    $this->addFlash('error', 'The current password is not correct.');
                } elseif (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                    $this->addFlash('error', 'Enter a valid email address.');
                } elseif (($existing = $users->findOneBy(['email' => $newEmail])) !== null && $existing !== $user) {
                    $this->addFlash('error', 'That email address is already used by another account.');
                } elseif ($newEmail === $user->getEmail()) {
                    $this->addFlash('success', 'That is already your sign-in email.');
                } elseif (!$limiter->allowEmail($request, $newEmail)) {
                    $this->addFlash('error', 'Too many confirmation emails were requested. Please wait 15 minutes before trying again.');
                } else {
                    try {
                        $tokens->sendEmailVerification($user, $newEmail);
                        $this->addFlash('success', 'A confirmation link was sent to the new address. Your current sign-in email remains active until you confirm it.');
                    } catch (\Throwable) {
                        $this->addFlash('error', 'The confirmation email could not be sent. Your sign-in email was not changed.');
                    }
                }
            } elseif ($action === 'password') {
                $current = (string) $request->request->get('current_password');
                $new = (string) $request->request->get('new_password');
                $confirm = (string) $request->request->get('confirm_password');
                if (!$hasher->isPasswordValid($user, $current)) {
                    $this->addFlash('error', 'The current password is not correct.');
                } elseif (mb_strlen($new) < 12 || mb_strlen($new) > 128) {
                    $this->addFlash('error', 'Use a password between 12 and 128 characters.');
                } elseif ($new !== $confirm) {
                    $this->addFlash('error', 'The new password and confirmation do not match.');
                } else {
                    $user->setPassword($hasher->hashPassword($user, $new));
                    $accountTokens->invalidateAllFor($user);
                    $em->flush();
                    $this->addFlash('success', 'Your password has been updated.');
                }
            } elseif ($action === 'resend-verification') {
                if (!$user->isVerified()) {
                    if ($limiter->allowEmail($request, $user->getEmail())) {
                        try {
                            $tokens->sendEmailVerification($user);
                            $this->addFlash('success', 'A fresh confirmation link has been sent.');
                        } catch (\Throwable) {
                            $this->addFlash('error', 'The confirmation email could not be sent. Please try again later.');
                        }
                    } else {
                        $this->addFlash('error', 'Too many confirmation emails were requested. Please wait 15 minutes before trying again.');
                    }
                }
            }

            return $this->redirectToRoute($route);
        }

        return $this->render('account/settings.html.twig', [
            'user' => $user,
            'section' => $section,
            'bootstrap' => $bootstrap->build($user, null),
            'passkeys' => $section === 'passkeys'
                ? $em->getRepository(Passkey::class)->findBy(['user' => $user], ['createdAt' => 'DESC'])
                : [],
        ]);
    }

    private function requireUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        return $user;
    }
}
