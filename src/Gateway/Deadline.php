<?php

declare(strict_types=1);

namespace App\Gateway;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

/** Keep one deadline across nested workflows, lazy discovery and upstream calls. */
final readonly class Deadline
{
    private float $end;

    public function __construct(private ClockInterface $clock = new MonotonicClock())
    {
        $this->end = $this->now() + 30;
    }

    /** Never start a request after expiry or extend an upstream's own shorter limit. */
    public function remaining(): float
    {
        $remaining = $this->end - $this->now();
        if ($remaining <= 0) {
            throw new ToolFailure('workflow_timeout', 504);
        }

        return min(10.0, $remaining);
    }

    /** Keep sub-second precision for HttpClient timeouts. */
    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
