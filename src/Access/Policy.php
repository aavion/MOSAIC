<?php

declare(strict_types=1);

namespace App\Access;

/** Evaluate both levels together so a child grant cannot bypass a parent restriction. */
final readonly class Policy
{
    /**
     * @param list<string> $permit
     * @param list<string> $deny
     */
    public function __construct(
        public ?Decision $fallback = null,
        public array $permit = [],
        public array $deny = [],
        public bool $held = false,
    ) {
    }

    /** Translate a validated configuration node to one level of rules. */
    public static function fromConfig(\stdClass $node): self
    {
        return new self(
            Decision::tryFrom($node->policy ?? 'inherit'),
            $node->permit ?? [],
            $node->deny ?? [],
            isset($node->state),
        );
    }

    /** A hidden ancestor vetoes disclosure. Explicit group checks precede fallbacks. */
    public function decide(Principal $caller, Decision $default, ?self $tool = null): Decision
    {
        $tool ??= new self();
        if (Decision::Hidden === $this->fallback || Decision::Hidden === $tool->fallback) {
            return Decision::Hidden;
        }

        $result = $tool->fallback ?? $this->fallback ?? $default;
        foreach ([$this, $tool] as $level) {
            if (array_intersect($level->deny, $caller->groups)) {
                return Decision::Deny;
            }
            if ($level->permit) {
                if (!array_intersect($level->permit, $caller->groups)) {
                    return Decision::Deny;
                }
                $result = Decision::Permit;
            }
        }

        return Decision::Permit === $result && ($this->held || $tool->held) ? Decision::Hold : $result;
    }
}
