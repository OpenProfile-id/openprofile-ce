<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\PublicOutputCache;
use App\Service\PublicPerformance;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class PublicOutputCacheTest extends TestCase
{
    private string $directory;
    private PublicPerformance $performance;
    private Request $request;
    private ArrayAdapter $local;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/op-perf-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
        $stack = new RequestStack();
        $stack->push($this->request = Request::create('/never-record-this-handle'));
        $this->performance = new PublicPerformance($stack, $this->directory, 1);
        $this->local = new ArrayAdapter();
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/public-metrics.json');
        rmdir($this->directory);
    }

    private function cache(bool $enabled = true, string $redis = '', string $host = 'instance.example'): PublicOutputCache
    {
        return new PublicOutputCache($this->local, $this->performance, new NullLogger(), 'https://'.$host, 'test', $enabled, $redis);
    }

    public function testFallbackAndCountersKeepOnlyDailyAggregates(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $this->performance->start(new RequestEvent($kernel, $this->request, HttpKernelInterface::MAIN_REQUEST));
        $cache = $this->cache(redis: 'invalid://unconfigured');
        self::assertSame('one', $cache->remember('export', ['public'], fn () => 'one'));
        self::assertSame('one', $cache->remember('export', ['public'], fn () => self::fail('Unexpected cache miss')));
        self::assertSame('two', $cache->remember('export', ['changed'], fn () => 'two'));
        self::assertSame('other', $this->cache(host: 'other.example')->remember('export', ['public'], fn () => 'other'));
        $this->performance->finish(new ResponseEvent($kernel, $this->request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $stats = $this->performance->snapshot();
        self::assertSame(1, $stats['requests']);
        self::assertSame(1, $stats['hits']);
        self::assertSame(3, $stats['misses']);
        self::assertGreaterThanOrEqual(0, $stats['micros']);
        $file = $this->directory.'/public-metrics.json';
        self::assertStringNotContainsString('never-record-this-handle', file_get_contents($file));
        file_put_contents($file, json_encode(['day' => '2000-01-01'] + $stats));
        self::assertSame(0, $this->performance->snapshot()['requests']);
        file_put_contents($file, '{');
        self::assertSame(0, $this->performance->snapshot()['hits']);
    }

    public function testBypassUsesNeitherStoredValuesNorCounters(): void
    {
        $cache = $this->cache(false);
        self::assertSame('one', $cache->remember('qr', ['a'], fn () => 'one'));
        self::assertSame('two', $cache->remember('qr', ['a'], fn () => 'two'));
        self::assertFalse($this->request->attributes->has('_op_misses'));
        self::assertFalse($this->request->attributes->has('_op_hits'));
    }

    public function testNullAndFailedRendersAreNeverStoredOrRetried(): void
    {
        $cache = $this->cache();
        $calls = 0;
        try {
            $cache->remember('thumb', ['basis'], static function () use (&$calls) {
                ++$calls;
                throw new \LogicException('render failed');
            });
            self::fail('A rendering error must propagate');
        } catch (\LogicException $e) {
            self::assertSame('render failed', $e->getMessage());
        }
        self::assertSame(1, $calls);
        self::assertNull($cache->remember('thumb', ['basis'], fn () => null));
        self::assertSame('image', $cache->remember('thumb', ['basis'], fn () => 'image'));
    }
}
