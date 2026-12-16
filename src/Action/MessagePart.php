<?php

namespace App\Action;

/** A value inside a RuleMessage, with the detail shown when hovering it and the icon that follows it. */
final class MessagePart implements \Stringable
{
    public function __construct(
        public readonly string $text,
        public readonly string $tooltip = '',
        public readonly string $icon = '',
        public readonly bool $isUnderlined = true,
    ) {
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
