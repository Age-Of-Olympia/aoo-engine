<?php

namespace App\View;

use App\Action\Combat\AdvantageRoll;
use App\Action\Combat\RollDetail;

/**
 * Renders a RollDetail to the tooltip markup shown in the action result.
 */
final class RollDetailView
{
    public function render(RollDetail $detail): string
    {
        return ($detail->isActor ? $this->renderActor($detail) : $this->renderTarget($detail))
            . ($detail->isPure ? ' (Jet pur)' : '');
    }

    private function renderActor(RollDetail $detail): string
    {
        $other = $this->effectsTooltip($detail->positiveEffect, $detail->negativeEffect) . $this->bonusTooltip($detail->bonus);
        $distance = $detail->distanceMalus ? ' - ' . $detail->distanceMalus . ' (Distance)' : '';
        $character = $detail->characterMalus
            ? ' - ' . $detail->characterMalus . ' (Personnage' . ($detail->characterMalus > 1 ? 's' : '') . ')'
            : '';
        $obstacle = $detail->obstacleMalus ? ' - ' . $detail->obstacleMalus . ' (Obstacle)' : '';
        $hasReachMalus = $distance || $character || $obstacle;
        $tooltip = $distance . $character . $obstacle . ($hasReachMalus ? ', ' . $other : $other) . $this->advantageTooltip($detail->advantage);

        return $detail->label . ' ' . $detail->name . ' = '
            . '<span style="text-decoration: underline;" flow="up" tooltip="' . $tooltip . '">' . $detail->total . '</span>';
    }

    private function renderTarget(RollDetail $detail): string
    {
        $totalOther = $detail->bonus + $detail->positiveEffect - $detail->negativeEffect + $detail->esquive;
        $tooltip = $this->effectsTooltip($detail->positiveEffect, $detail->negativeEffect)
            . $this->esquiveTooltip($detail->esquive)
            . $this->bonusTooltip($detail->bonus);

        $hasOther = $detail->esquive != 0 || $detail->bonus != 0 || $detail->negativeEffect != 0 || $detail->positiveEffect != 0;
        $other = $hasOther
            ? ($totalOther < 0 ? ' - ' . abs($totalOther) : ' + ' . $totalOther)
                . ' (<span style="text-decoration: underline;" flow="up" tooltip="' . $tooltip . '">Autre</span>)'
            : '';

        $malus = ($detail->malus != 0) ? ' - ' . $detail->malus . ' (Malus)' : '';
        $totalTxt = $detail->malus || ($detail->isPure && $hasOther) ? ' = ' . $detail->total : '';

        $advantage = $this->advantageTooltip($detail->advantage);
        $rollSum = $advantage === ''
            ? (string) $detail->rollSum
            : '<span style="text-decoration: underline;" flow="up" tooltip="' . $advantage . '">' . $detail->rollSum . '</span>';

        return $detail->label . ' ' . $detail->name . ' = ' . $rollSum . $other . $malus . $totalTxt;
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
