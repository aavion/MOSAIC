<?php

declare(strict_types=1);

namespace App\Command;

use App\Access\Decision;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Discovery\Discovery;
use App\Gateway\ToolFailure;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

/** Export a local principal's visible MCP selectors for review in Semaphore. */
#[AsCommand(name: 'mosaic:discover', description: 'Refresh and export visible MCP tools for a local user.')]
final readonly class DiscoverCommand
{
    public function __construct(private ConfigLoader $config, private Discovery $discovery)
    {
    }

    /** Single-service output is a tool file. Multi-service output is keyed by service ID. */
    public function __invoke(
        OutputInterface $output,
        #[Argument('MCP service ID')] ?string $service = null,
        #[Option('Local user ID whose access rules apply')] ?string $user = null,
        #[Option('yaml or json')] string $format = 'yaml',
        #[Option('Show changes since the cached listing')] bool $diff = false,
        #[Option('Do not replace cached listings')] bool $dryRun = false,
    ): int {
        if (null === $user || !in_array($format, ['yaml', 'json'], true)) {
            $output->writeln('Specify --user and a supported format (yaml or json).');

            return Command::INVALID;
        }

        try {
            $data = $this->export($service, $user, $diff, $dryRun);
        } catch (InvalidConfiguration|ToolFailure $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }
        $output->writeln('json' === $format
            ? json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
            : rtrim(Yaml::dump($data, 6, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE)), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    /** A deployment must not silently interpret an unavailable service as an empty catalog. */
    private function export(?string $service, string $user, bool $diff, bool $dryRun): array
    {
        $config = $this->config->load();
        $caller = $config->principal($user);
        $data = [];
        foreach ($config->connections as $target) {
            if ((null !== $service && $service !== $target->id)
                || !$target->discovery?->visible($caller, $target->policy, $config->default)) {
                continue;
            }

            $previous = $diff ? $this->discovery->previous($target, $caller) : [];
            $current = $this->discovery->operations($target, $caller, refresh: true, dryRun: $dryRun);
            $before = $this->selectors($target, $caller, $config->default, $previous);
            $after = $this->selectors($target, $caller, $config->default, $current);
            if (!$diff && !$after) {
                throw new InvalidConfiguration('No visible tools. Refusing to export an empty allowlist.');
            }
            $data[$target->id] = $diff ? [
                'added' => array_keys(array_diff_key($after, $before)),
                'removed' => array_keys(array_diff_key($before, $after)),
            ] : ['tools' => array_values($after)];
        }

        return null === $service ? $data : ($data[$service] ?? throw new InvalidConfiguration('Unknown MCP service.'));
    }

    /** Preserve each matching tool rule so a reviewed export cannot widen its scope. */
    private function selectors(Connection $service, Principal $caller, Decision $default, array $tools): array
    {
        $rows = [];
        foreach ($tools as $tool) {
            $rule = $tool->policy;
            if ($service->policy->decide($caller, $default, $rule)->visible()) {
                $rows[$tool->upstreamName] = array_filter([
                    'name' => $tool->upstreamName,
                    'permit' => $rule->permit,
                    'deny' => $rule->deny,
                    'policy' => $rule->fallback?->value,
                    'state' => $rule->held ? 'hold' : null,
                ], static fn ($value) => null !== $value && [] !== $value);
            }
        }

        return $rows;
    }
}
