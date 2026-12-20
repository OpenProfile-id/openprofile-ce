<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\ProductionSafetySubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ProductionSafetySubscriberTest extends TestCase
{
    #[DataProvider('productionRequests')]
    public function testUnsafeProductionConfigurationAndUntrustedOriginsFailClosed(bool $debug, string $secret, string $baseUrl, string $requestUrl, ?int $expectedStatus): void
    {
        $subscriber = new ProductionSafetySubscriber('prod', $debug, $secret, $baseUrl, new NullLogger());
        $request = Request::create($requestUrl);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onRequest($event);
        self::assertSame($expectedStatus, $event->getResponse()?->getStatusCode());
        if ($event->hasResponse()) {
            self::assertStringNotContainsString($secret, $event->getResponse()->getContent());
            self::assertTrue($event->getResponse()->headers->hasCacheControlDirective('no-store'));
        }
    }

    public static function productionRequests(): iterable
    {
        $secret = str_repeat('ab', 32);
        yield 'correct HTTPS configuration' => [false, $secret, 'https://profiles.example', 'https://profiles.example/editor', null];
        yield 'development secret' => [false, 'placeholder', 'https://profiles.example', 'https://profiles.example', 503];
        yield 'debug in production' => [true, $secret, 'https://profiles.example', 'https://profiles.example', 503];
        yield 'HTTP base URL' => [false, $secret, 'http://profiles.example', 'https://profiles.example', 503];
        yield 'base URL credentials' => [false, $secret, 'https://username@profiles.example', 'https://profiles.example', 503];
        yield 'host header poisoning' => [false, $secret, 'https://profiles.example', 'https://attacker.example', 400];
        yield 'insecure request' => [false, $secret, 'https://profiles.example', 'http://profiles.example', 400];
    }

    public function testLocalDevelopmentRemainsUsable(): void
    {
        $subscriber = new ProductionSafetySubscriber('dev', true, 'local', 'http://localhost', new NullLogger());
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('http://localhost'), HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onRequest($event);
        self::assertFalse($event->hasResponse());
    }
}
