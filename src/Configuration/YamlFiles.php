<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Catalog\OpenApiSource;
use App\Discovery\InputContract;
use App\Gateway\ToolFailure;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Reads a consistent, bounded tree of validated files below the configuration root.
 *
 * @phpstan-type Documents array{reads: int, ...<string, \stdClass>}
 */
final readonly class YamlFiles
{
    private const MAX_BYTES = 2_097_152;
    private const CONTEXT_BYTES = 32_768;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config')] private string $directory,
        private CacheInterface $cache,
    ) {
    }

    /** @throws InvalidConfiguration if any dependency cannot be trusted */
    public function read(string $file): \stdClass
    {
        $schema = file_get_contents(__DIR__ . '/../../resources/mosaic.schema.json');
        $documents = ['reads' => 0];
        $root = $this->load($file, null, $schema, [], $documents);
        foreach (['users', 'connections', 'help', 'tools'] as $section) {
            $root->$section = $this->expand($root->$section ?? [], $section, $schema, [], $documents);
        }
        foreach ($root->connections as $index => $connection) {
            $connection = clone $connection;
            $section = match ($connection->type) {
                'http' => 'connection',
                'virtual' => 'virtual',
                default => 'discoverable',
            };
            $tools = $connection->tools ?? [];
            $connection->tools = $this->expand($tools, $section, $schema, [], $documents);
            if ('discoverable' === $section && $tools && !$connection->tools) {
                throw new InvalidConfiguration("Empty tool selection for $connection->id after expanding includes.");
            }
            $root->connections[$index] = $connection;
        }

        return $root;
    }

    /** Capture local specifications in the request snapshot. Remote discovery stays lazy. */
    public function specification(string $location): OpenApiSource
    {
        if (str_starts_with($location, '/')) {
            return new OpenApiSource($location);
        }
        $path = $this->path($location, ['yaml', 'yml', 'json']);
        $contents = @file_get_contents($path, length: OpenApiSource::MAX_BYTES + 1);
        if (false === $contents || strlen($contents) > OpenApiSource::MAX_BYTES) {
            throw new InvalidConfiguration("Cannot read $location within the specification size limit.");
        }

        return new OpenApiSource($location, $contents);
    }

    /** Read operator text on each enabled request. A symlink cannot turn another config file into model input. */
    public function context(string $location): string
    {
        $extensions = ['md', 'txt'];
        $path = $this->path($location, $extensions);
        if (!in_array(pathinfo($path, PATHINFO_EXTENSION), $extensions, true)) {
            throw new InvalidConfiguration('Expected a Markdown or text file for assistant context.');
        }
        $text = @file_get_contents($path, length: self::CONTEXT_BYTES + 1);
        if (false === $text || strlen($text) > self::CONTEXT_BYTES || !preg_match('//u', $text)) {
            throw new InvalidConfiguration('Assistant context must be readable UTF-8 text up to 32 KiB.');
        }

        return $text;
    }

    /**
     * Resolve symlinks before checking that the file is below the configuration root.
     *
     * @param list<string> $extensions
     */
    private function path(string $file, array $extensions = ['yaml', 'yml']): string
    {
        if (
            !preg_match('~\A[\w./-]+\z~', $file) || str_contains($file, '..') || str_starts_with($file, '/')
            || !in_array(pathinfo($file, PATHINFO_EXTENSION), $extensions, true)
        ) {
            throw new InvalidConfiguration("Invalid configuration path: $file.");
        }
        $path = realpath($this->directory . '/' . $file);
        if (!$path || !str_starts_with($path, realpath($this->directory) . '/') || !is_file($path)) {
            throw new InvalidConfiguration("Invalid configuration path: $file.");
        }

        return $path;
    }

    /**
     * Expand lists in declaration order. The active stack detects recursive includes.
     *
     * @param list<\stdClass|string> $entries
     * @param list<string> $stack
     * @param Documents $documents
     * @return list<\stdClass|string>
     */
    private function expand(array $entries, string $section, string $schema, array $stack, array &$documents): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if (isset($entry->file)) {
                $part = $this->load($entry->file, $section, $schema, $stack, $documents);
                $included = $this->expand(
                    $part->tools ?? $part->$section,
                    $section,
                    $schema,
                    [...$stack, $entry->file],
                    $documents
                );
                array_push($result, ...$included);
            } else {
                $result[] = $entry;
            }
            if (count($result) > 10000) {
                throw new InvalidConfiguration("Too many entries in $section.");
            }
        }

        return $result;
    }

    /**
     * Reuse unchanged files without caching resolved environment values.
     *
     * @param list<string> $stack
     * @param Documents $documents
     */
    private function load(string $file, ?string $section, string $schema, array $stack, array &$documents): \stdClass
    {
        if (count($stack) >= 16 || in_array($file, $stack, true) || count($documents) >= 256) {
            throw new InvalidConfiguration("Circular or excessive includes at $file.");
        }
        $path = $this->path($file);
        $key = $section . ':' . $path;
        if (++$documents['reads'] > 512) {
            throw new InvalidConfiguration('Too many includes.');
        }
        if (!isset($documents[$key])) {
            $yaml = @file_get_contents($path, length: self::MAX_BYTES + 1);
            if (false === $yaml || strlen($yaml) > self::MAX_BYTES) {
                throw new InvalidConfiguration("Cannot read $file within the size limit.");
            }
            $version = hash('sha256', $section . "\0" . $schema . "\0" . $yaml);
            $document = $this->cache->get(
                'mosaic.yaml.' . $version,
                function (ItemInterface $item) use ($file, $section, $yaml, $schema) {
                    $item->expiresAfter(3600);

                    $data = $this->validate($file, $section, $yaml, $schema);
                    $this->checkInputs($file, $data);

                    return $data;
                }
            );
            $documents += [$key => $document];
        }

        return clone $documents[$key];
    }

    /** Check declared tools once per file revision, before merging included lists. */
    private function checkInputs(string $file, \stdClass $data): void
    {
        $contract = null;
        foreach ([$data, ...($data->connections ?? [])] as $node) {
            foreach ($node->tools ?? [] as $tool) {
                if (!isset($tool->inputSchema)) {
                    continue;
                }
                $contract ??= new InputContract();
                try {
                    $contract->validate((array) $tool->inputSchema);
                } catch (ToolFailure) {
                    throw new InvalidConfiguration("$file: invalid inputSchema for $tool->name.");
                }
            }
        }
    }

    /** Validate each file independently so errors point to the source file. */
    private function validate(string $file, ?string $section, string $yaml, string $schema): \stdClass
    {
        try {
            $data = Yaml::parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_ALIAS);
        } catch (ParseException $error) {
            throw new InvalidConfiguration("$file: invalid YAML on line " . $error->getParsedLine() . '.');
        }
        // YAML accepts non-finite numbers that JSON Schema and workflow arguments cannot represent.
        if (false === json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) {
            throw new InvalidConfiguration("$file: expected JSON-compatible YAML values.");
        }

        $rules = json_decode($schema, flags: JSON_THROW_ON_ERROR);
        if (null !== $section) {
            if (isset($rules->properties->$section)) {
                $list = $rules->properties->$section;
            } else {
                $list = $rules->{'$defs'}->$section->properties->tools;
                $section = 'tools';
            }
            $rules->properties = (object) [$section => $list];
            $rules->required = [$section];
        }
        $error = (new Validator())->validate($data, $rules)->error();
        if (null !== $error) {
            $details = (new ErrorFormatter())->formatFlat($error);
            throw new InvalidConfiguration(
                "$file /" . implode('/', $error->data()->fullPath()) . ': ' . implode(' ', $details)
            );
        }

        return $data;
    }
}
