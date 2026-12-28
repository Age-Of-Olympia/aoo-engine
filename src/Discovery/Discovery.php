<?php

namespace App\Discovery;

/** One thing a player has found. */
final class Discovery
{
    /** @param array<string, mixed> $notes what its book keeps on it */
    public function __construct(
        public readonly int $foundAt,
        public readonly array $notes,
    ) {
    }

    public function day(): string
    {
        return date('d/m/y', $this->foundAt);
    }
}
