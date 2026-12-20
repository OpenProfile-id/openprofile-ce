<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Best-effort daily counters for this PHP node. No URLs, identities or per-visitor records. */
final class PublicPerformance implements EventSubscriberInterface
{
    public const SAMPLE_RATE = 20;
    private const EMPTY = ['requests' => 0, 'hits' => 0, 'misses' => 0, 'micros' => 0];

    public function __construct(
        private readonly RequestStack $requests,
        #[Autowire('%kernel.cache_dir%')] private readonly string $directory,
        private readonly int $sampleRate = self::SAMPLE_RATE,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['start', 1024], KernelEvents::RESPONSE => ['finish', -1024]];
    }

    public function start(RequestEvent $event): void
    {
        if ($event->isMainRequest()) $event->getRequest()->attributes->set('_op_start', hrtime(true));
    }

    public function lookup(bool $hit): void
    {
        $attributes = $this->requests->getMainRequest()?->attributes;
        if (!$attributes) return;
        $key = $hit ? '_op_hits' : '_op_misses';
        $attributes->set($key, $attributes->getInt($key) + 1);
    }

    public function finish(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $attrs = $event->getRequest()->attributes;
        $start = $attrs->get('_op_start');
        $hits = $attrs->getInt('_op_hits');
        $misses = $attrs->getInt('_op_misses');
        if (!$start || ($hits === 0 && $misses === 0)) return;
        // A sampled request contributes all of its lookups together.
        if (random_int(1, $this->sampleRate) !== 1) return;
        $micros = intdiv(hrtime(true) - $start, 1000);

        // Skip a sample under contention rather than serializing public traffic.
        $file = @fopen($this->directory.'/public-metrics.json', 'c+');
        if (!$file) return;
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) return;
            $today = gmdate('Y-m-d');
            $stats = $this->read($file, $today);
            ++$stats['requests'];
            $stats['hits'] += $hits;
            $stats['misses'] += $misses;
            $stats['micros'] += $micros;
            rewind($file);
            @ftruncate($file, 0);
            @fwrite($file, json_encode(['day' => $today] + $stats, JSON_THROW_ON_ERROR));
        } finally {
            fclose($file);
        }
    }

    /** @return array{requests:int, hits:int, misses:int, micros:int} */
    public function snapshot(): array
    {
        $file = @fopen($this->directory.'/public-metrics.json', 'r');
        if (!$file) return self::EMPTY;
        try {
            return flock($file, LOCK_SH) ? $this->read($file, gmdate('Y-m-d')) : self::EMPTY;
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private function read($file, string $today): array
    {
        $data = json_decode((string) stream_get_contents($file, 512), true);
        if (($data['day'] ?? null) !== $today) return self::EMPTY;
        foreach (self::EMPTY as $key => $_) {
            if (!is_int($data[$key] ?? null) || $data[$key] < 0) return self::EMPTY;
        }
        return array_intersect_key($data, self::EMPTY);
    }
}
