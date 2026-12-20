<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\AppleWalletPass;
use App\Service\GoogleWalletPass;
use App\Service\GoogleWalletPassException;
use App\Service\ProfileResolver;
use App\Service\WalletPassConfig;
use App\Service\WalletPassData;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class WalletPassController extends AbstractController
{
    #[Route('/app/sharing/wallet/{provider}', name: 'app_wallet_pass_issue', requirements: ['provider' => 'apple|google'], methods: ['POST'])]
    public function issue(
        string $provider, Request $request, ProfileResolver $resolver, WalletPassConfig $config,
        WalletPassData $data, AppleWalletPass $apple, GoogleWalletPass $google, LoggerInterface $logger,
        #[Autowire(service: 'limiter.wallet_pass_issue')] RateLimiterFactory $limiter,
    ): Response {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        // ProfileResolver enforces membership; never accept card content from POST.
        $profile = $resolver->resolve($user, $request);
        $token = $request->request->all()['_token'] ?? null;
        if (!is_string($token) || !$this->isCsrfTokenValid('wallet_pass_'.$provider.'_'.$profile->getPublicId(), $token)) throw $this->createAccessDeniedException('Reload Sharing and try again.');
        if (!$config->available($provider)) throw $this->createNotFoundException('Wallet passes are not enabled for this provider.');
        $card = $data->forProfile($profile);
        if ($card === null) throw $this->createNotFoundException('Publish your profile before creating a pass.');
        $limit = $limiter->create('user:'.$user->getId())->consume();
        if (!$limit->isAccepted()) throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many pass requests. Try again shortly.');
        $request->attributes->set('_disable_toolbar', true);
        $headers = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive'];
        try {
            if ($provider === 'apple') {
                return new Response($apple->issue($card), 200, $headers + [
                    'Content-Type' => 'application/vnd.apple.pkpass',
                    'Content-Disposition' => HeaderUtils::makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'openprofile-'.$profile->getPublicId().'.pkpass'),
                ]);
            }
            // Render a separate local confirmation with the signed link. Avoid
            // external POST redirects under CSP form-action 'self'. No tokens in session or logs.
            $url = $google->issue($card);
            return $this->render('workspace/wallet-pass-result.html.twig', ['profile' => $profile, 'provider' => $provider, 'saveUrl' => $url], new Response('', 200, $headers));
        } catch (\Throwable $failure) {
            // Fixed codes only; never log exception traces, credentials, response bodies or signed links.
            $reference = $provider === 'google'
                ? ($failure instanceof GoogleWalletPassException ? $failure->reference : 'google.unexpected')
                : null;
            $logger->warning('Wallet pass issuance failed.', ['provider' => $provider, 'reference' => $reference]);
            return $this->render('workspace/wallet-pass-result.html.twig', ['profile' => $profile, 'provider' => $provider, 'saveUrl' => null, 'reference' => $reference], new Response('', 503, $headers));
        }
    }
}
