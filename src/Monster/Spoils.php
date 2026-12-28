<?php

namespace App\Monster;

/** What a monster dropped, and where. */
final class Spoils
{
    /** @param list<string> $stacks "Croc x2", as the loot service names them */
    public function __construct(
        private readonly string $monster,
        private readonly array $stacks,
        private readonly int $x,
        private readonly int $y,
    ) {
    }

    public function sentence(): string
    {
        return "{$this->monster} laisse tomber : " . implode(', ', $this->stacks) . " (en {$this->x},{$this->y}).";
    }

    /** @return list<string> labels, without the counts */
    public function items(): array
    {
        return array_map(static fn (string $stack): string => (string) preg_replace('/ x\d+$/', '', $stack), $this->stacks);
    }
}
