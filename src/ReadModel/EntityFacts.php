<?php

namespace App\ReadModel;

use App\Entity\BuildingDetails;
use App\Monster\Carcasses;
use App\ReadModel\EntityProfile;
use App\Service\BuildingService;

/** What a profile shows of an entity: its effects, its factions, its state. */
final class EntityFacts
{
    /**
     * The effects shown beside the name (card): their icon and what they do.
     *
     * @return list<array{icon: string, title: string}>
     */
    public static function effectIcons(EntityProfile $profile): array
    {
        $effectService = $profile->target->effectService;

        return array_map(static fn (object $effect): array => [
            'icon' => (string) $effectService->getIcon($effect->getName()),
            'title' => (string) $effectService->summary($effect->getName(), $effect->getValue()),
        ], $profile->effects());
    }

    /**
     * Faction crests, public then secret (card): the factions that have one.
     *
     * @return list<array{code: string, icon: string}>
     */
    public static function factionCrests(EntityProfile $profile): array
    {
        $crests = [];
        foreach ($profile->factions() as $faction) {
            if (isset($faction['json']->raFont)) {
                $crests[] = ['code' => (string) $faction['code'], 'icon' => (string) $faction['json']->raFont];
            }
        }

        return $crests;
    }

    /**
     * The state of a building or a lockable thing, as data: its door (open,
     * closed, with what closes it unless by hand), its build state and PV.
     *
     * @return ?array{door: ?string, closure: ?string, state: string}
     */
    public static function status(EntityProfile $profile): ?array
    {
        // Nobody built a carcass: it has none
        if (($profile->details === null && !$profile->isLockable) || (new Carcasses())->isType((string) $profile->target->data->race)) {
            return null;
        }

        $state = '';
        if ($profile->details !== null) {
            $labels = [
                BuildingDetails::STATE_BUILT => 'Construit',
                BuildingDetails::STATE_CONSTRUCTION => 'En construction',
                BuildingDetails::STATE_RUIN => 'Ruine',
            ];
            $state = $labels[$profile->details->getBuildState()] ?? ucfirst($profile->details->getBuildState());

            $progress = (new \App\Service\ConstructionSiteService())->progressOf($profile->id());
            if ($progress !== null) {
                $state .= ' (' . $progress['done'] . '/' . $progress['total'] . ')';
            }
            $state .= ' · ';
        }

        return [
            'door' => $profile->isLockable ? ($profile->closure === null ? 'open' : 'closed') : null,
            'closure' => $profile->isLockable && $profile->closure !== null && $profile->closure !== BuildingService::CLOSED_BY_HAND ? (string) $profile->closure : null,
            'state' => $state . 'PV ' . (int) $profile->pvPct . '%',
        ];
    }
}
