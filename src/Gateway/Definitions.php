<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Catalog\Catalog;
use Mcp\Schema\Tool;

/** One set of gateway input contracts for MCP discovery and OpenAPI. */
final class Definitions
{
    /** @return array<string, Tool> */
    public static function all(): array
    {
        $name = ['type' => 'string', 'minLength' => 1, 'maxLength' => 128];

        return [
            'status' => self::tool('status', 'Check gateway health and visible services.'),
            'list' => self::tool('list', 'Browse services or search tools by name and description.', [
                'service' => $name,
                'search' => $name,
                'detail' => ['type' => 'string', 'enum' => ['compact', 'summary', 'full']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'offset' => ['type' => 'integer', 'minimum' => 0],
            ]),
            'help' => self::tool('help', 'Read instructions, a service specification or a qualified tool contract.', [
                'service' => $name, 'tool' => $name,
            ]),
            'call' => self::tool('call', 'Execute one qualified tool after inspecting its contract with help.', [
                'tool' => $name, 'arguments' => ['type' => 'object'],
            ], ['tool', 'arguments']),
            'user' => self::tool('user', 'View your profile and activity. Manage personal credentials by service. Enter secrets only on the HTTPS form.', [
                'action' => ['type' => 'string', 'enum' => ['profile', 'credentials', 'credential_start', 'credential_delete']],
                'service' => $name,
            ]),
        ];
    }

    /** @return list<Tool> Root workflows visible in SDK discovery and default help for this caller. */
    public static function published(Catalog $catalog): array
    {
        $tools = [];
        foreach ($catalog->published() as $entry) {
            $operation = $entry->operation;
            $tools[] = new Tool($operation->name, null, $operation->schema, $operation->description, null);
        }

        return $tools;
    }

    /** Reject extra fields even for operations without inputs. */
    private static function tool(string $name, string $description, array $properties = [], array $required = []): Tool
    {
        $schema = ['type' => 'object', 'additionalProperties' => false];
        if ($properties) {
            $schema['properties'] = $properties;
        }
        if ($required) {
            $schema['required'] = $required;
        }

        return new Tool($name, null, $schema, $description, null);
    }
}
