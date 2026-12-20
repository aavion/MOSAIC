<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Catalog\Operation;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Resolves secrets after file validation and rejects ambiguous identities and routes. */
final readonly class ConfigLoader
{
    public function __construct(
        private YamlFiles $files,
        #[Autowire('%env(MOSAIC_CONFIG)%')] private string $file,
    ) {
    }

    /** @throws InvalidConfiguration if any identifier or environment reference is invalid */
    public function load(): GatewayConfig
    {
        $root = $this->files->read($this->file);
        $connections = $prefixes = [];
        foreach ($this->services($root) as $node) {
            if (isset($connections[$node->id]) || isset($prefixes[$node->prefix])) {
                throw new InvalidConfiguration("Duplicate connection ID or prefix at $node->id.");
            }
            $connection = $this->connection($node);
            $connections[$node->id] = $connection;
            $prefixes[$node->prefix] = $connection;
        }

        WorkflowCompiler::checkGraph($prefixes);

        return new GatewayConfig(
            $this->accounts($root->users),
            $connections,
            Decision::from($root->settings->policy ?? 'deny'),
            $root->help,
        );
    }

    /** @return array<string, Principal> */
    private function accounts(array $nodes): array
    {
        $accounts = $ids = [];
        foreach ($nodes as $node) {
            $hash = $this->environment($node->token_hash);
            if (!preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
                throw new InvalidConfiguration("Invalid token_hash for user $node->id.");
            }
            if (isset($accounts[$hash]) || isset($ids[$node->id])) {
                throw new InvalidConfiguration("Duplicate user ID or key at $node->id.");
            }
            $ids[$node->id] = true;
            $accounts[$hash] = new Principal($node->id, $node->username, $node->groups ?? []);
        }

        return $accounts;
    }

    /** Group published tools before checking IDs and prefixes against configured connections. */
    private function services(\stdClass $root): iterable
    {
        yield from $root->connections;
        $published = [];
        foreach ($root->tools as $tool) {
            $published[$tool->prefix][] = $tool;
        }
        foreach ($published as $prefix => $tools) {
            yield (object) [
                'id' => 'root-'.$prefix,
                'name' => "Published tools ($prefix)",
                'prefix' => (string) $prefix,
                'type' => 'virtual',
                'published' => true,
                'tools' => $tools,
            ];
        }
    }

    /** Only static, operator-supplied HTTPS origins can receive credentials. */
    private function connection(\stdClass $node): Connection
    {
        if ('virtual' === $node->type) {
            return new Connection(
                $node->id, $node->name, $node->prefix, null, Policy::fromConfig($node),
                $this->declaredTools($node), null, published: $node->published ?? false,
            );
        }
        if (!filter_var($node->server, FILTER_VALIDATE_URL)) {
            throw new InvalidConfiguration("Invalid server for $node->id.");
        }
        $token = isset($node->auth) ? $this->environment($node->auth->credentials) : null;
        $discovery = 'http' === $node->type ? null : DiscoveryOptions::fromConfig($node);

        return new Connection(
            $node->id, $node->name, $node->prefix, $node->server, Policy::fromConfig($node),
            $discovery ? [] : $this->declaredTools($node), $token, $discovery,
            'openapi' === $node->type ? $this->files->specification($node->specs ?? '/openapi.json') : null,
        );
    }

    /** @return array<string, Operation> */
    private function declaredTools(\stdClass $node): array
    {
        $tools = [];
        foreach ($node->tools as $tool) {
            $name = $node->prefix.'_'.$tool->name;
            if (isset($tools[$name])) {
                throw new InvalidConfiguration("Duplicate tool $name.");
            }
            $schema = $tool->inputSchema ?? (object) ['type' => 'object', 'additionalProperties' => false];
            $tools[$name] = new Operation(
                $name, $tool->description, (array) $schema, Policy::fromConfig($tool),
                $tool->name, $tool->method ?? null, $tool->path ?? null,
                workflow: isset($tool->steps) ? WorkflowCompiler::compile($tool) : null,
            );
        }

        return $tools;
    }

    /** Resolve only a whole, schema-checked %env(NAME)% reference. */
    private function environment(string $reference): string
    {
        $name = substr($reference, 5, -2);
        if (str_starts_with($name, 'HTTP_')) {
            throw new InvalidConfiguration('HTTP request headers cannot supply environment references.');
        }
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if (!is_string($value) || !preg_match('#\A[A-Za-z0-9._~+/-]+=*\z#', $value)) {
            throw new InvalidConfiguration("Missing or invalid environment variable $name.");
        }

        return $value;
    }
}
