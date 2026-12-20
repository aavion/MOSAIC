<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Configuration\InvalidConfiguration;
use App\Gateway\ToolFailure;

/** Selection rules are applied after loading the raw catalog, including cache hits. */
final readonly class DiscoveryOptions
{
    /** @param array<string, Policy> $selectors Exact names or simple glob patterns. */
    public function __construct(public int $minutes, public bool $shared, private array $selectors)
    {
    }

    /** Reject repeated selectors before any network request. */
    public static function fromConfig(\stdClass $node): self
    {
        $selectors = [];
        foreach ($node->tools as $tool) {
            $pattern = $tool->name ?? $tool->match;
            if (isset($selectors[$pattern])) {
                throw new InvalidConfiguration("Duplicate selector for $node->id.");
            }
            $selectors[$pattern] = Policy::fromConfig($tool);
        }

        return new self($node->discovery->interval ?? 60, 'shared' === ($node->discovery->scope ?? 'personal'), $selectors);
    }

    /** Skip the remote request if no selector can disclose any operation. */
    public function visible(Principal $caller, Policy $service, Decision $default): bool
    {
        foreach ($this->selectors ?: [new Policy()] as $rule) {
            if ($service->decide($caller, $default, $rule)->visible()) {
                return true;
            }
        }

        return false;
    }

    /** Without a visible catalog, only explicit, unambiguous declarations establish a known name. */
    public function declared(string $name): ?Policy
    {
        if (!isset($this->selectors[$name])) {
            return null;
        }
        try {
            return $this->select($name);
        } catch (ToolFailure) {
            return null;
        }
    }

    /** Never resolve overlapping patterns by choosing the more permissive one. */
    public function select(string $name): ?Policy
    {
        if (!$this->selectors) {
            return new Policy();
        }

        $selected = null;
        foreach ($this->selectors as $pattern => $rule) {
            if (!fnmatch((string) $pattern, $name)) {
                continue;
            }
            if (null !== $selected) {
                throw new ToolFailure('ambiguous_tool_selection', 503);
            }
            $selected = $rule;
        }

        return $selected;
    }
}
