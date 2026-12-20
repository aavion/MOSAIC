<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Access\Decision;
use App\Catalog\Catalog;

/** Present the same authorized operations to OpenAPI clients and service help. */
final class OpenApi
{
    /** A service document lists direct calls only. Held operations remain informational. */
    public static function document(Catalog $catalog, ?string $service = null): array
    {
        $paths = [];
        if (null === $service) {
            foreach (Definitions::all() as $tool) {
                $paths['/api/'.$tool->name] = self::path($tool->name, $tool->description, $tool->inputSchema);
            }
        }

        $held = [];
        foreach ($catalog->entries($service) as $entry) {
            if (Decision::Permit !== $entry->access) {
                $held[] = $entry->describe();
                continue;
            }
            $tool = $entry->operation;
            $paths['/api/tools/'.$tool->name] = self::path($tool->name, $tool->description, $tool->schema);
        }

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'MOSAIC', 'version' => '0.1'],
            'security' => [['bearer' => []]],
            'components' => ['securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']]],
            'paths' => (object) $paths,
            'x-held-tools' => $held,
            'x-unavailable' => (object) $catalog->failures(),
        ];
    }

    /** All gateway HTTP calls use JSON bodies, including mapped upstream GETs. */
    private static function path(string $name, string $description, array $schema): array
    {
        return ['post' => [
            'operationId' => $name,
            'description' => $description,
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]],
            'responses' => [
                '200' => ['description' => 'Operation result', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                'default' => ['description' => 'Request failed'],
            ],
        ]];
    }
}
