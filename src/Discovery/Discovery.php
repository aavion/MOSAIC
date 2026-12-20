<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Access\Decision;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\Operation;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/** Cache complete upstream listings, never a caller's permission decisions. */
final readonly class Discovery
{
    private const GRACE_SECONDS = 300;

    public function __construct(
        private McpUpstream $remote,
        private OpenApiUpstream $openApi,
        private CacheItemPoolInterface $cache,
        private LockFactory $locks,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, Operation> Reapply the current selector rules on every read. */
    public function operations(Connection $service, Principal $caller, bool $refresh = false, bool $dryRun = false, ?Deadline $deadline = null): array
    {
        return $this->select($service, $this->snapshot($service, $caller, $refresh, $dryRun, $deadline));
    }

    /** Return diagnostics only for operations visible under the current rules. */
    public function inspect(Connection $service, Principal $caller, Decision $default, bool $dryRun): array
    {
        $tools = $this->snapshot($service, $caller, true, $dryRun);
        $unsupported = [];
        foreach ($tools as $tool) {
            if (isset($tool['error'])) {
                $rule = $service->discovery->select($tool['name']);
                if ($rule && $service->policy->decide($caller, $default, $rule)->visible()) {
                    $unsupported[] = ['name' => $tool['name'], 'reason' => $tool['error']];
                }
            }
        }

        return ['tools' => $this->select($service, $tools), 'unsupported' => $unsupported];
    }

    /** Read the previous listing without initiating a refresh. */
    public function previous(Connection $service, Principal $caller): array
    {
        $snapshot = $this->cache->getItem($this->key($service, $caller))->get();

        return $this->select($service, $snapshot['tools'] ?? []);
    }

    /** @return array<string, Operation> */
    private function select(Connection $service, array $tools): array
    {
        $selected = [];
        foreach ($tools as $tool) {
            $rule = $service->discovery->select($tool['name']);
            if (null !== $rule && !isset($tool['error'])) {
                $name = $service->prefix.'_'.$tool['name'];
                $selected[$name] = new Operation(
                    $name, $tool['description'], $tool['inputSchema'], $rule, $tool['name'],
                    $tool['method'] ?? null, $tool['path'] ?? null, $tool['mapping'] ?? null,
                );
            }
        }

        return $selected;
    }

    /** Partition shared static credentials and principal-specific catalog versions. */
    private function key(Connection $service, Principal $caller): string
    {
        $identity = $service->discovery->shared ? 'shared' : [$caller->key(), $caller->groups];

        return 'mosaic.catalog.'.hash('sha256', serialize([$service->version(), $identity]));
    }

    /** Use a bounded stale snapshot only for automatic reads under the same identity. */
    private function snapshot(Connection $service, Principal $caller, bool $refresh, bool $dryRun, ?Deadline $deadline = null): array
    {
        $key = $this->key($service, $caller);
        $previous = $this->cache->getItem($key)->get();
        if (($previous['source'] ?? null) !== $service->openApi?->revision) {
            $previous = null;
        }
        $age = $this->clock->now()->getTimestamp() - ($previous['time'] ?? 0);
        $interval = $service->discovery->minutes * 60;
        if (!$refresh && null !== $previous && (0 === $interval || $age < $interval)) {
            return $previous['tools'];
        }

        $lock = $this->locks->createLock($key);
        try {
            if (!$lock->acquire()) {
                throw new ToolFailure('discovery_in_progress', 503, ['retry_after' => 5]);
            }

            return $this->publish($key, $service, $previous, $refresh, $dryRun, $deadline);
        } catch (ToolFailure $error) {
            if ($error->accessDenied) {
                if (!$dryRun) {
                    $this->cache->deleteItem($key);
                }
                throw $error;
            }
            if (!$refresh && null !== $previous && $age < $interval + self::GRACE_SECONDS) {
                return $previous['tools'];
            }
            throw $error;
        } finally {
            if ($lock->isAcquired()) {
                $lock->release();
            }
        }
    }

    /** Check again under the lock in case another request finished before acquisition. */
    private function publish(string $key, Connection $service, ?array $previous, bool $refresh, bool $dryRun, ?Deadline $deadline): array
    {
        $latest = $this->cache->getItem($key);
        $snapshot = $latest->get();
        if (!$refresh && $snapshot && $snapshot['source'] === $service->openApi?->revision
            && $snapshot['time'] !== ($previous['time'] ?? null)) {
            return $snapshot['tools'];
        }

        $tools = ($service->openApi ? $this->openApi : $this->remote)->discover($service, $deadline);
        if (!$dryRun) {
            $interval = $service->discovery->minutes * 60;
            $latest->set([
                'time' => $this->clock->now()->getTimestamp(),
                'source' => $service->openApi?->revision,
                'tools' => $tools,
            ]);
            $this->cache->save($latest->expiresAfter($interval ? $interval + self::GRACE_SECONDS : null));
        }

        return $tools;
    }
}
