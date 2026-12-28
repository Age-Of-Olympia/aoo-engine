<?php

namespace App\Action;

/**
 * What a rule tells the player: a sentence with {placeholders} and their
 * values, all plain text. RuleMessageView writes the HTML; read as a string,
 * it gives the sentence alone.
 *
 * @phpstan-type LineOfFire array{from: array{int, int}, to: array{int, int}, blocker: ?array{int, int}, blockers: list<array{int, int}>, characters: list<array{int, int}>, obstacles: list<array{int, int}>, passWall: bool}
 */
final class RuleMessage implements \Stringable
{
    /**
     * @param array<string, string|int|float|MessagePart> $values         keyed by placeholder, without the braces
     * @param LineOfFire|null                             $lineOfFire     drawn on the board with the message
     * @param bool                                        $reloadsOnClose the result changed more than the panels show
     * @param bool                                        $isAlwaysShown  read even by a player who hides the action details
     */
    public function __construct(
        public readonly string $sentence,
        public readonly array $values = [],
        public readonly bool $isAlert = false,
        public readonly ?array $lineOfFire = null,
        public readonly bool $reloadsOnClose = false,
        public readonly bool $isAlwaysShown = false,
    ) {
    }

    /**
     * One message out of several, a space between them; the empty ones are
     * left out. Each keeps its own values, even under the same placeholder.
     *
     * @param list<self> $messages
     */
    public static function join(array $messages): self
    {
        $sentences = [];
        $values = [];
        foreach ($messages as $i => $message) {
            if ($message->sentence === '') {
                continue;
            }
            $renamed = [];
            foreach ($message->values as $placeholder => $value) {
                $renamed['{' . $placeholder . '}'] = '{' . $i . '.' . $placeholder . '}';
                $values[$i . '.' . $placeholder] = $value;
            }
            $sentences[] = strtr($message->sentence, $renamed);
        }

        return new self(implode(' ', $sentences), $values);
    }

    /** "Lave : vous avez perdu 30 PV." — the message under the name of where it happened. */
    public function under(string|MessagePart $where): self
    {
        return new self('{lieu} : ' . $this->sentence, ['lieu' => $where] + $this->values);
    }

    public function __toString(): string
    {
        return $this->fill(static fn (string|int|float|MessagePart $value): string => (string) $value);
    }

    /** @param callable(string|int|float|MessagePart): string $write writes the sentence and each value */
    public function fill(callable $write): string
    {
        $replacements = [];
        foreach ($this->values as $placeholder => $value) {
            $replacements['{' . $placeholder . '}'] = $write($value);
        }

        return strtr($write($this->sentence), $replacements);
    }
}
