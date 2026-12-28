<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use App\Service\Map\CompassService;
use Classes\Log;
use Classes\Player;

/** What a player reads of the monsters around, in their events. */
final class MonsterVoice
{
    /** Type of these lines in the journal */
    public const LOG_TYPE = 'monster';

    private const NO_ANSWER = 'n\'a plus la force de riposter avant son prochain tour.';

    /** It noticed someone just bitten, and leaves them alone */
    private const WATCHES = 'vous suit des yeux, sans approcher pour l\'instant.';
    private const DOZES = 'ouvre un œil, puis se rendort.';

    private const LURKS_CLOSE = 'vous guette, tout près.';
    private const LURKS_AFAR = 'vous guette, à distance.';

    /** No movement left until its next turn: the moment to catch it, or to get away */
    private const SPENT = ' (à bout de souffle)';

    public function __construct(private readonly MonsterRepository $monsters = new MonsterRepository())
    {
    }

    /**
     * It just noticed the player.
     *
     * @param int $others how many of its pack come along
     * @param ?bool $isSpent no movement left; null: it has not moved yet, its turn is about to do it
     */
    public function spotted(Monster $monster, Player $player, int $others, bool $moved, ?bool $isSpent): string
    {
        $where = self::whereIs($monster, $player);
        $spent = $isSpent === true ? self::SPENT : '';

        return $this->write($player, $monster, self::withOthers($others) . match (true) {
            $monster->state === State::Fleeing && $moved => " vous a vu et s'enfuit, {$where}{$spent}.",
            $monster->state === State::Fleeing => " vous a vu, {$where}, et prend peur" . match ($isSpent) {
                null => '.',
                true => ', mais n\'a plus la force de courir.',
                false => ', mais ne trouve pas d\'issue.',
            },
            $moved => ' vous a repéré et ' . ($monster->attackRange > 1 ? 'prend position' : 'se rapproche') . ", {$where}{$spent} !",
            default => " vous a repéré, {$where} !",
        });
    }

    /**
     * They go on following or fleeing: the board shows it, and it is told once
     * a turn, when they can move no more.
     *
     * @param non-empty-list<Monster> $moving of one kind, all hunting or all fleeing
     * @param bool $again they were already doing so before
     */
    public function moving(array $moving, Player $player, bool $areSpent, bool $again = true): ?string
    {
        if (!$areSpent) {
            return null;
        }
        $first = $moving[0];
        $what = self::withOthers(count($moving) - 1) . match (true) {
            $first->state === State::Fleeing => ' s\'enfuit' . ($again ? ' encore' : ''),
            $first->attackRange > 1 => ' garde ses distances',
            default => ' vous suit',
        } . ', ' . self::whereIs($first, $player);

        return $this->write($player, $first, $what . self::SPENT . '.');
    }

    public function huntsAgain(Monster $monster, Player $player): string
    {
        return $this->write($player, $monster, ' vous reprend en chasse, ' . self::whereIs($monster, $player) . ' !');
    }

    /**
     * They were after someone else, and that player scares them off.
     *
     * @param non-empty-list<Monster> $scared of one kind
     */
    public function losesHeart(array $scared, Player $player): string
    {
        $others = self::withOthers(count($scared) - 1);
        $this->tellTarget($scared[0], 'renonce à vous chasser.', $others);

        return $this->write($player, $scared[0], $others . ' prend peur en vous voyant, ' . self::whereIs($scared[0], $player) . '.');
    }

    /** Why it did not answer a blow. */
    public function cannotAnswer(Monster $monster): ?string
    {
        return $this->tellTargetOnce($monster, self::NO_ANSWER);
    }

    /** It noticed its target, and will do nothing about it. */
    public function watches(Monster $monster): ?string
    {
        return $this->tellTargetOnce($monster, $monster->state === State::Asleep ? self::DOZES : self::WATCHES);
    }

    /** It has its target within reach, and did not strike yet. */
    public function lurks(Monster $monster): ?string
    {
        return $this->tellTargetOnce($monster, $monster->attackRange > 1 ? self::LURKS_AFAR : self::LURKS_CLOSE);
    }

    /** Null when the target has read it since the monster's turn began */
    private function tellTargetOnce(Monster $monster, string $what): ?string
    {
        return $this->monsters->hasRead((int) $monster->targetId, $monster->id, self::nameOf($monster) . ' ' . $what)
            ? null
            : $this->tellTarget($monster, $what);
    }

    /** What a monster still out of sight leaves around, and which way. */
    public static function sign(Monster $monster, Player $player): string
    {
        $text = $monster->signText . ', ' . self::whereIs($monster, $player) . '.';
        // About no one: the monster behind it is still to be found
        Log::put($player, $player, $text, self::LOG_TYPE);

        return $text;
    }

    /** A line about its target, in the target's journal */
    public function tellTarget(Monster $monster, string $what, string $withOthers = ''): string
    {
        return $this->write(PlayerFactory::legacy((int) $monster->targetId), $monster, $withOthers . ' ' . $what);
    }

    private function write(Player $reader, Monster $monster, string $what): string
    {
        $text = self::nameOf($monster) . $what;
        Log::put($reader, PlayerFactory::legacy($monster->id), $text, self::LOG_TYPE);

        return $text;
    }

    private static function nameOf(Monster $monster): string
    {
        $self = PlayerFactory::legacy($monster->id);
        $self->get_data();

        return (string) $self->data->name;
    }

    private static function whereIs(Monster $monster, Player $player): string
    {
        $coords = $player->getCoords();

        return CompassService::direction($monster->x - (int) $coords?->x, $monster->y - (int) $coords?->y);
    }

    private static function withOthers(int $others): string
    {
        return $others < 1 ? '' : ' (avec ' . $others . ' autre' . ($others > 1 ? 's' : '') . ')';
    }
}
