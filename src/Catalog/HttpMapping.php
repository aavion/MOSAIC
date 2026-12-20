<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Gateway\ToolFailure;

/** Bind validated OpenAPI arguments to the locations declared by the imported operation. */
final readonly class HttpMapping
{
    /**
     * @param list<string> $pathParameters
     * @param list<string> $queryParameters
     */
    public function __construct(
        public array $pathParameters,
        public array $queryParameters,
        public bool $hasBody,
    ) {
    }

    /** Replace each placeholder once. A parameter cannot change the path structure. */
    public function path(string $template, \stdClass $arguments): string
    {
        $segments = [];
        foreach ($this->pathParameters as $name) {
            $value = $this->scalar($arguments->$name ?? null);
            if (in_array($value, ['', '.', '..'], true) || 0 !== preg_match('~[/\\\\?#\p{Cc}]|%[0-9a-f]{2}~iu', $value)) {
                throw new ToolFailure('invalid_arguments');
            }
            $segments['{'.$name.'}'] = rawurlencode($value);
        }

        return strtr($template, $segments);
    }

    /** @return array<string, string> Raw query values for Symfony HttpClient to encode. */
    public function query(\stdClass $arguments): array
    {
        $query = [];
        foreach ($this->queryParameters as $name) {
            if (property_exists($arguments, $name)) {
                $query[$name] = $this->scalar($arguments->$name);
            }
        }

        return $query;
    }

    /** Preserve numeric precision and serialize booleans as true or false. */
    private function scalar(mixed $value): string
    {
        if (!is_scalar($value) || (is_float($value) && !is_finite($value))) {
            throw new ToolFailure('invalid_arguments');
        }

        return is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
    }
}
