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
    /** Glyph, colour, what it means, and whether the glyph is one of the RPG Awesome font. A monster that strolls has none. */
    private const MARKS = [
        State::Asleep->value => ['z', '#2f6fd0', 'Endormi', false],
        State::Hunting->value => ['!', '#d22', 'En chasse', false],
        State::Fleeing->value => ["\u{e9a9}", '#2b9fd8', 'Prend la fuite', true],
        State::Watching->value => ['?!', '#a63fc4', 'Suit quelqu\'un des yeux', false],
        State::Returning->value => ['?', '#d97a00', 'Rentre chez lui', false],
    ];

    /** One that hunts, its target within reach */
    private const READY = ['!!', '#d22', 'Prêt à frapper', false];

    /**
     * The marks of a plan's board, by monster id.
     *
     * @return array<int, State|true> true: ready to strike
     */
    public static function statesOn(string $plan): array
    {
        $states = MonsterRepository::statesOn($plan);
        if (in_array(State::Hunting, $states, true)) {
            $fight = new MonsterFight();
            foreach ((new MonsterRepository())->withinReachOn($plan) as $monster) {
                if ($fight->isReady($monster)) {
                    $states[$monster->id] = true;
                }
            }
        }

        return $states;
    }

    /** The mark, inside the cell whose corner is given, at its top right. */
    public static function onBoard(string $spriteId, int $x, int $y, State|true|null $state): string
    {
        $mark = $state === true ? self::READY : self::MARKS[$state?->value] ?? null;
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
        if ($monster->targetId !== $viewerId || !$monster->state->hasTarget()) {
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
        $fight = new MonsterFight();
        if ($monster->targetId === $viewerId && $monster->state === State::Watching) {
            return self::icon('ra ra-aware', 'Vous suit des yeux');
        }
        if ($monster->targetId === $viewerId && $monster->state === State::Hunting && $fight->isHeldByFire($monster)) {
            return self::icon('ra ra-fire', 'Tenu à distance par le feu tant qu\'on ne l\'attaque pas');
        }
        $isReady = $fight->isReady($monster);
        if ($monster->state === State::Hunting && !$isReady) {
            return $monster->targetId === $viewerId ? self::icon('ra ra-bleeding-eye', 'Vous chasse') : self::icon('ra ra-eyeball', 'En chasse');
        }
        $mark = $isReady ? self::READY : self::MARKS[$monster->state->value] ?? null;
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
