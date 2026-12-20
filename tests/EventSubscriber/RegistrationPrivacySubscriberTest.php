<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\RegistrationPrivacySubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\HttpKernel\Profiler\ProfilerStorageInterface;

final class RegistrationPrivacySubscriberTest extends TestCase
{
    public function testEnabledRegistrationAndChallengePostsCannotBeCollected(): void
    {
        $profiler = new Profiler($this->createStub(ProfilerStorageInterface::class));
        $kernel = $this->createStub(HttpKernelInterface::class);
        foreach ([
            [true, '/register', [], false],
            [true, '/register.html', [], false],
            [true, '/editor', [], true],
            [false, '/register', [], true],
            [false, '/register', ['cf-turnstile-response' => 'PRIVATE_ONE_USE_TOKEN'], false],
            [true, '/unexpected-target', ['cf-turnstile-response' => 'PRIVATE_ONE_USE_TOKEN'], false],
        ] as [$enabled, $path, $parameters, $collect]) {
            $profiler->enable();
            $request = Request::create($path, $parameters ? 'POST' : 'GET', $parameters);
            (new RegistrationPrivacySubscriber($enabled, $profiler))->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            self::assertSame($collect, $profiler->isEnabled(), $path);
        }
    }

    public function testNoProfilerIsNeededAndSubrequestsCannotChangeCollection(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/register');
        (new RegistrationPrivacySubscriber(true))->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $profiler = new Profiler($this->createStub(ProfilerStorageInterface::class));
        $profiler->enable();
        (new RegistrationPrivacySubscriber(true, $profiler))->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));
        self::assertTrue($profiler->isEnabled());
    }
}
