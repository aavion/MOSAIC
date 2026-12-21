<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Catalog\HttpMapping;
use App\Gateway\ToolFailure;

/** Convert one OpenAPI operation into the public argument contract and private HTTP mapping. */
final readonly class OperationBuilder
{
    private const SCALARS = ['string', 'number', 'integer', 'boolean'];

    public function __construct(private References $references, private bool $requiresResponses)
    {
    }

    /**
     * @return array{
     *     description: string, method: string, path: string, mapping: HttpMapping, inputSchema: array<string, mixed>
     * }
     */
    public function build(string $method, string $path, \stdClass $item, \stdClass $operation): array
    {
        if (!in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
            throw new ToolFailure('unsupported_method', 503);
        }
        $description = $operation->summary ?? $operation->description ?? strtoupper($method) . ' ' . $path;
        $checkResponses = $this->requiresResponses || property_exists($operation, 'responses');
        if (!is_string($description) || ($checkResponses && !($operation->responses ?? null) instanceof \stdClass)) {
            throw new ToolFailure('invalid_operation', 503);
        }

        [$properties, $required, $locations] = $this->parameters($item, $operation);
        $this->checkPath($path, $locations['path']);
        $body = property_exists($operation, 'requestBody');
        if ($body) {
            if ('get' === $method || isset($properties['body'])) {
                throw new ToolFailure('ambiguous_request_body', 503);
            }
            $properties['body'] = $this->body($operation->requestBody, $required);
        }
        $schema = ['type' => 'object', 'properties' => (object) $properties, 'additionalProperties' => false];
        if ($required) {
            $schema['required'] = $required;
        }

        return [
            'description' => $description, 'method' => strtoupper($method), 'path' => $path,
            'mapping' => new HttpMapping($locations['path'], $locations['query'], $body, $locations['arrays']),
            'inputSchema' => $schema,
        ];
    }

    /**
     * Operation parameters override the same name and location inherited from the path.
     *
     * @return array{
     *     array<string, \stdClass>, list<string>,
     *     array{path: list<string>, query: list<string>, arrays: array<string, bool>}
     * }
     */
    private function parameters(\stdClass $item, \stdClass $operation): array
    {
        $properties = $required = [];
        $locations = ['path' => [], 'query' => [], 'arrays' => []];
        $parameters = $this->index($operation) + $this->index($item);
        foreach ($parameters as $parameter) {
            $name = $parameter->name;
            $in = $parameter->in;
            if (isset($properties[$name]) || !$this->supported($parameter)) {
                throw new ToolFailure('unsupported_parameter', 503);
            }
            $schema = $this->references->schema($parameter->schema ?? null);
            if (!in_array($schema->type ?? null, self::SCALARS, true)) {
                $locations['arrays'][$name] = $this->queryArray($parameter, $schema);
            }
            if (!isset($schema->description) && is_string($parameter->description ?? null)) {
                $schema->description = $parameter->description;
            }
            $properties[$name] = $schema;
            $locations[$in][] = $name;
            if ($parameter->required ?? false) {
                $required[] = $name;
            }
        }

        return [$properties, $required, $locations];
    }

    /** Return the form explode flag. Empty query arrays have no unambiguous representation. */
    private function queryArray(\stdClass $parameter, \stdClass $schema): bool
    {
        if (
            'query' !== $parameter->in || 'array' !== ($schema->type ?? null)
            || !in_array($schema->items->type ?? null, self::SCALARS, true)
        ) {
            throw new ToolFailure('unsupported_parameter_type', 503);
        }
        if (!property_exists($schema, 'minItems') || in_array($schema->minItems, [0, 0.0], true)) {
            $schema->minItems = 1;
        }

        return $parameter->explode ?? true;
    }

    /**
     * Disallow duplicates in a single declaration before merging the two scopes.
     *
     * @return array<string, \stdClass> Parameters keyed by location and name.
     */
    private function index(\stdClass $node): array
    {
        if (!property_exists($node, 'parameters')) {
            return [];
        }
        if (!is_array($node->parameters) || count($node->parameters) > 256) {
            throw new ToolFailure('invalid_parameters', 503);
        }
        $result = [];
        foreach ($node->parameters as $raw) {
            $param = $this->references->resolve($raw, 'parameters');
            if (
                !is_string($param->name ?? null) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}\z/', $param->name)
                || !in_array($param->in ?? null, ['path', 'query'], true)
            ) {
                throw new ToolFailure('unsupported_parameter', 503);
            }
            $key = $param->in . ':' . $param->name;
            if (isset($result[$key])) {
                throw new ToolFailure('duplicate_parameter', 503);
            }
            $result[$key] = $param;
        }

        return $result;
    }

    /** Headers, cookies and nonstandard serialization are never derived from client arguments. */
    private function supported(\stdClass $parameter): bool
    {
        $path = 'path' === $parameter->in;
        $style = $path ? 'simple' : 'form';

        return (!$path || true === ($parameter->required ?? false))
            && (!property_exists($parameter, 'required') || is_bool($parameter->required))
            && (!property_exists($parameter, 'explode') || is_bool($parameter->explode))
            && (!property_exists($parameter, 'style') || $parameter->style === $style)
            && !property_exists($parameter, 'content')
            && (!property_exists($parameter, 'allowReserved') || false === $parameter->allowReserved);
    }

    /**
     * Allow literal segments or one complete path placeholder per segment.
     *
     * @param list<string> $parameters
     */
    private function checkPath(string $path, array $parameters): void
    {
        if (strlen($path) > 2048 || !str_starts_with($path, '/') || str_contains($path, '//')) {
            throw new ToolFailure('unsupported_path', 503);
        }
        $names = [];
        if ('/' !== $path) {
            foreach (explode('/', trim($path, '/')) as $part) {
                if (preg_match('/\A\{([a-zA-Z0-9_.-]+)\}\z/', $part, $match)) {
                    $names[] = $match[1];
                } elseif (!preg_match('/\A[a-zA-Z0-9_~-][a-zA-Z0-9._~-]*\z/', $part)) {
                    throw new ToolFailure('unsupported_path', 503);
                }
            }
        }
        if (array_diff($names, $parameters) || array_diff($parameters, $names)) {
            throw new ToolFailure('unbound_path_parameter', 503);
        }
    }

    /**
     * JSON payloads stay under body so callers cannot confuse them with query fields.
     *
     * @param list<string> $required
     */
    private function body(mixed $node, array &$required): \stdClass
    {
        $body = $this->references->resolve($node, 'requestBodies');
        $json = $body->content->{'application/json'} ?? null;
        if (
            !$json instanceof \stdClass || !isset($json->schema)
            || (property_exists($body, 'required') && !is_bool($body->required))
        ) {
            throw new ToolFailure('unsupported_request_body', 503);
        }
        if ($body->required ?? false) {
            $required[] = 'body';
        }

        return $this->references->schema($json->schema);
    }
}
