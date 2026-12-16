<?php

namespace App\View;

use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Trait\EscapesHtmlTrait;

/** Writes the HTML of a RuleMessage. */
final class RuleMessageView
{
    use EscapesHtmlTrait;

    public function render(RuleMessage $message): string
    {
        $html = $message->fill($this->renderValue(...));

        return $message->isAlert ? '<font color="red">' . $html . '</font>' : $html;
    }

    private function renderValue(string|int|float|MessagePart $value): string
    {
        if (!$value instanceof MessagePart) {
            return $this->esc((string) $value);
        }

        return '<span style="text-decoration: underline;" flow="up" tooltip="' . $this->esc($value->tooltip) . '">'
            . $this->esc($value->text) . '</span>';
    }
}
