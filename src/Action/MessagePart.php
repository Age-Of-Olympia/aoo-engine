<?php

namespace App\Action;

/** A value inside a RuleMessage, with the detail shown when hovering it. */
final class MessagePart implements \Stringable
{
    public function __construct(
        public readonly string $text,
        public readonly string $tooltip,
    ) {
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
