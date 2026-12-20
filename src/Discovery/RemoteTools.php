<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Credentials\CredentialPlan;
use App\Gateway\ToolFailure;
use Mcp\Schema\Tool;

/** Collect validated listings. Only stable names and safe codes survive an unsupported contract. */
final class RemoteTools
{
    private array $tools = [];
    private int $bytes = 0;

    public function __construct(private readonly InputContract $contract = new InputContract())
    {
    }

    /** Keep MCP execution metadata separate from the gateway's HTTP mappings. */
    public function add(Tool $tool, #[\SensitiveParameter] array|string|null $secrets): void
    {
        $this->record($tool->name, [
            'description' => $tool->description ?? $tool->name,
            'inputSchema' => $tool->inputSchema,
        ], $secrets);
    }

    /** Reject ambiguous names, credential echoes and oversized snapshots as a whole. */
    public function record(string $name, array $definition, #[\SensitiveParameter] array|string|null $secrets): void
    {
        $data = ['name' => $name] + $definition;
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->bytes += strlen($json);
        if ($this->bytes > 8_388_608 || count($this->tools) >= 10000) {
            throw new ToolFailure('discovery_limit', 503);
        }
        if (isset($this->tools[$name]) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}\z/', $name)
            || CredentialPlan::echoed($json, (array) $secrets)) {
            throw new ToolFailure('invalid_upstream_catalog', 503);
        }
        if (!isset($data['error'])) {
            try {
                $this->contract->validate($data['inputSchema']);
            } catch (ToolFailure $error) {
                $data = ['name' => $name, 'error' => $error->getMessage()];
            }
        }
        $this->tools[$name] = $data;
    }

    /** Stable output keeps exports independent of upstream page order. */
    public function sorted(): array
    {
        ksort($this->tools, SORT_STRING);

        return $this->tools;
    }
}
