<?php

declare(strict_types=1);

namespace App\Command;

use App\Access\Decision;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\Entry;
use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Credentials\Resolver;
use App\Discovery\Discovery;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

/** Export a local principal's visible MCP and OpenAPI selectors for review in Semaphore. */
#[AsCommand(name: 'mosaic:discover', description: 'Refresh and export visible MCP and OpenAPI tools for a local user.')]
final readonly class DiscoverCommand
{
    public function __construct(private ConfigLoader $config, private Discovery $discovery, private ?Resolver $resolver = null)
    {
    }

    /** Single-service output is a tool file. Multi-service output is keyed by service ID. */
    public function __invoke(
        OutputInterface $output,
        #[Argument('MCP or OpenAPI service ID')] ?string $service = null,
        #[Option('Local user ID whose access rules apply')] ?string $user = null,
        #[Option('yaml or json')] string $format = 'yaml',
        #[Option('Show changes since the cached listing')] bool $diff = false,
        #[Option('Show visible contracts and reasons for skipped operations')] bool $report = false,
        #[Option('Do not replace cached listings')] bool $dryRun = false,
    ): int {
        if (null === $user || !in_array($format, ['yaml', 'json'], true)) {
            $output->writeln('Specify --user and a supported format (yaml or json).');

            return Command::INVALID;
        }

        if ($diff && $report) {
            $output->writeln('Choose either --diff or --report.');

            return Command::INVALID;
        }

        try {
            $data = $this->export($service, $user, $diff, $report, $dryRun);
        } catch (InvalidConfiguration|ToolFailure|StorageFailure $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }
        $output->writeln('json' === $format
            ? json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
            : rtrim(Yaml::dump($data, 6, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP)), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    /** A deployment must not silently interpret an unavailable service as an empty catalog. */
    private function export(?string $service, string $user, bool $diff, bool $report, bool $dryRun): array
    {
        $config = $this->config->load();
        $caller = $config->principal($user);
        $data = [];
        foreach ($config->connections as $target) {
            if ((null !== $service && $service !== $target->id)
                || !$target->discovery?->visible($caller, $target->policy, $config->default)) {
                continue;
            }

            if ($target->auth && null === $target->openApi?->contents) {
                $target = $this->resolver?->resolve($target, $caller, $config->security)
                    ?? throw new InvalidConfiguration('No credential resolver.');
            }
            $previous = $diff ? $this->discovery->previous($target, $caller) : [];
            $snapshot = $this->discovery->inspect($target, $caller, $config->default, $dryRun);
            $entries = $this->visible($target, $caller, $config->default, $snapshot['tools']);
            if ($report) {
                $data[$target->id] = [
                    'tools' => array_values(array_map(static fn (Entry $entry) => $entry->describe(), $entries)),
                    'unsupported' => $snapshot['unsupported'],
                ];
            } elseif ($diff) {
                $data[$target->id] = $this->changes($this->visible($target, $caller, $config->default, $previous), $entries);
            } else {
                $data[$target->id] = $this->selectors($entries);
            }
        }

        return null === $service ? $data : ($data[$service] ?? throw new InvalidConfiguration('Unknown or unavailable discovery service.'));
    }

    /** @return array<string, Entry> Entries indexed by the original upstream name. */
    private function visible(Connection $service, Principal $caller, Decision $default, array $tools): array
    {
        $entries = [];
        foreach ($tools as $tool) {
            $decision = $service->policy->decide($caller, $default, $tool->policy);
            if ($decision->visible()) {
                $entries[$tool->upstreamName] = new Entry($service, $tool, $decision);
            }
        }

        return $entries;
    }

    /** Compare mappings as well as names, without printing private paths or credentials. */
    private function changes(array $before, array $after): array
    {
        $changed = [];
        foreach (array_intersect_key($after, $before) as $name => $entry) {
            if ($this->canonical($entry->operation) !== $this->canonical($before[$name]->operation)) {
                $changed[] = (string) $name;
            }
        }

        return [
            'added' => array_map('strval', array_keys(array_diff_key($after, $before))),
            'removed' => array_map('strval', array_keys(array_diff_key($before, $after))),
            'changed' => $changed,
        ];
    }

    /** Ignore map key order across cache encodings while preserving lists and scalar types. */
    private function canonical(mixed $value): mixed
    {
        if (is_object($value) || (is_array($value) && !array_is_list($value))) {
            $fields = (array) $value;
            ksort($fields, SORT_STRING);

            return ['map' => array_map($this->canonical(...), $fields)];
        }

        return is_array($value) ? array_map($this->canonical(...), $value) : $value;
    }

    /** Preserve each matching tool rule so a reviewed export cannot widen its scope. */
    private function selectors(array $entries): array
    {
        if (!$entries) {
            throw new InvalidConfiguration('No visible tools. Refusing to export an empty allowlist. Check --report.');
        }
        $rows = [];
        foreach ($entries as $entry) {
            $rule = $entry->operation->policy;
            $rows[] = array_filter([
                'name' => $entry->operation->upstreamName,
                'permit' => $rule->permit,
                'deny' => $rule->deny,
                'policy' => $rule->fallback?->value,
                'state' => $rule->held ? 'hold' : null,
            ], static fn ($value) => null !== $value && [] !== $value);
        }

        return ['tools' => $rows];
    }
}
