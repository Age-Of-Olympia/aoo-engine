<?php

namespace App\View;

use App\Action\Combat\AdvantageRoll;
use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Enum\TextStyle;
use App\Action\Combat\RollDetail;

/**
 * A RollDetail as the action result shows it: a message whose underlined
 * values carry the detail in their tooltip.
 */
final class RollDetailView
{
    public function render(RollDetail $detail): string
    {
        return (new RuleMessageView())->render($this->message($detail));
    }

    /**
     * The roll as a message, for any client: its total (an actor's) or
     * its dice and what else counted (a target's), the detail in the
     * tooltip of an underlined value.
     */
    public function message(RollDetail $detail): RuleMessage
    {
        $message = $detail->isActor ? $this->actor($detail) : $this->target($detail);

        return $detail->isPure ? new RuleMessage($message->sentence . ' (Jet pur)', $message->values) : $message;
    }

    private function actor(RollDetail $detail): RuleMessage
    {
        $other = $this->effectsTooltip($detail->positiveEffect, $detail->negativeEffect) . $this->bonusTooltip($detail->bonus);
        $distance = $detail->distanceMalus ? ' - ' . $detail->distanceMalus . ' (Distance)' : '';
        $character = $detail->characterMalus
            ? ' - ' . $detail->characterMalus . ' (Personnage' . ($detail->characterMalus > 1 ? 's' : '') . ')'
            : '';
        $obstacle = $detail->obstacleMalus ? ' - ' . $detail->obstacleMalus . ' (Obstacle)' : '';
        $hasReachMalus = $distance || $character || $obstacle;
        $tooltip = $distance . $character . $obstacle . ($hasReachMalus ? ', ' . $other : $other) . $this->advantageTooltip($detail->advantage);

        return new RuleMessage('Jet {jet} = {total}', ['jet' => $detail->name, 'total' => self::underlined((string) $detail->total, $tooltip)]);
    }

    private function target(RollDetail $detail): RuleMessage
    {
        $values = ['jet' => $detail->name];
        $totalOther = $detail->bonus + $detail->positiveEffect - $detail->negativeEffect + $detail->esquive;
        $hasOther = $detail->esquive != 0 || $detail->bonus != 0 || $detail->negativeEffect != 0 || $detail->positiveEffect != 0;
        $other = '';
        if ($hasOther) {
            $other = ($totalOther < 0 ? ' - ' . abs($totalOther) : ' + ' . $totalOther) . ' ({autre})';
            $values['autre'] = self::underlined('Autre', $this->effectsTooltip($detail->positiveEffect, $detail->negativeEffect)
                . $this->esquiveTooltip($detail->esquive)
                . $this->bonusTooltip($detail->bonus));
        }
        $malus = ($detail->malus != 0) ? ' - ' . $detail->malus . ' (Malus)' : '';
        $totalTxt = $detail->malus || ($detail->isPure && $hasOther) ? ' = ' . $detail->total : '';
        $advantage = $this->advantageTooltip($detail->advantage);
        $values['des'] = $advantage === '' ? (string) $detail->rollSum : self::underlined((string) $detail->rollSum, $advantage);

        return new RuleMessage('Jet {jet} = {des}' . $other . $malus . $totalTxt, $values);
    }

    private static function underlined(string $text, string $tooltip): MessagePart
    {
        return new MessagePart($text, tooltip: $tooltip, style: TextStyle::Underlined);
    }

    /** Contenu de tooltip avantage/désavantage à concaténer, vide si rien n'a joué. */
    private function advantageTooltip(?AdvantageRoll $roll): string
    {
        return ($roll !== null && $roll->isModified()) ? $roll->describe() : '';
    }

    private function effectsTooltip(int $positive, int $negative): string
    {
        if ($positive === 0 && $negative === 0) {
            return '';
        }

        return 'Effets :'
            . ($positive ? ' ' . $positive : '')
            . ($negative ? ' - ' . $negative : '')
            . ' ';
    }

    private function esquiveTooltip(int $esquive): string
    {
        if ($esquive === 0) {
            return '';
        }

        return 'Esquive : ' . ($esquive < 0 ? ' - ' . abs($esquive) : $esquive) . ' ';
    }

    private function bonusTooltip(int $bonus): string
    {
        return $bonus ? 'Bonus de compétence : ' . $bonus . ' ' : '';
    }
}
