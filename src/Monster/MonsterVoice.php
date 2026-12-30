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

    /** Heard, not seen: which one it is stays to be found */
    private const SOMETHING = 'Quelque chose';

    private const NO_ANSWER = 'ne riposte pas.';

    /** It noticed someone just bitten, and leaves them alone */
    private const WATCHES = 'vous suit des yeux';
    private const KEEPS_AWAY = ', sans approcher pour l\'instant.';
    private const DOZES = 'ouvre un œil, puis se rendort.';

    private const LURKS_CLOSE = 'vous guette, tout près';
    private const LURKS_AFAR = 'vous guette, à distance';
    private const DEFIES_FIRE = ', sans craindre le feu';
    private const WARY_OF_FIRE = 'hésite à s\'approcher du feu.';
    private const HELD_BY_FIRE = 'rôde, tenu à distance par le feu tant que vous ne l\'attaquez pas.';

    private const SAFE_HERE = 'Ici, vous vous sentez en sécurité.';

    /** Watching, with the player beside it: the next one is a bite */
    private const GROWLS = 'gronde : reculez, ou il attaque !';

    /** Cells between a prey and its hunter */
    private const ON_ITS_HEELS = 2;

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
     * @param bool $isHeld a fire keeps it from coming closer
     * @param int $since one of its kind that ran since then was enough: harmless beasts are told once
     */
    public function spotted(Monster $monster, Player $player, int $others, bool $moved, ?bool $isSpent, bool $isHeld, int $since): ?string
    {
        $where = self::whereIs($monster, $player);
        if ($monster->state === State::Fleeing && !$this->isKnownTo($player, $monster)) {
            // Only its flight is heard: neither why it runs, nor how many they are
            return $this->monsters->hasRead((int) $player->id, null, self::SOMETHING . ' s\'enfuit%', $since)
                ? null
                : $this->write($player, $monster, " s'enfuit, {$where}.");
        }
        if ($monster->state === State::Fleeing && $moved
            && $this->monsters->hasRead((int) $player->id, null, self::nameOf($monster) . '% vous a vu et s\'enfuit%', $since)) {
            return null;
        }
        $spent = $isSpent === true && $monster->state === State::Fleeing ? self::SPENT : '';

        return $this->write($player, $monster, ($this->isKnownTo($player, $monster) ? self::withOthers($others) : '') . match (true) {
            $monster->state === State::Fleeing && $moved => " vous a vu et s'enfuit, {$where}{$spent}.",
            $monster->state === State::Fleeing => " vous a vu, {$where}, et prend peur" . match ($isSpent) {
                null => '.',
                true => ', mais n\'a plus la force de courir.',
                false => ', mais ne trouve pas d\'issue : acculé, il se défend.',
            },
            $isHeld => " vous a repéré, {$where} !",
            $monster->attackRange > 1 => ' vous a repéré et vous vise' . (self::isBeside($monster, $player) ? '' : ' de loin') . ", {$where} !",
            $moved => " vous a repéré et se rapproche, {$where}{$spent} !",
            default => " vous a repéré, {$where} !",
        });
    }

    /**
     * They follow or flee: told when it begins, then once a turn, when they can
     * move no more; the board shows the rest.
     *
     * @param non-empty-list<Monster> $moving of one kind, all hunting or all fleeing
     * @param bool $again they were already doing so before
     */
    public function moving(array $moving, Player $player, bool $areSpent, bool $again = true): ?string
    {
        if (!$areSpent && $again) {
            return null;
        }
        $first = $moving[0];
        if ($again && $first->state === State::Fleeing) {
            // Only worth telling whoever is on its heels
            $coords = $player->getCoords();
            if ($first->distanceTo((int) $coords?->x, (int) $coords?->y) > self::ON_ITS_HEELS) {
                return null;
            }
            return $this->write($player, $first, self::withOthers(count($moving) - 1) . ' n\'en peut plus, ' . self::whereIs($first, $player) . '.');
        }
        $what = self::withOthers(count($moving) - 1) . match (true) {
            $first->state === State::Fleeing => ' prend la fuite',
            $first->attackRange > 1 => ' garde ses distances',
            default => ' vous suit',
        } . ', ' . self::whereIs($first, $player);

        return $this->write($player, $first, $what . ($areSpent ? self::SPENT : '') . '.');
    }

    /** Struck, it would rather run: cornered, or no movement left. */
    public function cannotFlee(Monster $monster, Player $player): string
    {
        return $this->write($player, $monster, ' cherche à fuir, sans y parvenir.');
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

    /** Someone else is closer. */
    public function turnsAway(Monster $monster): string
    {
        return $this->tellTarget($monster, 'se détourne de vous.');
    }

    /**
     * To someone who sees it: it is busy with another player, named only when
     * they see that one too. Once a turn for all of its kind.
     */
    public function chases(Monster $monster, Player $witness): ?string
    {
        $self = self::nameOf($monster);
        if (!self::isInSight($witness, $monster->x, $monster->y)
            || $this->monsters->hasRead((int) $witness->id, null, $self . ' chasse %', $this->monsters->turnBegan($monster->id))) {
            return null;
        }
        $prey = PlayerFactory::legacy((int) $monster->targetId);
        $prey->get_data();
        $at = $prey->getCoords();
        $isSeen = $at !== null && $at->plan === $monster->plan && (int) $at->z === $monster->z && self::isInSight($witness, (int) $at->x, (int) $at->y)
            && !$prey->have_option('incognitoMode') && !$prey->have_option('invisibleMode');

        return $this->write($witness, $monster, ' chasse ' . ($isSeen ? $prey->data->name : 'quelqu\'un') . ', ' . self::whereIs($monster, $witness) . '.');
    }

    /** Struck in its sleep: it does not answer that blow. */
    public function wakesUp(Monster $monster): string
    {
        return $this->tellTarget($monster, 'se réveille en sursaut !');
    }

    /** It caught up with the player: null when they read it since its turn began. */
    public function arrives(Monster $monster, Player $player): ?string
    {
        return $this->monsters->hasRead((int) $player->id, $monster->id, self::nameOf($monster) . ' arrive sur vous%', $this->monsters->turnBegan($monster->id))
            ? null
            : $this->write($player, $monster, ' arrive sur vous, ' . self::whereIs($monster, $player) . ' !');
    }

    /** They left its hunting ground. */
    public function turnsBack(Monster $monster): string
    {
        return $this->tellTarget($monster, 'fait demi-tour et rentre chez lui.');
    }

    /** One more blow would kill someone who may not be there to see it. */
    public function leavesForDead(Monster $monster): string
    {
        return $this->tellTarget($monster, 'vous laisse pour mort.');
    }

    /** Why it did not answer a blow. */
    public function cannotAnswer(Monster $monster): ?string
    {
        return $this->tellTargetOnce($monster, self::NO_ANSWER);
    }

    /**
     * It noticed its target, and will do nothing about it.
     *
     * @param int $since when the player's respite could have begun: one of its kind says so once in that time
     */
    public function watches(Monster $monster, int $since): ?string
    {
        if ($monster->state === State::Asleep) {
            // Out of sight, nothing tells of an eye that opens
            return $this->isKnownTo(PlayerFactory::legacy((int) $monster->targetId), $monster) ? $this->tellTargetOnce($monster, self::DOZES) : null;
        }
        if ($this->monsters->hasRead((int) $monster->targetId, null, $this->nameFor(PlayerFactory::legacy((int) $monster->targetId), $monster) . ' ' . self::WATCHES . '%', $since)) {
            return null;
        }

        return $this->tellTarget($monster, self::WATCHES . ', ' . self::whereIs($monster, PlayerFactory::legacy((int) $monster->targetId)) . self::KEEPS_AWAY);
    }

    /** It has its target within reach, and did not strike yet. */
    public function lurks(Monster $monster, bool $defiesFire): ?string
    {
        return $this->tellTargetOnce($monster, (self::isBeside($monster, PlayerFactory::legacy((int) $monster->targetId)) ? self::LURKS_CLOSE : self::LURKS_AFAR) . ($defiesFire ? self::DEFIES_FIRE : '') . '.', true);
    }

    /** @return ?string null when the target was warned since its turn began */
    public function growls(Monster $monster): ?string
    {
        return $this->tellTargetOnce($monster, self::GROWLS);
    }

    public function feelsSafe(Player $player): void
    {
        if (!$this->monsters->hasRead((int) $player->id, null, self::SAFE_HERE, $this->monsters->turnBegan((int) $player->id))) {
            Log::put($player, $player, self::SAFE_HERE, self::LOG_TYPE);
        }
    }

    /** Its target is outside the light, but not far enough from it. */
    public function minds(Monster $monster): ?string
    {
        return $this->tellTargetOnce($monster, self::WARY_OF_FIRE, true);
    }

    /** @param int $since said by one of its kind since then is enough */
    public function heldByFire(Monster $monster, int $since): ?string
    {
        return $this->monsters->hasRead((int) $monster->targetId, null, $this->nameFor(PlayerFactory::legacy((int) $monster->targetId), $monster) . ' ' . self::HELD_BY_FIRE, $since)
            ? null
            : $this->tellTarget($monster, self::HELD_BY_FIRE);
    }

    /** What those around read of its blows, as of a player's: those who have it in sight (Log). */
    public function showsAttack(Monster $monster, int $tries, int $hits, int $damage, ?int $at): void
    {
        $self = PlayerFactory::legacy($monster->id);
        $target = PlayerFactory::legacy((int) $monster->targetId);
        $target->get_data();
        $name = (string) $target->data->name;
        Log::put($self, $target, self::nameOf($monster) . ' ' . ($hits === 0
            ? 'attaque ' . $name . ($tries > 1 ? ' ' . $tries . ' fois' : '') . ', sans succès.'
            : $monster->attackText . ' ' . $name . self::blows($tries, $hits, $damage)), Log::MONSTER_ATTACK, logTime: $at ?? time());
    }

    /** " (2 coups sur 3) : -20 PV." */
    public static function blows(int $tries, int $hits, int $damage): string
    {
        return ($tries > 1 ? ' (' . $hits . ' coup' . ($hits > 1 ? 's' : '') . ' sur ' . $tries . ')' : '') . ' : -' . $damage . ' PV.';
    }

    /** Which way a blow comes from, when it could be another's: a shot, or one of a pack. */
    public function from(Monster $monster): string
    {
        return $monster->attackRange > 1 || $monster->inPack ? ', ' . self::whereIs($monster, PlayerFactory::legacy((int) $monster->targetId)) : '';
    }

    /**
     * Null when the target has read it since the monster's turn began
     *
     * @param bool $orOfAnother said by one of its kind counts too: a pack does not repeat it
     */
    private function tellTargetOnce(Monster $monster, string $what, bool $orOfAnother = false): ?string
    {
        $reader = PlayerFactory::legacy((int) $monster->targetId);
        // A line about something unseen names no monster to look for
        $about = $orOfAnother || !$this->isKnownTo($reader, $monster) ? null : $monster->id;

        return $this->monsters->hasRead((int) $monster->targetId, $about, $this->nameFor($reader, $monster) . ' ' . $what, $this->monsters->turnBegan($monster->id))
            ? null
            : $this->tellTarget($monster, $what);
    }

    /**
     * What a monster still out of sight leaves around, and which way.
     *
     * @return ?string null when that sign was read since then
     */
    public function sign(Monster $monster, Player $player, int $since): ?string
    {
        if ($this->monsters->hasRead((int) $player->id, null, $monster->signText . '%', $since)) {
            return null;
        }
        $text = $monster->signText . ', ' . self::whereIs($monster, $player) . '.';
        // About no one: the monster behind it is still to be found
        Log::put($player, $player, $text, self::LOG_TYPE);

        return $text;
    }

    /** A line about its target, in the target's journal */
    public function tellTarget(Monster $monster, string $what, string $withOthers = '', ?int $at = null): string
    {
        return $this->write(PlayerFactory::legacy((int) $monster->targetId), $monster, $withOthers . ' ' . $what, $at);
    }

    private function write(Player $reader, Monster $monster, string $what, ?int $at = null): string
    {
        $text = $this->nameFor($reader, $monster) . $what;
        // The event links to what it is about: not to a monster they did not see
        Log::put($reader, $this->isKnownTo($reader, $monster) ? PlayerFactory::legacy($monster->id) : $reader, $text, self::LOG_TYPE, logTime: $at ?? time());

        return $text;
    }

    private function nameFor(Player $reader, Monster $monster): string
    {
        return $this->isKnownTo($reader, $monster) ? self::nameOf($monster) : self::SOMETHING;
    }

    /**
     * Whether the reader knows which monster it is: it stands within their
     * Perception, or stood there before this move, or they struck it or read
     * its name since the hunt could have begun.
     */
    private function isKnownTo(Player $reader, Monster $monster): bool
    {
        $coords = $reader->getCoords();
        if ($coords === null) {
            return true;
        }
        foreach (array_filter([[$monster->x, $monster->y], $monster->cameFrom]) as [$x, $y]) {
            if (self::isInSight($reader, $x, $y)) {
                return true;
            }
        }

        return $this->monsters->hasRead((int) $reader->id, $monster->id, '%', time() - (new MonsterRules())->seconds(MonsterRules::HUNT_LENGTH))
            || ($monster->provoked && $monster->targetId === (int) $reader->id);
    }

    private static function nameOf(Monster $monster): string
    {
        $self = PlayerFactory::legacy($monster->id);
        $self->get_data();

        return (string) $self->data->name;
    }

    /** Within their Perception, on their own level */
    private static function isInSight(Player $reader, int $x, int $y): bool
    {
        $coords = $reader->getCoords();
        $reader->get_caracs();

        return $coords !== null && Terrain::gap($x, $y, (int) $coords->x, (int) $coords->y) <= (int) $reader->caracs->p;
    }

    private static function whereIs(Monster $monster, Player $player): string
    {
        $coords = $player->getCoords();

        return CompassService::direction($monster->x - (int) $coords?->x, $monster->y - (int) $coords?->y);
    }

    private static function isBeside(Monster $monster, Player $player): bool
    {
        $coords = $player->getCoords();

        return $coords !== null && $monster->distanceTo((int) $coords->x, (int) $coords->y) <= 1;
    }

    private static function withOthers(int $others): string
    {
        return $others < 1 ? '' : ' (avec ' . $others . ' autre' . ($others > 1 ? 's' : '') . ')';
    }
}
