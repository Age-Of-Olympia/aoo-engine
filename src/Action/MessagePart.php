<?php

namespace App\Action;

use App\Enum\TextStyle;

/** A value inside a RuleMessage: its style, the detail shown when hovering it, the icon that follows it. */
final class MessagePart implements \Stringable
{
    public function __construct(
        public readonly string $text,
        public readonly string $tooltip = '',
        public readonly string $icon = '',
        public readonly TextStyle $style = TextStyle::Plain,
        public readonly string $iconStyle = '',
    ) {
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
