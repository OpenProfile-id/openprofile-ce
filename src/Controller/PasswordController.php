<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\AccountTokenType;
use App\Form\Model\PasswordResetData;
use App\Form\PasswordResetType;
use App\Repository\AccountTokenRepository;
use App\Repository\UserRepository;
use App\Service\AccountTokenManager;
use App\Service\AccountRequestLimiter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class PasswordController extends AbstractController
{
    #[Route('/forgot-password', name: 'app_forgot_password', methods: ['GET', 'POST'])]
    public function forgot(Request $request, UserRepository $users, AccountTokenManager $tokens, AccountRequestLimiter $limiter): Response
    {
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('forgot_password', (string) $request->request->get('_token'))) {
            $email = mb_strtolower(trim((string) $request->request->get('email')));
            if ($limiter->allowEmail($request, $email) && ($user = $users->findOneBy(['email' => $email])) !== null && !$user->isSuspended()) {
                try { $tokens->sendPasswordReset($user); } catch (\Throwable) {}
            }
            $this->addFlash('success', 'If an account exists for that address and the request can be processed, a reset link has been sent. Please wait 15 minutes before requesting another link.');
            return $this->redirectToRoute('app_login');
        }
        return $this->render('security/forgot_password.html.twig');
    }

    #[Route('/reset-password/{token}', name: 'app_reset_password', methods: ['GET', 'POST'])]
    public function reset(
        string $token,
        Request $request,
        AccountTokenRepository $tokens,
        UserPasswordHasherInterface $hasher,
        EntityManagerInterface $em,
    ): Response {
        $accountToken = $tokens->findUsable($token, AccountTokenType::ResetPassword);
        if ($accountToken === null) throw $this->createNotFoundException('This reset link is invalid or has expired.');

        $data = new PasswordResetData();
        $form = $this->createForm(PasswordResetType::class, $data);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->wrapInTransaction(function () use ($accountToken, $tokens, $hasher, $data): void {
                if (!$tokens->consumeIfUsable($accountToken)) throw $this->createNotFoundException('This reset link is invalid or has expired.');
                $user = $accountToken->getUser();
                $user->setPassword($hasher->hashPassword($user, $data->plainPassword));
                $tokens->invalidateAllFor($user);
            });
            $this->addFlash('success', 'Your password has been updated.');
            return $this->redirectToRoute('app_login');
        }
        return $this->render('security/reset_password.html.twig', ['form' => $form]);
    }

    #[Route('/verify-email/{token}', name: 'app_verify_email', methods: ['GET'])]
    public function verify(
        string $token,
        AccountTokenRepository $tokens,
        UserRepository $users,
        EntityManagerInterface $em,
    ): Response {
        $accountToken = $tokens->findUsable($token, AccountTokenType::VerifyEmail);
        if ($accountToken === null) throw $this->createNotFoundException('This verification link is invalid or has expired.');

        $em->wrapInTransaction(function () use ($accountToken, $tokens, $users): void {
            if (!$tokens->consumeIfUsable($accountToken)) throw $this->createNotFoundException('This verification link is invalid or has expired.');
            $user = $accountToken->getUser();
            $newEmail = mb_strtolower(trim((string) ($accountToken->getPayload()['email'] ?? '')));
            if ($newEmail !== '') {
                $existing = $users->findOneBy(['email' => $newEmail]);
                if ($existing !== null && $existing !== $user) {
                    throw $this->createNotFoundException('This email address is no longer available. Request another email change from Account settings.');
                }
                $user->setEmail($newEmail);
            }
            $user->setVerified(true);
            $tokens->invalidateAllFor($user);
        });
        $this->addFlash('success', 'Your email address has been confirmed.');
        return $this->redirectToRoute('app_login');
    }
}
