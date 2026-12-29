<?php

namespace App\Action;

/**
 * What a rule tells the player: a sentence with {placeholders} and their
 * values, all plain text. RuleMessageView writes the HTML; read as a string,
 * it gives the sentence alone.
 *
 * @phpstan-type LineOfFire array{from: array{int, int}, to: array{int, int}, blocker: ?array{int, int}, blockers: list<array{int, int}>, characters: list<array{int, int}>, obstacles: list<array{int, int}>, passWall: bool}
 */
final class RuleMessage implements \Stringable, \JsonSerializable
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

    /**
     * The sentence in pieces, for a client that draws it without HTML:
     * plain text, and each styled value with its style, detail and icon.
     *
     * @return list<string|array{text: string, style: string, tooltip: string, icon: string}>
     */
    public function parts(): array
    {
        $parts = [];
        foreach (preg_split('/(\{[^{}]+\})/', $this->sentence, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $value = $this->values[substr($piece, 1, -1)] ?? null;
            if ($value === null || $piece[0] !== '{') {
                $parts[] = $piece;
            } elseif ($value instanceof MessagePart) {
                $parts[] = ['text' => $value->text, 'style' => $value->style->name, 'tooltip' => $value->tooltip, 'icon' => $value->icon];
            } else {
                $parts[] = (string) $value;
            }
        }

        return $parts;
    }

    /**
     * @return array{parts: list<string|array{text: string, style: string, tooltip: string, icon: string}>, alert: bool, reloadsOnClose: bool, lineOfFire: LineOfFire|null}
     */
    public function jsonSerialize(): array
    {
        return ['parts' => $this->parts(), 'alert' => $this->isAlert, 'reloadsOnClose' => $this->reloadsOnClose, 'lineOfFire' => $this->lineOfFire];
    }
}
