<?php

namespace App\Service;

use App\Service\Map\BoardChanges;
use App\Service\Map\EntityCellService;
use Classes\Db;
use Classes\View;

class AdminPlayerPositionService
{
    /**
     * Direct teleport from the admin sheet: no movement rule applies, but the
     * plan must exist so that a typo cannot create a ghost plan.
     * Without the right, the posted position is ignored whatever it holds.
     *
     * @param object $current {x, y, z, plan} as the sheet shows it
     * @param object $wanted  {x, y, z, plan} as the form posted it
     * @return bool whether the character moved
     */
    public function moveIfAllowed(int $playerId, object $current, object $wanted, bool $allowed): bool
    {
        $changed = $wanted->x !== (int) $current->x
            || $wanted->y !== (int) $current->y
            || $wanted->z !== (int) $current->z
            || $wanted->plan !== (string) $current->plan;
        if (!$allowed || !$changed) {
            return false;
        }

        $db = new Db();
        $known = $db->exe('SELECT 1 FROM coords WHERE plan = ? LIMIT 1', $wanted->plan);
        if (!$known || !$known->num_rows) {
            throw new \RuntimeException("Plan inconnu : « {$wanted->plan} ».");
        }
        $coordsId = View::get_coords_id($wanted);
        if ($coordsId === null) {
            throw new \RuntimeException('Coordonnées invalides.');
        }
        BoardChanges::entity($playerId);
        $db->exe('UPDATE players SET coords_id = ? WHERE id = ?', array($coordsId, $playerId));
        (new EntityCellService())->syncCells($playerId);
        BoardChanges::cell($wanted);

        return true;
    }
}
