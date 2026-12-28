<?php

namespace App\View;

use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Enum\TextStyle;
use App\Trait\EscapesHtmlTrait;

/**
 * Writes the HTML of a RuleMessage.
 *
 * @phpstan-import-type LineOfFire from RuleMessage
 */
final class RuleMessageView
{
    use EscapesHtmlTrait;

    public function render(RuleMessage $message): string
    {
        $html = $message->fill($this->renderPart(...));
        if ($message->isAlert) {
            $html = '<font color="red">' . $html . '</font>';
        }
        if ($message->reloadsOnClose) {
            // Read by js/hud.js when the result closes.
            $html .= '<span class="hud-reload-on-close"></span>';
        }

        return $html . ($message->lineOfFire === null ? '' : $this->lineOfFireScript($message->lineOfFire));
    }

    private function renderPart(string|int|float|MessagePart $part): string
    {
        if (!$part instanceof MessagePart) {
            return $this->text((string) $part);
        }

        $text = $this->text($part->text);
        $html = match ($part->style) {
            TextStyle::Bold => '<b>' . $text . '</b>',
            TextStyle::Italic => '<i>' . $text . '</i>',
            // Coloured by css/modal.css
            TextStyle::BiomeEntered => '<strong class="biome-in" title="Entrée"><span class="ra ra-footprint"></span> ' . $text . '</strong>',
            TextStyle::BiomeLeft => '<strong class="biome-out" title="Sortie"><span class="ra ra-trail"></span> ' . $text . '</strong>',
            default => $text,
        };
        $attributes = ($part->style === TextStyle::Underlined ? ' style="text-decoration: underline;"' : '')
            . ($part->tooltip === '' ? '' : ' flow="up" tooltip="' . $this->esc($part->tooltip) . '"');
        if ($attributes !== '') {
            $html = '<span' . $attributes . '>' . $html . '</span>';
        }

        return $html . ($part->icon === '' ? '' : ' <span class="ra ' . $this->esc($part->icon) . '"' . $part->iconStyle . '></span>');
    }

    /** Outside an attribute, quotes stay as they are. */
    private function text(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
    }

    /**
     * The same drawing as the right click on a cell (js/view.js). jQuery runs
     * the script when the result is placed in the page.
     *
     * @param LineOfFire $lineOfFire
     */
    private function lineOfFireScript(array $lineOfFire): string
    {
        $payload = json_encode($lineOfFire, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<script>(function(t){'
            . 'if(window.showLineOfFire){window.showLineOfFire(t.from,t.to,t.blocker,t.blockers,t.characters,t.obstacles,t.passWall);}'
            . '})(' . $payload . ');</script>';
    }
}
