<?php

namespace App\Service\Map\Step;

/** What a step asks before it goes on. The answer comes back in the StepRequest field named by `field`. */
final readonly class StepQuestion
{
    public const DIG = 'digConfirmed';
    public const JUMP = 'jumpConfirmed';
    public const ELEVATE = 'elevateChoice';

    /**
     * @param list<array{value: int, label: string, className: string}> $choices empty for a yes/no question
     */
    public function __construct(
        public string $field,
        public string $text,
        public array $choices = [],
    ) {
    }
}
