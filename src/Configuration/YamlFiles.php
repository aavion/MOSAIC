<?php

declare(strict_types=1);

namespace App\Configuration;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/** Reads a consistent, bounded tree of validated files below the configuration root. */
final readonly class YamlFiles
{
    private const MAX_BYTES = 2_097_152;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config')] private string $directory,
        private CacheInterface $cache,
    ) {
    }

    /** @throws InvalidConfiguration if any dependency cannot be trusted */
    public function read(string $file): \stdClass
    {
        $schema = file_get_contents(__DIR__.'/../../resources/mosaic.schema.json');
        $documents = ['reads' => 0];
        $root = $this->load($file, null, $schema, [], $documents);
        foreach (['users', 'connections', 'help'] as $section) {
            $root->$section = $this->expand($root->$section ?? [], $section, $schema, [], $documents);
        }
        foreach ($root->connections as $index => $connection) {
            $connection = clone $connection;
            $section = 'mcp' === $connection->type ? 'selectors' : 'tools';
            $connection->tools = $this->expand($connection->tools ?? [], $section, $schema, [], $documents);
            $root->connections[$index] = $connection;
        }

        return $root;
    }

    /** Expand lists in declaration order. The active stack detects recursive includes. */
    private function expand(array $entries, string $section, string $schema, array $stack, array &$documents): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if (isset($entry->file)) {
                $part = $this->load($entry->file, $section, $schema, $stack, $documents);
                $included = $this->expand('selectors' === $section ? $part->tools : $part->$section, $section, $schema, [...$stack, $entry->file], $documents);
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

    /** Reuse unchanged files without caching resolved environment values. */
    private function load(string $file, ?string $section, string $schema, array $stack, array &$documents): \stdClass
    {
        if (count($stack) >= 16 || in_array($file, $stack, true) || count($documents) >= 256) {
            throw new InvalidConfiguration("Circular or excessive includes at $file.");
        }
        $path = realpath($this->directory.'/'.$file);
        if (!preg_match('~\A[\w./-]+\.ya?ml\z~', $file) || str_contains($file, '..') || str_starts_with($file, '/')
            || !$path || !str_starts_with($path, realpath($this->directory).'/') || !is_file($path)) {
            throw new InvalidConfiguration("Invalid configuration path: $file.");
        }
        $key = $section.':'.$path;
        if (++$documents['reads'] > 512) {
            throw new InvalidConfiguration('Too many includes.');
        }
        if (!isset($documents[$key])) {
            $yaml = @file_get_contents($path, length: self::MAX_BYTES + 1);
            if (false === $yaml || strlen($yaml) > self::MAX_BYTES) {
                throw new InvalidConfiguration("Cannot read $file within the size limit.");
            }
            $version = hash('sha256', $section."\0".$schema."\0".$yaml);
            $documents[$key] = $this->cache->get('mosaic.yaml.'.$version, function (ItemInterface $item) use ($file, $section, $yaml, $schema) {
                $item->expiresAfter(3600);

                return $this->validate($file, $section, $yaml, $schema);
            });
        }

        return clone $documents[$key];
    }

    /** Validate each file independently so errors point to the source file. */
    private function validate(string $file, ?string $section, string $yaml, string $schema): \stdClass
    {
        try {
            $data = Yaml::parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_ALIAS);
        } catch (ParseException $error) {
            throw new InvalidConfiguration("$file: invalid YAML on line ".$error->getParsedLine().'.');
        }

        $rules = json_decode($schema, flags: JSON_THROW_ON_ERROR);
        if (null !== $section) {
            $list = match ($section) {
                'tools' => $rules->{'$defs'}->connection->properties->tools,
                'selectors' => $rules->{'$defs'}->mcp->properties->tools,
                default => $rules->properties->$section,
            };
            $section = 'selectors' === $section ? 'tools' : $section;
            $rules->properties = (object) [$section => $list];
            $rules->required = [$section];
        }
        $error = (new Validator())->validate($data, $rules)->error();
        if (null !== $error) {
            $details = (new ErrorFormatter())->formatFlat($error);
            throw new InvalidConfiguration("$file /".implode('/', $error->data()->fullPath()).': '.implode(' ', $details));
        }

        return $data;
    }
}
