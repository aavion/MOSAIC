<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Access\Decision;
use App\Catalog\Catalog;
use App\Version;

/** Present the same authorized operations to OpenAPI clients and service help. */
final class OpenApi
{
    /** A service document lists direct calls only. Held operations remain informational. */
    public static function document(Catalog $catalog, ?string $service = null): array
    {
        $paths = [];
        if (null === $service) {
            foreach (Definitions::all($catalog) as $tool) {
                $paths['/api/'.$tool->name] = self::path($tool->name, $tool->description, $tool->inputSchema, output: $tool->outputSchema);
            }
        }

        $held = [];
        foreach ($catalog->entries($service) as $entry) {
            if (Decision::Permit !== $entry->access) {
                $held[] = $entry->describe();
                continue;
            }
            $tool = $entry->operation;
            $paths['/api/tools/'.$tool->name] = self::path($tool->name, $tool->description, $tool->schema, null !== $tool->workflow);
        }

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'MOSAIC', 'version' => Version::current()],
            'security' => [['bearer' => []]],
            'components' => ['securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']]],
            'paths' => (object) $paths,
            'x-held-tools' => $held,
            'x-unavailable' => (object) $catalog->failures(),
        ];
    }

    /** All gateway HTTP calls use JSON bodies, including mapped upstream GETs. */
    private static function path(string $name, string $description, array $schema, bool $workflow = false, ?array $output = null): array
    {
        $success = $output ?? ['type' => 'object'];
        if ($workflow) {
            $success['properties'] = ['result' => new \stdClass()] + self::progress();
            $success['required'] = ['result', 'completed', 'skipped'];
        }
        $responses = [
            '200' => ['description' => 'Operation result', 'content' => ['application/json' => ['schema' => $success]]],
            'default' => ['description' => 'Request failed'],
        ];
        if ($workflow || 'call' === $name) {
            $responses['424'] = self::workflowFailure();
        }

        return ['post' => [
            'operationId' => $name,
            'description' => $description,
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]],
            'responses' => $responses,
        ]];
    }

    /** Progress exposes local step IDs only. */
    private static function progress(): array
    {
        $ids = ['type' => 'array', 'items' => ['type' => 'string']];

        return ['completed' => $ids, 'skipped' => $ids];
    }

    /** Warn HTTP clients that repeating a failed workflow may duplicate writes. */
    private static function workflowFailure(): array
    {
        $properties = self::progress() + [
            'error' => ['type' => 'string', 'enum' => ['workflow_failed']],
            'cause' => ['type' => 'string'],
            'failed_step' => ['type' => 'string', 'nullable' => true],
            'retryable' => ['type' => 'boolean', 'enum' => [false]],
            'nested' => ['type' => 'object'],
        ];

        return [
            'description' => 'Workflow stopped. Check prior effects before retrying.',
            'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => $properties]]],
        ];
    }
}
