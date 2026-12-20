<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\SecurityHeadersSubscriber;
use App\EventSubscriber\VerificationPrivacySubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\HttpKernel\Profiler\ProfilerStorageInterface;

final class VerificationPrivacySubscriberTest extends TestCase
{
    public function testVerificationTokensAreExcludedWithoutRemovingSecurityHeaders(): void
    {
        $profiler = new Profiler($this->createStub(ProfilerStorageInterface::class));
        $privacy = new VerificationPrivacySubscriber($profiler);
        $headers = new SecurityHeadersSubscriber('test', new RequestStack());
        $kernel = $this->createStub(HttpKernelInterface::class);
        foreach (['/api/profiles/per_test/verification/github/start', '/api/profiles/per_test/verification/work-email/confirm', '/verification/oauth/github/callback?code=PRIVATE_CODE'] as $path) {
            $profiler->enable();
            $request = Request::create('https://profiles.example'.$path);
            $request->attributes->set('_route', str_starts_with($path, '/api/') ? 'api_verification_action' : 'app_verification_oauth_callback');
            $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
            $privacy->onRequest($event);
            $headers->onRequest($event);
            self::assertFalse($profiler->isEnabled());
            self::assertNotEmpty($request->attributes->get('_csp_nonce'));
            $response = new Response('{}', 403, ['Content-Type' => 'application/json']);
            $headers->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
            self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            self::assertNotEmpty($response->headers->get('Content-Security-Policy'));
        }
        $profiler->enable();
        $privacy->onRequest(new RequestEvent($kernel, Request::create('/editor'), HttpKernelInterface::MAIN_REQUEST));
        self::assertTrue($profiler->isEnabled());
        (new VerificationPrivacySubscriber())->onRequest(new RequestEvent($kernel, Request::create('/verification/oauth/github/callback'), HttpKernelInterface::MAIN_REQUEST));
        self::assertTrue(true, 'Production works without a profiler service.');
    }

    public function testSecondTabDuringOAuthCannotCollectTheLiveSessionVerifier(): void
    {
        $profiler = new Profiler($this->createStub(ProfilerStorageInterface::class));
        $privacy = new VerificationPrivacySubscriber($profiler);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('openprofile.verification.oauth', ['verifier' => 'PRIVATE_VERIFIER', 'expiresAt' => time() + 600]);
        $request = Request::create('/editor');
        $request->setSession($session);
        $request->cookies->set($session->getName(), $session->getId());
        $privacy->onSessionRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertFalse($profiler->isEnabled());
    }
}
