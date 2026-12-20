<?php

namespace App\Service\Player;

use App\Enum\EntityCategory;
use Classes\Player;

/**
 * The counters a character sees about themselves, as data: the pools
 * spent and recovered each turn (actions, movements, health, magic), then
 * Faith, Energy, malus and dodge. The current board's top bar (TopBarView)
 * and the new board both show them.
 */
final class CharacterCounters
{
    /** Pools shown as left/total (CARACS_RECOVER) */
    private const POOLS = ['a', 'mvt', 'pv', 'pm'];

    /**
     * @return list<array{key: string, label: string, value: string, title: string, tone: ?string, missingPct: ?int}>
     *         tone: 'warn' or 'bonus' when the counter should stand out; missingPct: the part of a pool already spent
     */
    public static function of(Player $player): array
    {
        $caracs = $player->get_caracsJson();
        $turn = $player->get_turnJson();

        $counters = [];
        foreach (self::POOLS as $key) {
            $total = (int) $caracs->$key;
            // A pool the type does not grant stays out: a building with only A and PV shows only those
            if ($total === 0) {
                continue;
            }
            $remaining = isset($turn->$key) ? (int) $turn->$key : $total;
            $counters[] = [
                'key' => $key,
                'label' => CARACS[$key],
                'value' => isset($turn->$key) ? $turn->$key . '/' . $caracs->$key : (string) $caracs->$key,
                'title' => CARACS_TXT[$key],
                'tone' => null,
                'missingPct' => (int) round(100 - $remaining / $total * 100),
            ];
        }

        // Faith and energy belong to persons: a driven building carries neither
        if (!EntityCategory::fromPlayerType($player->data->player_type ?? null)->isStructure()) {
            $counters[] = self::counter('pf', 'PF', (string) $player->data->pf, 'Points de Foi');
            $counters[] = self::counter('en', 'EN', (string) $player->data->energie, 'Énergie');
        }
        if ($player->data->malus > 0) {
            $counters[] = self::counter('malus', 'Malus', (string) $player->data->malus, 'Malus : -' . $player->data->malus . ' aux jets de défense', 'warn');
        }
        if (!empty($caracs->esquive)) {
            $counters[] = self::counter('esquive', 'Esq', (string) $caracs->esquive, 'Esquive', $caracs->esquive < 0 ? 'warn' : 'bonus');
        }

        return $counters;
    }

    /** @return array{key: string, label: string, value: string, title: string, tone: ?string, missingPct: ?int} */
    private static function counter(string $key, string $label, string $value, string $title, ?string $tone = null): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'title' => $title, 'tone' => $tone, 'missingPct' => null];
    }
}
