<?php

declare(strict_types=1);

namespace App\Access;

/** Local identity without a bearer token or verifier. */
final readonly class Principal
{
    /** @param list<string> $groups */
    public function __construct(public string $id, public string $username, public array $groups)
    {
    }

    /** Separate activity keys from display names and future external identities. */
    public function key(): string
    {
        return hash('sha256', 'local:'.$this->id);
    }
}
