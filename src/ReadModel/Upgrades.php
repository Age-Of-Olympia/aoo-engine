<?php

namespace App\ReadModel;

use App\Service\PlayerCaracsService;
use Classes\Player;

/** A character's characteristics and what raising each costs. */
final class Upgrades
{
    /** Buy the next rank, with Pi. */
    public const MODE_UPGRADE = 'upgrade';
    /** Forget the last rank bought: the Pi come back, the gold goes. */
    public const MODE_REASSIGN = 'reassign';

    /**
     * The table's rows as data, one per carac one may raise: its value
     * bare and with the equipment, the effects that move it, and what its
     * button does: the next rank's price in Pi (upgrade) or in gold
     * (reassign), whether the purse covers it, and whether it can be pressed.
     *
     * @return list<array{key: string, label: string, tip: string, nude: int|float, value: int|float, tone: string,
     *     effects: list<array{icon: string, name: string, kind: string}>, cost: int, affordable: bool, usable: bool, turn: string, ranks: int}>
     */
    public static function rows(Player $player, string $mode = self::MODE_UPGRADE): array
    {
        $caracsService = new PlayerCaracsService();
        $reassign = ($mode === self::MODE_REASSIGN);
        // Reassignment is paid in gold: the purse decides which rows are playable, as the Pi do for upgrades
        $purse = $reassign ? (int) $player->get_gold() : (int) $player->row->pi;
        $rows = [];
        foreach (CARACS as $k => $label) {
            if (in_array($k, ['ae', 'ac', 'spd', 'sac'], true)) {
                continue;
            }
            $value = $player->caracs->$k;
            $nude = $player->nude->$k;
            $effects = [];
            foreach (['debuff' => $player->debuffs->$k ?? null, 'buff' => $player->buffs->$k ?? null] as $kind => $effect) {
                if (!empty($effect)) {
                    $effects[] = ['icon' => (string) $player->effectService->getIcon($effect), 'name' => (string) $effect, 'kind' => $kind];
                }
            }
            $ranks = (int) ($player->upgrades->$k ?? 0);
            $cost = $reassign ? $caracsService->reassignCost($k, $ranks) : $caracsService->returnCost($k, $player->upgrades->$k);
            $affordable = $cost <= $purse;
            $rows[] = [
                'key' => $k,
                'label' => $label,
                'tip' => CARACS_TXT_LONG[$k],
                'nude' => $nude,
                'value' => $value,
                'tone' => $value > $nude ? 'bonus' : ($value < $nude ? 'fail' : ''),
                'effects' => $effects,
                'cost' => $cost,
                'affordable' => $affordable,
                'usable' => $affordable && (!$reassign || $ranks >= 1),
                'turn' => isset($player->turn->$k) ? (string) $player->turn->$k : '',
                'ranks' => $ranks,
            ];
        }

        return $rows;
    }
}
