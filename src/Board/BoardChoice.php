<?php

namespace App\Board;

use App\Module\Module;
use App\Module\Modules;
use App\Service\PlayerOptionsService;
use App\Tutorial\TutorialGate;
use App\Tutorial\TutorialHelper;
use Classes\Player;
use Classes\Ui;

/**
 * Which board the player plays on, while both exist: the top bar's toggle
 * keeps the choice (a player option of the logged-in character), and the
 * game's page (index.php) leads to the new board's (board.php) while it
 * is chosen and the module is on where the character stands.
 */
final class BoardChoice
{
    public const OPTION = 'newBoard';
    /** The toggle's parameter: ?board=new on board.php, ?board=old on index.php */
    public const PARAMETER = 'board';

    /** Keeps the choice asked by the toggle, if any; true when one was asked. */
    public static function keepAsked(): bool
    {
        $asked = $_GET[self::PARAMETER] ?? null;
        $playerId = TutorialHelper::getMainPlayerId();
        if (!in_array($asked, ['new', 'old'], true) || $playerId === 0) {
            return false;
        }
        $options = new PlayerOptionsService();
        $chosen = $options->hasOption($playerId, self::OPTION) > 0;
        if ($asked === 'new' && !$chosen) {
            $options->addOption($playerId, self::OPTION);
        } elseif ($asked === 'old' && $chosen) {
            $options->endOption($playerId, self::OPTION);
        }

        return true;
    }

    /** The new board is chosen, and may be played on. */
    public static function onNewBoard(): bool
    {
        $playerId = TutorialHelper::getMainPlayerId();

        return $playerId !== 0
            && (new PlayerOptionsService())->hasOption($playerId, self::OPTION) > 0
            && self::allows(new Player(TutorialHelper::getActivePlayerId()));
    }

    /**
     * Whether that character plays on the new board. The current page keeps
     * who is banned, the old-school layout, and what the tutorial asks
     * first; both pages ask here, so neither sends back to the other.
     */
    public static function allows(Player $player): bool
    {
        return empty($_SESSION['banned'])
            && Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)
            && Ui::theme() !== 'oldschool'
            && !TutorialGate::of($player)->mustPassFrontDoor();
    }
}
