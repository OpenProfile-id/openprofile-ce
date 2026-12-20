<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\SecurityHeadersSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class SecurityHeadersSubscriberTest extends TestCase
{
    public function testPrivateResponsesAndErrorsAreNotStoredAndExecutableScriptsRequireANonce(): void
    {
        $subscriber = new SecurityHeadersSubscriber('prod', new RequestStack());
        $kernel = $this->createStub(HttpKernelInterface::class);
        $nonces = [];
        foreach ([['app_editor', '/editor', 200], ['api_profile_state', '/api/profiles/private/state', 403], ['', '/reset-password/secret-token', 400]] as [$route, $path, $status]) {
            $request = Request::create('https://profiles.example'.$path);
            $request->attributes->set('_route', $route);
            $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            $nonces[] = $nonce = $request->attributes->get('_csp_nonce');
            self::assertSame(32, strlen(base64_decode($nonce, true)));
            $response = new Response('{}', $status, ['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=300', 'ETag' => 'old']);
            $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
            self::assertFalse($response->headers->has('ETag'));
            self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
            $csp = $response->headers->get('Content-Security-Policy');
            self::assertStringContainsString("script-src 'self' 'nonce-".$nonce."'", $csp);
            self::assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);
            self::assertStringContainsString("frame-ancestors 'none'", $csp);
            self::assertStringContainsString("form-action 'self'", $csp);
            self::assertStringContainsString("script-src 'self' 'nonce-".$nonce."';", $csp);
            self::assertStringContainsString("connect-src 'self';", $csp);
            self::assertStringNotContainsString('plausible.io', $csp);
            self::assertStringNotContainsString('bridge.worldcoin.org', $csp);
        }
        self::assertCount(3, array_unique($nonces));
    }

    public function testCommunityPagesNeverAllowAnalytics(): void
    {
        $subscriber = new SecurityHeadersSubscriber('prod', new RequestStack());
        $kernel = $this->createStub(HttpKernelInterface::class);
        foreach (['public_profile', 'public_profile_team', 'app_login', 'app_editor', 'app_home'] as $route) {
            $request = Request::create('https://profiles.example/');
            $request->attributes->set('_route', $route);
            $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            $response = new Response('', 200, ['Content-Type' => 'text/html']);
            $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
            $csp = $response->headers->get('Content-Security-Policy');
            self::assertStringNotContainsString('plausible.io', $csp, $route);
            self::assertStringContainsString("connect-src 'self';", $csp, $route);
        }
    }

    public function testErrorSubrequestsUseTheMainResponseNonce(): void
    {
        $requests = new RequestStack();
        $subscriber = new SecurityHeadersSubscriber('prod', $requests);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $main = Request::create('https://profiles.example/reset-password/invalid-token');
        $requests->push($main);
        $subscriber->onRequest(new RequestEvent($kernel, $main, HttpKernelInterface::MAIN_REQUEST));
        $nonce = $main->attributes->get('_csp_nonce');

        // ErrorListener replaces the attributes rather than copying the nonce.
        $error = $main->duplicate(null, null, ['_controller' => 'error_controller']);
        $requests->push($error);
        $subscriber->onRequest(new RequestEvent($kernel, $error, HttpKernelInterface::SUB_REQUEST));
        self::assertNotEmpty($nonce);
        self::assertSame($nonce, $error->attributes->get('_csp_nonce'));

        $requests->pop();
        $response = new Response('', 404, ['Content-Type' => 'text/html']);
        $subscriber->onResponse(new ResponseEvent($kernel, $main, HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertStringContainsString("'nonce-".$nonce."'", $response->headers->get('Content-Security-Policy'));
    }

    public function testHtmlNoncesAreNeverCachedButPublicDataRetainsItsCachePolicy(): void
    {
        $subscriber = new SecurityHeadersSubscriber('test', new RequestStack());
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('https://profiles.example/public-person');
        $request->attributes->set('_route', 'public_profile');
        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        foreach (['text/html' => true, 'application/json' => false] as $mime => $noStore) {
            $response = new Response('', 200, ['Content-Type' => $mime, 'Cache-Control' => 'public, max-age=300']);
            $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
            self::assertSame($noStore, $response->headers->hasCacheControlDirective('no-store'));
            self::assertSame(!$noStore, $response->headers->hasCacheControlDirective('public'));
        }
    }

    public function testPublicDataConditionalResponsesRetainValidatorsButErrorsDoNot(): void
    {
        $subscriber = new SecurityHeadersSubscriber('test', new RequestStack());
        $kernel = $this->createStub(HttpKernelInterface::class);
        foreach (['public_profile_id_format', 'public_profile_embed_data', 'public_profile_embed_photo', 'profile_photo'] as $route) {
            $request = Request::create('https://profiles.example/public-data');
            $request->attributes->set('_route', $route);
            $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            foreach ([200, 206, 304, 301, 404, 500] as $status) {
                $response = new Response('', $status, ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-cache', 'ETag' => 'W/"example"']);
                $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
                $valid = in_array($status, [200, 206, 304], true);
                self::assertSame($valid, $response->headers->has('ETag'));
                self::assertSame(!$valid, $response->headers->hasCacheControlDirective('no-store'));
                self::assertTrue($response->headers->hasCacheControlDirective('private'));
            }
        }
    }

    public function testLogoutRouteAndStatusAloneCannotTriggerBrowserStorageDeletion(): void
    {
        $subscriber = new SecurityHeadersSubscriber('test', new RequestStack());
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('https://profiles.example/logout', 'POST');
        $request->attributes->set('_route', 'app_logout');
        foreach ([302, 403] as $status) {
            $response = new Response('', $status);
            $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
            self::assertFalse($response->headers->has('Clear-Site-Data'));
        }
    }

    public function testTurnstilePermissionsAreLimitedToEnabledRegistration(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        foreach ([false, true] as $enabled) {
            $subscriber = new SecurityHeadersSubscriber('prod', new RequestStack(), $enabled);
            foreach (['app_register' => '/register', 'app_home' => '/', 'app_login' => '/login', 'app_username_availability' => '/api/username-availability'] as $route => $path) {
                $request = Request::create('https://profiles.example'.$path);
                $request->attributes->set('_route', $route);
                $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
                $response = new Response('', 200, ['Content-Type' => 'text/html']);
                $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
                $csp = $response->headers->get('Content-Security-Policy');
                self::assertSame($enabled && $route === 'app_register', str_contains($csp, 'https://challenges.cloudflare.com'));
                self::assertStringContainsString("'nonce-".$request->attributes->get('_csp_nonce')."'", $csp);
                self::assertStringContainsString("frame-ancestors 'none'", $csp);
                self::assertStringContainsString("form-action 'self'", $csp);
                self::assertStringNotContainsString('plausible.io', $csp);
                self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
                if ($enabled && $route === 'app_register') {
                    self::assertStringContainsString("'nonce-".$request->attributes->get('_csp_nonce')."' https://challenges.cloudflare.com;", $csp);
                    self::assertStringContainsString('frame-src https://challenges.cloudflare.com;', $csp);
                }
            }
        }
    }
}
