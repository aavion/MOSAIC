<?php

declare(strict_types=1);

namespace App\Access;

/** Only permit authorizes execution. Hold allows inspection. */
enum Decision: string
{
    case Permit = 'permit';
    case Hold = 'hold';
    case Deny = 'deny';
    case Hidden = 'hidden';

    /** Whether the caller can inspect this entry directly. */
    public function visible(): bool
    {
        return self::Permit === $this || self::Hold === $this;
    }
}
