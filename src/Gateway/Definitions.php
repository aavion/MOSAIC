<?php

declare(strict_types=1);

namespace App\Gateway;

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
            'user' => self::tool('user', 'View your local profile and recent gateway activity.'),
        ];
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
