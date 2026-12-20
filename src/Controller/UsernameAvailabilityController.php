<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ProfileRepository;
use App\Service\HandlePolicy;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

final class UsernameAvailabilityController extends AbstractController
{
    #[Route('/site/username-availability', name: 'app_username_availability', methods: ['GET'], priority: 50)]
    public function check(
        Request $request,
        HandlePolicy $handles,
        ProfileRepository $profiles,
        #[Autowire(service: 'limiter.username_availability')] RateLimiterFactory $limiter,
        LoggerInterface $logger,
    ): JsonResponse {
        $username = '';
        try {
            // Read the complete query bag so array-valued input cannot throw.
            // Bound and validate the raw string before normalizing or echoing it.
            $raw = $request->query->all()['username'] ?? '';
            $validInput = is_string($raw) && strlen($raw) <= 128 && mb_check_encoding($raw, 'UTF-8');
            if ($validInput) $username = $handles->normalize($raw);

            $limit = $limiter->create('ip:'.hash('sha256', $request->getClientIp() ?? 'unknown'))->consume();
            if (!$limit->isAccepted()) {
                return $this->result($username, null, 'rate_limited', 'Too many username checks. Please try again in a moment.', 429, [
                    'Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()),
                ]);
            }

            $error = $handles->error($username);
            if (!$validInput || $error !== null) {
                $reserved = $validInput && in_array($username, $handles->reservedNames(), true);
                return $this->result($username, false, $reserved ? 'reserved' : 'invalid', $error ?? 'Please enter a valid username.');
            }

            // The same registry guards registration, including unpublished,
            // deleted and historical handles. No identity or profile data leaves it.
            $available = $profiles->isHandleAvailable($username);
            return $this->result($username, $available, $available ? 'available' : 'taken', $available
                ? 'This username is available.'
                : 'This username is already in use.');
        } catch (\Throwable $error) {
            $logger->error('Could not check username availability.', ['exception' => $error]);
            return $this->result($username, null, 'error', 'Username availability could not be checked. Please try again.', 503);
        }
    }

    private function result(string $username, ?bool $available, string $status, string $message, int $httpStatus = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse([
            'username' => $username,
            'available' => $available,
            'status' => $status,
            'message' => $message,
        ], $httpStatus, ['Cache-Control' => 'private, no-store', ...$headers]);
    }
}
