<?php

namespace App\Board;

use App\ReadModel\Minimap;
use App\ReadModel\DisplayOptions;
use App\ReadModel\CarriedEffects;
use App\ReadModel\CharacterPlace;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\ActionService;
use App\Service\AdminAuthorizationService;
use App\Service\AltarControlService;
use App\Service\Map\BoardChanges;
use App\Service\Player\CharacterCounters;
use App\Tutorial\TutorialHelper;
use Classes\Log;
use Classes\Player;
use Classes\Str;

/**
 * What the new board's page shows of a character's surroundings: the
 * board, the character's own values, the cell under its feet. Each has its
 * endpoint; a step or an action answers them all at once.
 */
final class Scene
{
    /**
     * The board as the character sees it now, and what the page needs to
     * draw it: the display options on, whether levels show, the tutorial's
     * enemies, the admin's coordinate tool.
     *
     * @param bool $projection the projection view is on: it shows the levels around too
     * @return array<string, mixed>
     */
    public static function board(Player $player, bool $projection): array
    {
        $sight = Sight::of($player);
        $on = static fn (Module $module): bool => Modules::on($module, (int) $player->id, $sight->plan);
        $lowerView = $on(Module::LevelLowerView);
        $projection = $projection && $on(Module::LevelProjection);
        // Before the board is read: what changes meanwhile is told at the next poll (js/board/live.js)
        BoardChanges::drawn((int) $player->id, $sight->area());
        $board = (new BoardReader(EntityManagerFactory::getEntityManager()->getConnection()))
            ->read($sight, (int) $player->id, $lowerView || $projection, $projection);

        return $board->jsonSerialize() + [
            'options' => array_values(array_filter(array_keys(DisplayOptions::BOARD_OPTIONS), static fn (string $option): bool => (bool) $player->have_option($option))),
            'lowerView' => $lowerView,
            'projection' => $projection,
            'tutorial' => empty($_SESSION['in_tutorial']) ? null : ['enemies' => array_keys(TutorialHelper::getSessionEnemyIds())],
            'admin' => AdminAuthorizationService::isAdmin(),
        ];
    }

    /**
     * The character's values and effects in the top bar, its next turn, its place, its spot on the minimap.
     *
     * @return array<string, mixed>
     */
    public static function character(Player $player): array
    {
        $player->get_data(false);

        return [
            'id' => (int) $player->id,
            'name' => (string) $player->data->name,
            'avatar' => (string) $player->data->avatar,
            'counters' => CharacterCounters::of($player),
            'effects' => CarriedEffects::of((int) $player->id),
            // A turn may have started with the step
            'nextTurn' => ['at' => date('H:i', (int) $player->data->nextTurnTime), 'in' => Str::convert_time($player->data->nextTurnTime - time())],
            'place' => CharacterPlace::of($player),
            'minimap' => Minimap::of($player),
        ];
    }

    /** Null when the cell is out of sight. $focus: the entity asked for, if it is there. */
    public static function cell(Player $player, int $x, int $y, int $focus = 0): ?CellObservation
    {
        $player->get_data(false);

        return (new CellObserver(EntityManagerFactory::getEntityManager()->getConnection()))->observe($player, $x, $y, $focus);
    }

    /**
     * All that a step or an action may have changed, read anew. Null when it
     * cannot be read: what was done is done, and must not be told as
     * failed; the page asks for the board on its own.
     *
     * @param int  $feedLogId the last event the page's feed shows, 0 when unknown
     * @param bool $ownCell   the cell under the character too, that the page looks at after a step
     * @return ?array{board: array<string, mixed>, character: array<string, mixed>, cell: ?CellObservation, feedChanged: bool}
     */
    public static function after(int $playerId, bool $projection, int $feedLogId, bool $ownCell): ?array
    {
        try {
            $player = new Player($playerId);
            $at = $player->getCoords();
            if ($ownCell) {
                // The altar's status and the card both look at actions: read at once
                (new ActionService())->preload([AltarControlService::ACTION, ...$player->get_actions()]);
            }

            return [
                'board' => self::board($player, $projection),
                'character' => self::character($player),
                'cell' => $ownCell ? self::cell($player, (int) $at->x, (int) $at->y) : null,
                'feedChanged' => $feedLogId === 0 || Log::hasFeedEventsAfter($feedLogId),
            ];
        } catch (\Throwable $e) {
            error_log('Scene::after: ' . $e);

            return null;
        }
    }
}
