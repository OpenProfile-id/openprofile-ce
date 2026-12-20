<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Profile;
use App\Entity\ProfileMembership;
use App\Entity\User;
use App\Enum\MembershipRole;
use App\Enum\ProfileType;
use App\Form\Model\RegistrationData;
use App\Form\RegistrationType;
use App\Repository\ProfileRepository;
use App\Repository\UserRepository;
use App\Service\AccountTokenManager;
use App\Service\AccountRequestLimiter;
use App\Service\HandlePolicy;
use App\Service\ProfileDraftFactory;
use App\Service\ProfileIdGenerator;
use App\Service\RegistrationBotProtection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class RegistrationController extends AbstractController
{
    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    public function register(
        Request $request,
        EntityManagerInterface $em,
        UserPasswordHasherInterface $passwordHasher,
        ProfileIdGenerator $ids,
        ProfileDraftFactory $drafts,
        HandlePolicy $handles,
        ProfileRepository $profiles,
        UserRepository $users,
        AccountTokenManager $tokens,
        AccountRequestLimiter $limiter,
        RegistrationBotProtection $botProtection,
        #[Autowire('%env(bool:OPENPROFILE_REGISTRATION_ENABLED)%')] bool $registrationEnabled,
    ): Response {
        if ($this->getUser() !== null) return $this->redirectToRoute('app_workspace_home');
        if (!$registrationEnabled) throw new AccessDeniedHttpException('Registration is closed.');

        // Do not leave one-use credentials in the request profiler's input.
        $challengeToken = $request->request->all()['cf-turnstile-response'] ?? null;
        $request->request->remove('cf-turnstile-response');
        $data = new RegistrationData();
        $data->handle = $handles->normalize((string) $request->query->get('username', ''));
        $form = $this->createForm(RegistrationType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if (($error = $handles->error($data->handle)) !== null) $form->get('handle')->addError(new FormError($error));
            if (!$profiles->isHandleAvailable($data->handle)) $form->get('handle')->addError(new FormError('This OpenProfile address is already in use.'));
            if ($users->findOneBy(['email' => mb_strtolower(trim($data->email))]) !== null) {
                $form->get('email')->addError(new FormError('An account already exists for this email address.'));
            }
        }

        if ($form->isSubmitted() && $form->isValid()) {
            if (($error = $botProtection->validate($challengeToken, $request)) !== null) {
                $form->addError(new FormError($error));
            }
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $limiter->registration($request);
            $user = (new User())->setEmail($data->email);
            $user->setPassword($passwordHasher->hashPassword($user, $data->plainPassword));

            $profile = new Profile($ids->generate(ProfileType::Person), ProfileType::Person, $data->handle);
            $profile->setDraftData($drafts->create(ProfileType::Person, $data->handle));
            $membership = new ProfileMembership($user, $profile, MembershipRole::Owner);

            $em->persist($user);
            $em->persist($profile);
            $em->persist($membership);
            $em->flush();

            try {
                if ($limiter->allowEmail($request, $user->getEmail())) {
                    $tokens->sendEmailVerification($user);
                } else {
                    $this->addFlash('warning', 'Your account was created. Please wait 15 minutes before requesting a confirmation email from Account settings.');
                }
            } catch (\Throwable) {
                $this->addFlash('warning', 'Your account was created, but the verification email could not be sent. You can resend it from Account settings.');
            }

            $this->addFlash('success', 'Your account is ready. Check your inbox to confirm your email address.');
            return $this->redirectToRoute('app_login');
        }

        return $this->render('security/register.html.twig', ['form' => $form, 'turnstile' => $botProtection->view()]);
    }
}
