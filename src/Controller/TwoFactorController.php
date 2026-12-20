<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Security\TwoFactorSession;
use App\Service\Totp;
use App\Service\TwoFactorLimiter;
use App\Service\TwoFactorManager;
use App\Service\TwoFactorSecrets;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/account/two-factor', priority: 100)]
final class TwoFactorController extends AbstractController
{
    public function __construct(private readonly TwoFactorSession $state, private readonly TwoFactorManager $manager, private readonly TwoFactorSecrets $secrets, private readonly Totp $totp, private readonly TwoFactorLimiter $limiter, private readonly string $instanceName) {}

    #[Route('/manage', name: 'app_two_factor_settings', methods: ['GET', 'POST'])]
    #[Route('', name: 'app_two_factor_legacy_submit', methods: ['POST'])]
    public function settings(Request $request): Response
    {
        $user = $this->requireUser();
        $session = $request->getSession();
        if (!$this->isGranted('IS_AUTHENTICATED_FULLY')) return $this->render('security/two_factor.html.twig', ['mode'=>'reauthenticate']);
        if ($user->isTwoFactorEnabled() && !$this->state->isVerified($session, $user)) return $this->redirectToRoute('app_two_factor_challenge', status: 303);
        if (!$user->isVerified()) return $this->render('security/two_factor.html.twig', ['mode'=>'verify_email']);
        $admin = in_array('ROLE_ADMIN', $user->getRoles(), true);
        $error = null;
        if ($request->isMethod('POST')) {
            $action = $request->request->getString('action');
            if (!in_array($action, ['enable', 'disable', 'regenerate'], true) || !$this->isCsrfTokenValid('two_factor_'.$action, $request->request->getString('_token'))) throw $this->createAccessDeniedException('The security form expired.');
            if ($action === 'disable' && $admin) throw $this->createAccessDeniedException('Administrators must use two-factor authentication.');
            $this->limiter->consume($request, $user);
            $password = $request->request->getString('current_password');
            $code = trim($request->request->getString('code'));
            if (strlen($password) > 1024 || strlen($code) > 40) throw $this->createAccessDeniedException('Invalid credentials.');
            $codes = null;
            if ($action === 'enable' && !$user->isTwoFactorEnabled()) {
                $pending = $this->pendingSecret($request, $user);
                if ($pending === null) {
                    $error = 'The setup expired. Scan the new QR code and try again.';
                } else {
                    $codes = $this->manager->enroll($user, $pending, $password, $code);
                }
            } elseif ($action === 'regenerate' && $user->isTwoFactorEnabled()) {
                $codes = $this->manager->regenerate($user, $password, $code);
            } elseif ($action === 'disable' && $this->manager->disable($user, $password, $code)) {
                $this->state->clear($session);
                $session->migrate(true);
                $this->addFlash('success', 'Two-factor authentication has been disabled. Other sessions were signed out.');
                return $this->redirectToRoute('app_account_two_factor', status: 303);
            }
            if (is_array($codes)) {
                $this->state->markVerified($session, $user);
                // Display exactly once in this response, never via flash/session storage.
                return $this->render('security/two_factor.html.twig', ['mode'=>'recovery', 'codes'=>$codes, 'admin'=>$admin, 'destination'=>$session->remove(TwoFactorSession::ADMIN_TARGET) && $admin ? 'admin_dashboard' : 'app_account_two_factor']);
            }
            $error ??= 'The password or code is incorrect, expired or already used. Try a fresh code.';
        }
        if ($user->isTwoFactorEnabled()) {
            return $this->render('security/two_factor.html.twig', ['mode'=>'manage', 'admin'=>$admin, 'remaining'=>count($user->getTwoFactorRecoveryHashes()), 'error'=>$error]);
        }
        $secret = $this->pendingSecret($request, $user);
        if ($secret === null) {
            $secret = $this->totp->generateSecret();
            $session->set(TwoFactorSession::ENROLLMENT, ['binding'=>$this->state->binding($user), 'expires'=>time()+600, 'secret'=>$this->secrets->encrypt($user->getId(), $secret)]);
        }
        $uri = 'otpauth://totp/'.rawurlencode($this->instanceName).':'.rawurlencode($user->getEmail()).'?secret='.$secret.'&issuer='.rawurlencode($this->instanceName).'&algorithm=SHA1&digits=6&period=30';
        $writer = new Writer(new ImageRenderer(new RendererStyle(320, 4), new SvgImageBackEnd()));
        $qr = 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($uri, 'UTF-8', ErrorCorrectionLevel::M()));
        return $this->render('security/two_factor.html.twig', ['mode'=>'setup', 'secret'=>$secret, 'qr'=>$qr, 'admin'=>$admin, 'error'=>$error]);
    }

    #[Route('/challenge', name: 'app_two_factor_challenge', methods: ['GET', 'POST'])]
    public function challenge(Request $request): Response
    {
        $user = $this->requireUser();
        $session = $request->getSession();
        if (!$this->isGranted('IS_AUTHENTICATED_FULLY')) return $this->render('security/two_factor.html.twig', ['mode'=>'reauthenticate']);
        if (!$user->isTwoFactorEnabled() || $this->state->isVerified($session, $user)) return $this->continue($request, $user);
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('two_factor_challenge', $request->request->getString('_token'))) throw $this->createAccessDeniedException('The security form expired.');
            $this->limiter->consume($request, $user);
            $code = trim($request->request->getString('code'));
            if (strlen($code) <= 40 && $this->manager->verify($user, $code)) {
                $this->state->markVerified($session, $user);
                return $this->continue($request, $user);
            }
            $error = 'The code is incorrect, expired or already used. Try a fresh code or a recovery code.';
        }
        return $this->render('security/two_factor.html.twig', ['mode'=>'challenge', 'error'=>$error]);
    }

    private function pendingSecret(Request $request, User $user): ?string
    {
        $pending = $request->getSession()->get(TwoFactorSession::ENROLLMENT);
        if (!is_array($pending) || !is_int($pending['expires'] ?? null) || $pending['expires'] < time() || !is_string($pending['binding'] ?? null) || !hash_equals($this->state->binding($user), $pending['binding']) || !is_string($pending['secret'] ?? null)) return null;
        return $this->secrets->decrypt($user->getId(), $pending['secret']);
    }
    private function continue(Request $request, User $user): Response
    {
        $adminTarget = $request->getSession()->remove(TwoFactorSession::ADMIN_TARGET);
        return $this->redirectToRoute($adminTarget && in_array('ROLE_ADMIN', $user->getRoles(), true) ? 'admin_dashboard' : 'app_workspace_home', status: 303);
    }
    private function requireUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || $user->getId() === null || $user->isSuspended()) throw $this->createAccessDeniedException();
        return $user;
    }
}
