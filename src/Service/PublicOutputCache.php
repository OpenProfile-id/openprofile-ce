<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/** Internal results only. Callers must check publication and permissions before every read. */
final class PublicOutputCache
{
    // For small format conversions local rendering is cheaper than cache I/O.
    public const MIN_FORMAT_BYTES = 2048;

    private ?CacheInterface $pool = null;

    public function __construct(
        #[Autowire(service: 'cache.public_outputs')] private readonly CacheInterface $local,
        private readonly PublicPerformance $performance,
        private readonly LoggerInterface $logger,
        private readonly string $baseUrl,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
        #[Autowire('%env(bool:OPENPROFILE_CACHE_ENABLED)%')] private readonly bool $enabled,
        #[Autowire('%env(OPENPROFILE_REDIS_DSN)%')] #[\SensitiveParameter] private readonly string $redisDsn,
    ) {}

    public function isEnabled(): bool { return $this->enabled; }

    /**
     * Changing any public input immediately selects a new key, even within
     * the same second. An older in-flight render can only fill its own key.
     * Never pass a request, a Doctrine object, a private draft or a complete response.
     *
     * @template T
     * @param array<mixed> $inputs
     * @param callable(): T $build
     * @return T
     */
    public function remember(string $kind, array $inputs, callable $build, int $seconds = 600, int $minimumBytes = 0): mixed
    {
        if (!$this->enabled) return $build();

        $data = serialize($inputs);
        if (strlen($data) < $minimumBytes) return $build();
        $key = 'op120.'.$kind.'.'.hash('sha256', serialize([$this->baseUrl, $this->environment]).$data);
        unset($data);
        $computed = false;
        try {
            $value = $this->pool()->get($key, static function (ItemInterface $item, bool &$save) use ($build, $seconds, &$computed) {
                $computed = true;
                $item->expiresAfter($seconds);
                $result = $build();
                if ($result === null) $save = false;
                return $result;
            });
        } catch (\Throwable $e) {
            // Do not swallow or retry exceptions from application code.
            if ($computed) throw $e;
            $this->logger->warning('Public cache read failed. Rendering directly.', ['type' => $e::class]);
            $this->performance->lookup(false);
            return $build();
        }
        $this->performance->lookup(!$computed);

        return $value;
    }

    private function pool(): CacheInterface
    {
        if ($this->pool !== null) return $this->pool;
        if ($this->redisDsn !== '') {
            try {
                $connection = RedisAdapter::createConnection($this->redisDsn, [
                    'timeout' => 0.25, 'read_timeout' => 0.25, 'lazy' => false,
                ]);
                return $this->pool = new RedisAdapter($connection, 'openprofile');
            } catch (\Throwable $e) {
                // A DSN may contain a password. Do not log the exception message or URL.
                $this->logger->warning('Public Redis cache unavailable. Using local storage.', ['type' => $e::class]);
            }
        }
        return $this->pool = $this->local;
    }
}
