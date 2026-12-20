<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Access\Decision;
use App\Catalog\Catalog;
use App\Catalog\Entry;
use App\Discovery\McpUpstream;
use App\Workflow\Runner;
use Opis\JsonSchema\CompliantValidator;

/** The shared execution boundary for gateway operations and qualified calls. */
final readonly class Gateway
{
    public function __construct(private HttpExecutor $http, private Activity $activity, private McpUpstream $mcp)
    {
    }

    /** @throws ToolFailure for unavailable operations or invalid arguments */
    public function run(Catalog $catalog, string $name, array $args): array
    {
        return $this->dispatch($catalog, $name, $args, null);
    }

    /** Route nested calls through the same authorization, validation and audit boundaries. */
    private function dispatch(Catalog $catalog, string $name, array $args, ?Runner $runner): array
    {
        $definition = Definitions::all()[$name] ?? throw new ToolFailure('unknown_tool', 404);
        $start = hrtime(true);
        $attempt = null;
        $outcome = 'failure';
        try {
            $this->validate((object) $args, $definition->inputSchema);
            if ('call' === $name) {
                $attempt = $this->authorize($catalog, $args['tool'], $args['arguments'], $runner?->deadline);
            }
            $result = match ($name) {
                'list' => $catalog->page($args),
                'help' => $this->help($catalog, $args),
                'call' => $this->execute($catalog, $attempt, $args['arguments'], $runner),
                'status', 'user' => $this->profile($catalog, 'user' === $name),
            };
            $outcome = 'success';

            return $result;
        } catch (ToolFailure $error) {
            $outcome = $error->getMessage();
            throw $error;
        } finally {
            $this->activity->record($catalog->caller, $name, $outcome, $start, $attempt);
        }
    }

    /** Allocate workflow state only for a composed call, shared by its descendants. */
    private function execute(Catalog $catalog, Entry $entry, \stdClass $input, ?Runner $runner): array
    {
        if ($workflow = $entry->operation->workflow) {
            $runner ??= new Runner();

            return $runner->run($workflow, $input, fn (string $target, \stdClass $arguments) =>
                $this->dispatch($catalog, 'call', ['tool' => $target, 'arguments' => $arguments], $runner)
            );
        }

        return null === $entry->operation->method
            ? $this->mcp->execute($entry, $input, $runner?->deadline)
            : $this->http->execute($entry, $input, $runner?->deadline);
    }

    /** Authorize at invocation time even when a client retained an older contract. */
    private function authorize(Catalog $catalog, string $name, \stdClass $arguments, ?Deadline $deadline): Entry
    {
        $entry = $catalog->lookup($name, $deadline);
        if (Decision::Permit !== $entry->access) {
            throw new ToolFailure('tool_on_hold', 403);
        }
        $this->validate($arguments, $entry->operation->schema);

        return $entry;
    }

    /** Preserve object and array distinctions in dynamically selected JSON schemas. */
    private function validate(\stdClass $input, array $schema): void
    {
        $contract = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        if (!(new CompliantValidator())->validate($input, $contract)->isValid()) {
            throw new ToolFailure('invalid_arguments');
        }
    }

    /** Resolve explicit selectors without guessing between tool and service names. */
    private function help(Catalog $catalog, array $args): array
    {
        if (isset($args['service'], $args['tool'])) {
            throw new ToolFailure('ambiguous_help_target');
        }
        if (isset($args['service'])) {
            return OpenApi::document($catalog, $args['service']);
        }
        if (isset($args['tool'])) {
            return $catalog->lookup($args['tool'])->describe();
        }

        return [
            'tools' => [...array_values(Definitions::all()), ...Definitions::published($catalog)],
            'instructions' => $catalog->instructions,
        ];
    }

    /** Read only the current identity and local activity, without probing upstream targets. */
    private function profile(Catalog $catalog, bool $includeActivity): array
    {
        $caller = $catalog->caller;
        $activity = $this->activity->recent($caller);
        $profile = [
            'id' => $caller->id,
            'username' => $caller->username,
            'groups' => $caller->groups,
            'last_seen' => $activity[0]['time'] ?? null,
        ];

        if ($includeActivity) {
            return $profile + ['activity' => $activity];
        }
        $services = [];
        foreach ($catalog->services as $item) {
            $connection = $catalog->service($item['id']);
            $services[] = $item + [
                'credentials_configured' => null !== $connection->bearer,
                'last_call' => $this->activity->lastCall($caller, $connection->version()),
            ];
        }

        return $profile + ['status' => 'ok', 'services' => $services];
    }
}
