<?php

namespace App\ReadModel;

use App\Monster\Fighter;
use App\Monster\Monster;
use App\Monster\MonsterFight;
use App\Monster\MonsterMind;
use App\Monster\MonsterRepository;
use App\Monster\State;
use Classes\Player;

/**
 * What a glance at a monster tells, as data: its mark on the board, the signs on
 * its card. The current board prints them (MonsterMarkView), the new one draws
 * them (js/board/monsters.js, js/board/card.js).
 *
 * @phpstan-type Sign array{icon: string, glyph: string, color: string, label: string}
 */
final class MonsterSigns
{
    /** Glyph, colour, what it means, and whether the glyph is one of the RPG Awesome font. One that strolls or goes home has none. */
    private const MARKS = [
        State::Asleep->value => ['z', '#2f6fd0', 'Endormi', false],
        State::Hunting->value => ['!', '#d22', 'En chasse', false],
        State::Fleeing->value => ["\u{e9d2}", '#2b7fb8', 'Prend la fuite', true],
        State::Watching->value => ['?!', '#a63fc4', 'Suit quelqu\'un des yeux', false],
        self::READY => ['!!', '#d22', 'Sa proie est à portée', false],
        self::HELD => ["\u{eaa3}", '#e2570f', 'Tenu à distance par le feu', true],
    ];

    /** One that hunts, its target within reach: it may have no blow left */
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
            $fight->isWithinReach($monster) => self::READY,
            default => $monster->state->value,
        };
    }

    /** @return ?array{glyph: string, color: string, isIcon: bool} null for a state without a mark */
    public static function mark(?string $key): ?array
    {
        $mark = self::MARKS[$key ?? ''] ?? null;

        return $mark === null ? null : ['glyph' => $mark[0], 'color' => $mark[1], 'isIcon' => $mark[3]];
    }

    /**
     * Its mark, and what one should know before a fight: stronger than the
     * reader, hits hard, does not mind fire. The rest is for them to find out, how
     * many blows it has left above all.
     *
     * @return list<Sign> none for anything but a monster
     */
    public static function onCard(Player $viewer, int $id): array
    {
        $monster = $id < 0 ? (new MonsterRepository())->find($id) : null;
        if ($monster === null) {
            return [];
        }
        [$mind, $reader] = [new MonsterMind(), Fighter::of($viewer)];

        return array_values(array_filter([
            self::stateSign($monster, (int) $viewer->id),
            $mind->isDaunting($monster, $reader) ? self::icon('ra-skull', 'Plus fort que vous') : null,
            $mind->hitsHard($monster, $reader) ? self::icon('ra-bone-bite', 'Frappe très fort') : null,
            $monster->attackRange > 1 ? self::icon('ra-targeted', 'Attaque de loin') : null,
            $monster->fearsFire ? null : self::icon('ra-fire-symbol', 'Ne craint pas le feu'),
        ]));
    }

    /**
     * The board's mark, in words; it also tells a hunted reader from a bystander.
     *
     * @return ?Sign
     */
    private static function stateSign(Monster $monster, int $viewerId): ?array
    {
        $isTarget = $monster->targetId === $viewerId;
        if ($isTarget && $monster->state === State::Watching) {
            [$glyph, $color] = self::MARKS[State::Watching->value];

            return ['icon' => '', 'glyph' => $glyph, 'color' => $color, 'label' => 'Vous suit des yeux'];
        }
        if ($monster->state === State::Returning) {
            return self::icon('ra-trail', 'Rentre chez lui');
        }
        $key = self::markOf($monster);
        $mark = self::MARKS[$key] ?? null;
        if ($mark === null) {
            return null;
        }
        $label = match (true) {
            !$isTarget => $mark[2],
            $key === State::Hunting->value => 'Vous chasse',
            $key === self::READY => 'Vous êtes à sa portée',
            default => $mark[2],
        };

        return ['icon' => $mark[3] ? 'ra' : '', 'glyph' => $mark[0], 'color' => $mark[1], 'label' => $label];
    }

    /** @return Sign */
    private static function icon(string $icon, string $label): array
    {
        return ['icon' => 'ra ' . $icon, 'glyph' => '', 'color' => '', 'label' => $label];
    }
}
