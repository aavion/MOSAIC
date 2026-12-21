<?php

declare(strict_types=1);

namespace App\Gateway;

/** A controlled, transport-independent failure. Messages contain only public error codes. */
final class ToolFailure extends \RuntimeException
{
    /** @param array<string, mixed> $details Public diagnostics without arguments or step results. */
    public function __construct(
        string $reason,
        public readonly int $status = 400,
        private readonly array $details = [],
        public readonly bool $accessDenied = false,
    ) {
        parent::__construct($reason);
    }

    /** Only gateway-generated setup instructions may accompany partial results. */
    public function credentialAction(): ?array
    {
        return 'credential_start' === ($this->details['action'] ?? null) ? $this->details : null;
    }

    /** Preserve the same structured error on both transports. */
    public function payload(): array
    {
        return ['error' => $this->getMessage()] + $this->details;
    }
}
