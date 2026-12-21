<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Access\Principal;
use App\Catalog\Entry;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;

/**
 * A short history per principal. Neither inputs nor upstream responses belong here.
 *
 * @phpstan-type Event array{request_id: string, time: string, operation: string, outcome: string, duration_ms: int}
 */
final readonly class Activity
{
    public function __construct(
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    /** @return list<Event> */
    public function recent(Principal $principal): array
    {
        return $this->cache->getItem('mosaic.activity.' . $principal->key())->get() ?? [];
    }

    /**
     * The last observed response belongs to a caller and a specific upstream identity.
     *
     * @return array{time: string, outcome: string}|null
     */
    public function lastCall(Principal $caller, string $version): ?array
    {
        return $this->cache->getItem('mosaic.last.' . $caller->key() . '.' . $version)->get();
    }

    /** Persist only sanitized event metadata. Never replay a call to repair a missing log. */
    public function record(Principal $principal, string $operation, string $outcome, int $start, ?Entry $attempt): void
    {
        $event = [
            'request_id' => bin2hex(random_bytes(12)),
            'time' => $this->clock->now()->format(DATE_ATOM),
            'operation' => $operation,
            'outcome' => $outcome,
            'duration_ms' => (int) ((hrtime(true) - $start) / 1e6),
        ];
        $this->logger->info('MOSAIC operation', $event + [
            'principal' => $principal->key(),
            'tool' => $attempt?->operation->name,
        ]);
        if ($attempt) {
            $last = $this->cache->getItem('mosaic.last.' . $principal->key() . '.' . $attempt->service->targetKey());
            $this->cache->save($last->set(['time' => $event['time'], 'outcome' => $outcome])->expiresAfter(3600));
        }

        try {
            $this->append($principal, $event);
        } catch (LockException) {
            $this->logger->warning('Activity history lock unavailable.');
        }
    }

    /**
     * History is best effort so a locked file cannot turn a completed mutation into a retry.
     *
     * @param Event $event
     */
    private function append(Principal $principal, array $event): void
    {
        $key = 'mosaic.activity.' . $principal->key();
        $lock = $this->locks->createLock($key);
        if ($lock->acquire()) {
            try {
                $item = $this->cache->getItem($key);
                $events = array_slice($item->get() ?? [], 0, 19);
                $this->cache->save($item->set([$event, ...$events])->expiresAfter(3600));
            } finally {
                $lock->release();
            }
        }
    }
}
