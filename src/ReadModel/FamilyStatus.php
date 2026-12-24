<?php

namespace App\ReadModel;

use Classes\Player;

/** What one may take from a resource, a plant or a building, as its card says it. */
final class FamilyStatus
{
    /**
     * What this family of entity is good for, as data: a route can be run
     * on; a plant is harvestable as long as it is there, picked from its own
     * cell (no exhausted state: picked in one go, it is gone); a resource is
     * harvestable until exhausted, per the yields of the plan (the search
     * condition's catalogue), and a type without a yield says so, with a
     * link to set it for an admin.
     *
     * @return ?array{label: string, spent: bool, pick: ?string, harvestTypeUrl: ?string}
     */
    public static function of(Player $viewer, Player $target, string $plan, int $x, int $y): ?array
    {
        $badge = static fn (string $label, bool $spent, ?string $pick = null, ?string $harvestTypeUrl = null): array
            => ['label' => $label, 'spent' => $spent, 'pick' => $pick, 'harvestTypeUrl' => $harvestTypeUrl];

        switch ((string) ($target->data->player_type ?? '')) {
            case 'route':
                return $badge('Courir y est possible', false);
            case 'plant':
                $onOwnTile = $x === (int) $viewer->coords->x && $y === (int) $viewer->coords->y;
                return $badge('Récoltable', false, $onOwnTile ? 'here' : 'elsewhere');
            case 'resource':
                $race = (string) ($target->data->race ?? '');
                if (!isset((new \App\Service\Map\HarvestCatalogService())->yieldsFor($plan)[$race])) {
                    return $badge('Rien à récolter', true, null, \App\Service\AdminAuthorizationService::isAdmin()
                        ? '/admin/harvest-types.php?action=edit&name=' . urlencode($race)
                        : null);
                }
                $exhausted = (new \App\Service\Map\ResourceStateService())->isExhausted((int) $target->id);
                return $badge($exhausted ? 'Épuisé' : 'Récoltable', $exhausted);
            default:
                return null;
        }
    }
}
