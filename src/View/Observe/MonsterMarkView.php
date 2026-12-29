<?php

namespace App\View\Observe;

use App\Factory\PlayerFactory;
use App\Monster\Fighter;
use App\Monster\Monster;
use App\Monster\MonsterFight;
use App\Monster\MonsterMind;
use App\Monster\MonsterRepository;
use App\Monster\State;
use Classes\Player;

/** What a glance at a monster tells: a mark over it on the board, the same before its name on its card. */
final class MonsterMarkView
{
    /** Glyph, colour, what it means, and whether the glyph is one of the RPG Awesome font. One that strolls or goes home has none. */
    private const MARKS = [
        State::Asleep->value => ['z', '#2f6fd0', 'Endormi', false],
        State::Hunting->value => ['!', '#d22', 'En chasse', false],
        State::Fleeing->value => ["\u{e9a9}", '#2b9fd8', 'Prend la fuite', true],
        State::Watching->value => ['?!', '#a63fc4', 'Suit quelqu\'un des yeux', false],
        self::READY => ['!!', '#d22', 'Prêt à frapper', false],
        self::HELD => ["\u{eaa3}", '#e2570f', 'Tenu à distance par le feu', true],
    ];

    /** One that hunts, its target within reach */
    private const READY = 'pret';

    /** One that hunts someone a fire protects */
    private const HELD = 'feu';

    /**
     * The marks of a plan's board, by monster id.
     *
     * @return array<int, string> a key of MARKS, or a state that has none
     */
    public static function statesOn(string $plan): array
    {
        $marks = array_map(static fn (State $state): string => $state->value, MonsterRepository::statesOn($plan));
        if (in_array(State::Hunting->value, $marks, true)) {
            foreach ((new MonsterRepository())->huntingOn($plan) as $monster) {
                $marks[$monster->id] = self::markOf($monster);
            }
        }

        return $marks;
    }

    private static function markOf(Monster $monster): string
    {
        $fight = new MonsterFight();

        return match (true) {
            $monster->state !== State::Hunting => $monster->state->value,
            $fight->isHeldByFire($monster) => self::HELD,
            $fight->isReady($monster) => self::READY,
            default => $monster->state->value,
        };
    }

    /** The mark, inside the cell whose corner is given, at its top right. */
    public static function onBoard(string $spriteId, int $x, int $y, ?string $key): string
    {
        $mark = self::MARKS[$key ?? ''] ?? null;
        if ($mark === null) {
            return '';
        }
        [$glyph, $colour, , $isIcon] = $mark;

        return '<text id="' . $spriteId . '-mark" x="' . ($x + 47) . '" y="' . ($y + ($isIcon ? 20 : 17)) . '" text-anchor="end"'
            . ($isIcon ? ' font-size="19" font-family="RPGAwesome"' : ' font-size="20" font-weight="bold"')
            . ' fill="' . $colour . '" stroke="#fff" stroke-width="3" paint-order="stroke" pointer-events="none">' . $glyph . '</text>';
    }

    /**
     * Its mark, and what one should know before a fight: stronger than the
     * reader, hits hard, does not mind fire. The rest is for them to find out. Goes before the name, whose end is cut on a
     * narrow screen.
     */
    public static function onCard(Player $viewer, int $id): string
    {
        $monster = $id < 0 ? (new MonsterRepository())->find($id) : null;
        if ($monster === null) {
            return '';
        }
        [$mind, $reader] = [new MonsterMind(), Fighter::of($viewer)];
        $signs = self::stateSign($monster, (int) $viewer->id)
            . self::strikesLeft($monster, (int) $viewer->id)
            . ($mind->isDaunting($monster, $reader) ? self::icon('ra ra-skull', 'Plus fort que vous') : '')
            . ($mind->hitsHard($monster, $reader) ? self::icon('ra ra-bone-bite', 'Frappe très fort') : '')
            . ($monster->attackRange > 1 ? self::icon('ra ra-targeted', 'Attaque de loin') : '')
            . ($monster->fearsFire ? '' : self::icon('ra ra-fire-symbol', 'Ne craint pas le feu'));

        return $signs === '' ? '' : '<span class="monster-signs">' . $signs . '</span> ';
    }

    /** How many blows it can still answer before its next turn, to whoever fights it. */
    private static function strikesLeft(Monster $monster, int $viewerId): string
    {
        if ($monster->targetId !== $viewerId || !$monster->state->hasTarget() || $monster->state === State::Fleeing) {
            return '';
        }
        $left = PlayerFactory::legacy($monster->id)->getRemaining('a');

        return $left > 0
            ? self::icon('ra ra-crossed-swords', 'Peut encore riposter ' . $left . ' fois')
            : self::icon('ra ra-broken-shield', 'Ne peut plus riposter avant son prochain tour');
    }

    /** The card also tells a hunted reader from a bystander. */
    private static function stateSign(Monster $monster, int $viewerId): string
    {
        $isTarget = $monster->targetId === $viewerId;
        if ($isTarget && $monster->state === State::Watching) {
            return self::icon('ra ra-aware', 'Vous suit des yeux');
        }
        if ($monster->state === State::Returning) {
            return self::icon('ra ra-footprint', 'Rentre chez lui');
        }
        $key = self::markOf($monster);
        if ($key === State::Hunting->value) {
            return $isTarget ? self::icon('ra ra-bleeding-eye', 'Vous chasse') : self::icon('ra ra-eyeball', 'En chasse');
        }
        $mark = self::MARKS[$key] ?? null;
        if ($mark === null) {
            return '';
        }
        [$glyph, $colour, $label, $isIcon] = $mark;

        return self::icon($isIcon ? 'ra' : '', $label, 'color:' . $colour . ';font-weight:bold', $glyph);
    }

    private static function icon(string $class, string $label, string $style = '', string $glyph = ''): string
    {
        return '<span class="' . $class . '" style="' . $style . '" role="img" title="' . $label . '" aria-label="' . $label . '">' . $glyph . '</span>';
    }
}
