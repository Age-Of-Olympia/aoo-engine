<?php

namespace App\Action;

/**
 * What a rule tells the player: a sentence with {placeholders} and their
 * values, all plain text. RuleMessageView writes the HTML; read as a string,
 * it gives the sentence alone.
 */
final class RuleMessage implements \Stringable
{
    /** @param array<string, string|int|float|MessagePart> $values keyed by placeholder, without the braces */
    public function __construct(
        public readonly string $sentence,
        public readonly array $values = [],
        public readonly bool $isAlert = false,
    ) {
    }

    public function __toString(): string
    {
        return $this->fill(static fn (string|int|float|MessagePart $value): string => (string) $value);
    }

    /** @param callable(string|int|float|MessagePart): string $write */
    public function fill(callable $write): string
    {
        $replacements = [];
        foreach ($this->values as $placeholder => $value) {
            $replacements['{' . $placeholder . '}'] = $write($value);
        }

        return strtr($this->sentence, $replacements);
    }
}
