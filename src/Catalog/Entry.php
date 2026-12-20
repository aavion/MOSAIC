<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Access\Decision;

/** One operation and its caller-specific decision for this request. */
final readonly class Entry
{
    public function __construct(public Connection $service, public Operation $operation, public Decision $access)
    {
    }

    /** Project only public metadata and leave the execution target private. */
    public function describe(string $detail = 'full'): array
    {
        $tool = $this->operation;
        $data = [
            'service' => $this->service->id,
            'name' => $tool->name,
            'description' => $tool->description,
            'access' => $this->access->value,
        ];
        if (Decision::Hold === $this->access) {
            $data['reason'] = 'Awaiting approval.';
        }
        if ('summary' === $detail) {
            $data['required'] = $tool->schema['required'] ?? [];
            $data['parameters'] = array_keys((array) ($tool->schema['properties'] ?? []));
        } elseif ('full' === $detail) {
            $data['inputSchema'] = $tool->schema;
        }

        return $data;
    }
}
