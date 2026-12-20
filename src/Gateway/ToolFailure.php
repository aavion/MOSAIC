<?php

declare(strict_types=1);

namespace App\Gateway;

/** A controlled, transport-independent failure. Messages contain only public error codes. */
final class ToolFailure extends \RuntimeException
{
    public function __construct(string $reason, public readonly int $status = 400)
    {
        parent::__construct($reason);
    }
}
