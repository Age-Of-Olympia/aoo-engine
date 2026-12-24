<?php

namespace App\View;

use App\ReadModel\Upgrades;
use App\Service\PlayerCaracsService;
use Classes\Player;
use Classes\Str;

/**
 * The carac upgrade table, rendered either as a full page (upgrades.php)
 * or as a fragment inside a HUD panel (load_upgrades.php).
 *
 * Reassignment (war school) reads the SAME table: same rows, same
 * equipped values, same cost grid — only the buying column changes,
 * selling one more rank or buying one back. Add a mode here rather than
 * a copy: whatever touches the caracs table then reaches both screens.
 * The cost grid itself lives in PlayerCaracsService, with the endpoints
 * that charge it.
 */
final class UpgradesView
{


    /**
     * @param bool $hudPanel HUD panel rendering: the « Reste » column
     *                       goes (the top band pills already show it) and
     *                       « Coût » merges with the +1 into an
     *                       « Améliorer (X Pi) » button. The legacy page
     *                       (upgrades.php) keeps the six columns.
     * @param string $mode   Upgrades::MODE_UPGRADE or Upgrades::MODE_REASSIGN
     */

    /**
     * @param bool $hudPanel HUD panel rendering: the « Reste » column
     *                       goes (the top band pills already show it) and
     *                       « Coût » merges with the +1 into an
     *                       « Améliorer (X Pi) » button. The legacy page
     *                       (upgrades.php) keeps the six columns.
     * @param string $mode   Upgrades::MODE_UPGRADE or Upgrades::MODE_REASSIGN
     */
    public static function render(Player $player, bool $hudPanel = false, string $mode = Upgrades::MODE_UPGRADE): void
    {
        $reassign = ($mode === Upgrades::MODE_REASSIGN);

        ob_start();

        /* A title and the purse line already hold the top of the
         * reassignment screen; on upgrades.php the table arrives alone. */
        $topMargin = $reassign ? '20px' : '60px';

        echo '
        <table class="box-shadow marbre" border="1" align="center" style="position:relative; margin-top: ' . $topMargin . ';">';

        if ($reassign) {

            echo '<tr><th>Carac.</th><th>Valeur</th><th>Équipé</th><th>Rangs</th><th><span class="ra ra-archery-target"></span></th></tr>';
        } elseif ($hudPanel) {

            echo '<tr><th>Carac.</th><th>Valeur</th><th>Équipé</th><th><span class="ra ra-archery-target"></span></th></tr>';
        } else {

            echo '<tr><th>Carac.</th><th>Valeur</th><th>Équipé</th><th>Reste</th><th>Coût</th><th><span class="ra ra-archery-target"></span></th></tr>';
        }

        foreach (Upgrades::rows($player, $mode) as $row) {

            $k = $row['key'];
            $e = $row['label'];
            $carac = $row['tone'] === '' ? '' : '<span class="tx-' . $row['tone'] . '">' . $row['value'] . '</span>';

            // The icon of the effect that moves this carac, red for a malus, blue for a bonus.
            $debuff = '';
            foreach ($row['effects'] as $effect) {
                $debuff .= ' <span class="ra ' . $effect['icon'] . ' tx-' . $effect['kind'] . '" title="' . htmlspecialchars($effect['name'], ENT_QUOTES) . '"></span>';
            }

            $cost = $row['cost'];
            $color = $row['usable'] ? 'green' : 'red';
            $disabled = $row['usable'] ? '' : 'disabled';

            if ($reassign) {

                // The Pi come back, the rank's price is paid in gold.
                $ranks = $row['ranks'];
                $color = $cost > (int) $player->get_gold() ? 'red' : 'green';
                $label = $ranks > 0
                    ? 'Réassigner (<font color="' . $color . '">' . $cost . ' Po</font>)'
                    : 'Réassigner';

                echo '
                <tr>
                    <th ' . self::getTooltip($k) . '>
                        ' . $e . '
                    </th>
                    <td>
                        ' . $row['nude'] . '
                    </td>
                    <td>
                        ' . $carac . $debuff . '
                    </td>
                    <td>
                        ' . $ranks . '
                    </td>
                    <td>
                        <button
                            data-carac="' . $k . '"
                            data-carac-name="' . CARACS[$k] . '"
                            ' . $disabled . '
                            class="reassign"
                            >
                            ' . $label . '
                        </button>
                    </td>
                </tr>
                ';

                continue;
            }

            $turn = $row['turn'];

            if (is_numeric($turn) && $turn < 1) {

                $turn = '<span class="tx-fail">' . $turn . '</span>';
            } elseif (is_numeric($turn) && $turn == $carac) {

                $turn = '<span class="tx-bonus">' . $turn . '</span>';
            }

            if ($hudPanel) {

                echo '
                <tr>
                    <th ' . self::getTooltip($k) . '>
                        ' . $e . '
                    </th>
                    <td>
                        ' . $row['nude'] . '
                    </td>
                    <td>
                        ' . $carac . $debuff . '
                    </td>
                    <td>
                        <button
                            data-carac="' . $k . '"
                            data-carac-name="' . CARACS[$k] . '"
                            ' . $disabled . '
                            class="upgrade"
                            >
                            Améliorer (<font color="' . $color . '">' . $cost . ' Pi</font>)
                        </button>
                    </td>
                </tr>
                ';

                continue;
            }

            echo '
            <tr>
                <th ' . self::getTooltip($k) . '>
                    ' . $e . '
                </th>
                <td>
                    ' . $row['nude'] . '
                </td>
                <td>
                    ' . $carac . $debuff . '
                </td>
                <td>
                    ' . $turn . '
                </td>
                <td>
                    <font color="' . $color . '">' . $cost . 'Pi</font>
                </td>
                <td>
                    <button
                        data-carac="' . $k . '"
                        data-carac-name="' . CARACS[$k] . '"
                        ' . $disabled . '
                        class="upgrade"
                        >
                        +1
                    </button>
                </td>
            </tr>
            ';
        }

        echo '
        </table><br/>
        ';

        if (!$reassign) {

            echo $player->row->pi . ' Points d\'investissement (Pi)<br/>';
            echo 'Familiarisez-vous avec les règles du jeu dans le <a href="https://age-of-olympia.net/wiki/doku.php?id=regles:combat" target="_blank">wiki</a>.<br/>';
        }

        echo Str::minify(ob_get_clean());

        if ($reassign) {

            echo '<script src="js/reassign.js?v=20260816"></script>';

            return;
        }

        echo '<script src="js/upgrades.js?v=20261017"></script>';
    }

    private static function getTooltip(string $key): string
    {
        if (!isset(CARACS_TXT_LONG[$key])) {

            return '';
        }

        return 'tooltip="' . CARACS_TXT_LONG[$key] . '"';
    }
}
