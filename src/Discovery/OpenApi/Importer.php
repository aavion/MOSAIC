<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Catalog\OpenApiSource;
use App\Discovery\RemoteTools;
use App\Gateway\ToolFailure;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Read the supported operation subset from a bounded OpenAPI 3.0 or 3.1 document.
 *
 * @phpstan-import-type Listing from RemoteTools
 */
final class Importer
{
    private const METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];

    /**
     * Never follow document servers or external references.
     *
     * @param list<string>|string|null $secrets
     * @return Listing
     */
    public function parse(string $contents, #[\SensitiveParameter] array|string|null $secrets = null): array
    {
        if (strlen($contents) > OpenApiSource::MAX_BYTES) {
            throw new ToolFailure('specification_too_large', 503);
        }
        try {
            $document = $this->decode($contents);
            $builder = new OperationBuilder(new References($document), str_starts_with($document->openapi, '3.0.'));
            $tools = new RemoteTools();
            foreach ($document->paths as $path => $item) {
                if (str_starts_with($path, 'x-')) {
                    continue;
                }
                if (!$item instanceof \stdClass || property_exists($item, '$ref')) {
                    throw new ToolFailure('unsupported_path_item', 503);
                }
                foreach (self::METHODS as $method) {
                    if (property_exists($item, $method)) {
                        $this->append($tools, $builder, $item, $method, $path, $secrets);
                    }
                }
            }

            return $tools->sorted();
        } catch (ParseException | \JsonException) {
            throw new ToolFailure('invalid_openapi', 503);
        }
    }

    /** Preserve object/list distinctions. YAML aliases and custom values are forbidden. */
    private function decode(string $contents): \stdClass
    {
        $contents = trim($contents);
        $document = str_starts_with($contents, '{')
            ? json_decode($contents, depth: 64, flags: JSON_THROW_ON_ERROR)
            : Yaml::parse(
                $contents,
                Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_ALIAS | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE,
                64
            );
        if (
            !$document instanceof \stdClass || !is_string($document->openapi ?? null)
            || !preg_match('/\A3\.[01]\.[0-9]+\z/', $document->openapi)
            || !is_string($document->info->title ?? null) || !is_string($document->info->version ?? null)
            || !($document->paths ?? null) instanceof \stdClass || property_exists($document, 'jsonSchemaDialect')
        ) {
            throw new ToolFailure('invalid_openapi', 503);
        }

        return $document;
    }

    /**
     * A missing operationId receives a deterministic name. Ambiguous names fail the listing.
     *
     * @param list<string>|string|null $secrets
     */
    private function append(
        RemoteTools $tools,
        OperationBuilder $builder,
        \stdClass $item,
        string $method,
        string $path,
        #[\SensitiveParameter] array|string|null $secrets,
    ): void {
        $operation = $item->$method;
        if (!$operation instanceof \stdClass) {
            throw new ToolFailure('invalid_operation', 503);
        }
        $name = property_exists($operation, 'operationId')
            ? $operation->operationId
            : trim($method . preg_replace('/[^a-zA-Z0-9]+/', '_', $path), '_');
        if (!is_string($name)) {
            throw new ToolFailure('invalid_operation_id', 503);
        }
        try {
            $definition = $builder->build($method, $path, $item, $operation);
        } catch (ToolFailure $error) {
            if ('discovery_limit' === $error->getMessage()) {
                throw $error;
            }
            $definition = ['error' => $error->getMessage()];
        }
        $tools->record($name, $definition, $secrets);
    }
}
