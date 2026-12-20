<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\BoundedJsonBody;
use App\Service\VerificationNetworkException;
use App\Service\VerificationOAuth;
use App\Service\VerificationProviderException;
use App\Service\VerificationRequestGuard;
use App\Service\WebsiteVerification;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class VerificationProtocolController extends AbstractController
{
    public function __construct(
        private readonly VerificationRequestGuard $guard,
        private readonly BoundedJsonBody $bodies,
        #[Autowire(service: 'monolog.logger.verification')] private readonly LoggerInterface $logger,
    ) {}

    #[Route('/api/profiles/{publicId}/verification/{provider}/start', name: 'api_verification_oauth_start', requirements: ['provider' => 'github|linkedin|orcid'], methods: ['POST'])]
    public function oauthStart(string $publicId, string $provider, Request $request, VerificationOAuth $oauth): JsonResponse
    {
        return $this->action(function () use ($publicId, $provider, $request, $oauth): array {
            $profile = $this->guard->profile($publicId, $request);
            $this->bodies->read($request, 8192);
            return ['ok' => true, 'authorizationUrl' => $oauth->start($profile, $this->guard->user(), $provider, $request->getSession())];
        }, $provider.'.start');
    }

    #[Route('/verification/oauth/{provider}/callback', name: 'app_verification_oauth_callback', requirements: ['provider' => 'github|linkedin|orcid'], methods: ['GET'], priority: 50)]
    public function oauthCallback(string $provider, Request $request, VerificationOAuth $oauth): Response
    {
        $outcome = 'failed';
        $stage = 'state';
        $reason = null;
        try {
            $pending = $oauth->consumeState($provider, (string) $request->query->get('state', ''), $this->guard->user(), $request->getSession());
            $stage = 'profile_access';
            $profile = $this->guard->profile($pending['profileId'], $request, false);
            if ($request->query->has('error')) {
                $providerError = $request->query->get('error');
                if (in_array($providerError, ['access_denied', 'user_cancelled_login', 'user_cancelled_authorize'], true)) {
                    $outcome = 'cancelled';
                } else {
                    $stage = 'authorization';
                    $reason = VerificationProviderException::providerReason($providerError) ?? 'authorization_rejected';
                }
            } else {
                $stage = 'provider';
                $oauth->complete($profile, $provider, (string) $request->query->get('code', ''), $pending);
                $outcome = 'connected';
            }
        } catch (VerificationProviderException $error) {
            $stage = $error->stage;
            $reason = $error->reason;
        } catch (ConflictHttpException) {
            $outcome = 'in_use';
            $reason = 'account_already_bound';
        } catch (\InvalidArgumentException) {
            $outcome = $stage === 'state' ? 'expired' : 'failed';
            $reason = $stage === 'state' ? 'state_rejected' : 'validation_failed';
        } catch (HttpExceptionInterface|\RuntimeException|TransportExceptionInterface) {
            // Provider responses and authentication tokens must never appear in
            // redirect URLs, analytics, page HTML or exception flash messages.
            $outcome = 'failed';
            $reason = $stage === 'profile_access' ? 'access_denied' : 'request_failed';
        }
        $diagnostic = VerificationProviderException::diagnostic($stage, $reason);
        if ($diagnostic !== null) $this->logger->warning('Account connection was not completed.', ['provider' => $provider, 'stage' => $stage, 'reason' => $reason]);
        $parameters = ['verification' => $outcome, 'provider' => $provider];
        if ($outcome === 'failed' && $diagnostic !== null) $parameters['connection_error'] = $diagnostic;
        return $this->redirectToRoute('app_verification', $parameters);
    }

    #[Route('/api/profiles/{publicId}/verification/website/check', name: 'api_verification_website_check', methods: ['POST'])]
    public function websiteCheck(string $publicId, Request $request, WebsiteVerification $websites): JsonResponse
    {
        return $this->action(function () use ($publicId, $request, $websites): array {
            $profile = $this->guard->profile($publicId, $request);
            $data = $this->bodies->read($request, 8192);
            if (array_key_exists('url', $data)) throw new \InvalidArgumentException('Choose a saved profile link to check.');
            $proof = $websites->checkSavedLink($profile, $this->string($data, 'linkId', 100));
            return ['ok' => true, 'id' => $proof->getId(), 'message' => 'Website backlink confirmed.'];
        }, 'website.check');
    }

    /** @param callable():array<string,mixed> $action */
    private function action(callable $action, string $operation): JsonResponse
    {
        try {
            return $this->json($action());
        } catch (HttpExceptionInterface $error) {
            return $this->json(['error' => $error->getMessage()], $error->getStatusCode(), $error->getHeaders());
        } catch (\InvalidArgumentException $error) {
            return $this->json(['error' => $error->getMessage()], 400);
        } catch (VerificationNetworkException $error) {
            $reference = $error->diagnostic();
            $this->logger->warning('Verification network check was not completed.', ['operation' => $operation, 'reference' => $reference]);
            return $this->json(['error' => $error->getMessage().' Reference: '.$reference, 'reference' => $reference], 502);
        } catch (\RuntimeException|TransportExceptionInterface) {
            // A persistence/configuration failure is not evidence that DNS or
            // an external website failed. Never expose raw exception messages.
            $reference = $operation.'_failed';
            $this->logger->warning('Verification action was not completed.', ['operation' => $operation, 'reference' => $reference]);
            return $this->json(['error' => 'OpenProfile could not complete this action. Please try again; if it repeats, contact the profile operator. Reference: '.$reference, 'reference' => $reference], 500);
        }
    }

    /** @param array<string,mixed> $data */
    private function string(array $data, string $key, int $maxLength): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > $maxLength) throw new \InvalidArgumentException('Enter a valid '.$key.'.');
        return trim($value);
    }
}
