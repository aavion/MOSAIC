<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Gateway\ToolFailure;
use Mcp\Schema\Tool;
use Opis\JsonSchema\Validator;

/** Import only supported scalar contracts. Remote schemas never control request headers. */
final class RemoteTools
{
    private readonly \stdClass $contract;
    private readonly Validator $validator;
    private array $tools = [];
    private int $bytes = 0;

    public function __construct()
    {
        $schema = json_decode(file_get_contents(__DIR__.'/../../resources/mosaic.schema.json'), flags: JSON_THROW_ON_ERROR);
        $this->contract = (object) ['$defs' => $schema->{'$defs'}, '$ref' => '#/$defs/input'];
        $this->validator = new Validator();
    }

    /** Refuse an inconsistent snapshot instead of silently weakening constraints. */
    public function add(Tool $tool, #[\SensitiveParameter] ?string $bearer): void
    {
        $name = $tool->name;
        $data = ['name' => $name, 'description' => $tool->description ?? $name, 'inputSchema' => $tool->inputSchema];
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->bytes += strlen($json);
        if ($this->bytes > 8_388_608 || count($this->tools) >= 10000) {
            throw new ToolFailure('discovery_limit', 503);
        }
        if (isset($this->tools[$name]) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}\z/', $name)
            || (null !== $bearer && str_contains($json, $bearer))) {
            throw new ToolFailure('invalid_upstream_catalog', 503);
        }
        $input = json_decode($json, depth: 32, flags: JSON_THROW_ON_ERROR)->inputSchema;
        if (!$this->validator->validate($input, $this->contract)->isValid()) {
            throw new ToolFailure('unsupported_upstream_schema', 503);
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
