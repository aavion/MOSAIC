<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Access\Policy;
use App\Gateway\ToolFailure;

/** Operator-owned target. Only explicitly selected fields may reach clients. */
final readonly class Connection
{
    /** @param array<string, Operation> $tools Indexed by qualified name. */
    public function __construct(
        public string $id,
        public string $name,
        public string $prefix,
        public ?string $server,
        public Policy $policy,
        public array $tools,
        #[\SensitiveParameter] public ?string $bearer,
        public ?DiscoveryOptions $discovery = null,
        public ?OpenApiSource $openApi = null,
        public bool $published = false,
    ) {
    }

    /** Separate catalog and availability data across target or credential changes. */
    public function version(): string
    {
        return hash('sha256', serialize([$this->id, $this->server, $this->bearer, $this->openApi?->location]));
    }

    /** Reject clear-text credential echoes after decoding JSON escapes. */
    public function response(mixed $result): array
    {
        if (null !== $this->bearer && str_contains(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $this->bearer)) {
            throw new ToolFailure('unsafe_response', 502);
        }

        return ['result' => $result];
    }
}
