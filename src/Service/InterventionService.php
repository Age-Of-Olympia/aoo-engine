<?php

namespace App\Service;

use App\Entity\Action;
use App\Factory\EntityManagerFactory;
use App\Factory\PlayerFactory;
use App\Service\Action\ActionTypeRegistry;
use Classes\Player;
use Doctrine\DBAL\Connection;

final class InterventionService
{
    public static function cancelByProtector(Connection $db, int $id): void
    {
        $db->executeStatement(
            'DELETE pe FROM players_effects pe JOIN effects e ON BINARY pe.name = BINARY e.name
             WHERE pe.source_player_id = ? AND e.intercepts_attacks = 1', [$id]
        );
    }

    /** Après les esquives, une seule substitution par attaque, même si le protecteur est protégé. */
    public static function intercept(Action $action, Player $actor, Player $target, bool $simulation, ?Player $preview): ?Player
    {
        foreach ($target->getEffects() as $carried) {
            $id = $carried->getSourcePlayerId();
            if ($id === null || $id === $target->getId()) {
                continue;
            }
            if (!(new ActionTypeRegistry())->isA($action, 'attack')) {
                return null;
            }
            $name = $carried->getName();
            if (!$target->effectService->getEffectByName($name)?->interceptsAttacks()) {
                continue;
            }
            if ($simulation || $target->isSimulated()) {
                if (!$target->isSimulated() || $preview?->getId() !== $id) {
                    return null;
                }
                $target->end_effect($name);
                return $preview;
            }

            // Une deuxième attaque simultanée ne peut pas consommer la même protection.
            $em = EntityManagerFactory::getEntityManager();
            $db = $em->getConnection();
            if ($db->executeStatement(
                'DELETE FROM players_effects WHERE player_id = ? AND name = ? AND source_player_id = ?',
                [$target->getId(), $name, $id]
            ) !== 1) {
                return null;
            }
            $em->detach($carried);
            if (!$db->fetchOne('SELECT 1 FROM players WHERE id = ? AND coords_id IS NOT NULL', [$id])) {
                return null;
            }
            $protector = $id === $actor->getId() ? $actor : PlayerFactory::legacy($id);
            if ($protector->getCoords()?->plan !== $target->getCoords()?->plan || $protector->getRemaining('pv') < 1) {
                return null;
            }
            return $protector;
        }

        return null;
    }
}
