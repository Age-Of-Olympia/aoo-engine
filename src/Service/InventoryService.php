<?php

namespace App\Service;

use App\Exception\RefusalException;
use App\Interface\ActorInterface;
use Classes\Player;
use Classes\Item;
use Classes\Log;


class InventoryService
{
    /**
     * Puts an item down on the player's tile: $n units of a stack, or the
     * precise exemplar clicked, which keeps its identity on the ground.
     *
     * @throws RefusalException
     */
    public static function dropItem(Player $player, Item $item, int $n, ?int $instanceId = null): void
    {
        if ($item->row->cursed) {
            throw new RefusalException('Objet Maudit!');
        }

        $name = $item->data->name;
        if ($instanceId !== null) {
            $exemplars = new ItemInstanceService();
            if (!$exemplars->isExemplarOf($instanceId, (int) $player->id, (int) $item->id)) {
                throw new RefusalException('Cet exemplaire ne vous appartient pas.');
            }
            try {
                $exemplars->dropAt($instanceId, (int) $player->data->coords_id);
            } catch (\InvalidArgumentException $e) {
                throw new RefusalException($e->getMessage(), 0, $e);
            }
        } else {
            if ($n < 1 || $n > $item->get_n($player, includeInstances: false)) {
                throw new RefusalException('Mauvais nombre');
            }
            $player->drop($item, $n);
            $name .= ' x' . $n;
        }

        Log::put($player, $player, $player->data->name . ' a déposé ' . $name . '.', type: 'use');
        // The bourse marker joins the boards: purge the cached views.
        \App\Service\Map\BoardChanges::cell($player->getCoords());
    }

    /** Un « Utiliser » peut équiper ou consommer. */
    public const USE_EQUIP = 'equip';
    public const USE_CONSUME = 'consume';

    /** Numeric keys applyConsumablePayload acts on — keep both in sync. */
    private const PAYLOAD_KEYS = ['pv', 'pm', 'mvt', 'a', 'ae', 'ac', 'malus', 'pr', 'pf', 'xp'];

    /**
     * Ce que « Utiliser » ferait pour cet objet — null quand RIEN : un
     * consommable sans aucun bonus, tout objet sans usage. Source unique
     * du bouton (grisé, print_inventory et inventUi.js via
     * data-use-kind) ET du refus serveur (ItemPickCondition) : un clic
     * qui ne fait rien n'existe plus.
     */
    public static function useKind(Item $item): ?string
    {
        if (!empty($item->data->emplacement)) {
            return self::USE_EQUIP;
        }
        if (($item->data->type ?? '') === 'consommable' && self::hasConsumablePayload($item->data)) {
            return self::USE_CONSUME;
        }

        return null;
    }

    /** Au moins un bonus/effet que la consommation appliquerait. */
    private static function hasConsumablePayload(object $data): bool
    {
        foreach (self::PAYLOAD_KEYS as $key) {
            if (!empty($data->$key)) {
                return true;
            }
        }

        return !empty($data->effet);
    }

    /**
     * Applique la CHARGE d'un consommable (bonus pv/pm/mvt/a/ae/ac, malus,
     * PR, PF, XP, effets ±) sans toucher au coût ni à la pile : l'action
     * générique « consommer » (ApplyConsumableOutcomeInstruction) s'en charge.
     *
     * @return list<string> détail lisible de chaque effet appliqué
     *                      (les effets cachés — poison… — restent muets)
     */
    public static function applyConsumablePayload(ActorInterface $player, Item $item): array
    {
        $details = [];

        foreach ($item->data as $bonus => $qte) {

            switch ($bonus) {
                case "pv":
                case "pm":
                case "mvt":
                case "a":
                case "ae":
                case "ac":
                    /* les colonnes à 0 (la fiche item les porte toutes)
                     * ne font rien : ni bonus, ni ligne de message */
                    if ((int) $qte === 0) {
                        break;
                    }
                    $player->putBonus([$bonus => $qte]);
                    $details[] = sprintf('%+d %s', $qte, in_array($bonus, ['ae', 'ac'], true) ? ucfirst($bonus) : strtoupper($bonus));
                    break;

                case "malus":
                    if ((int) $qte === 0) {
                        break;
                    }
                    $player->put_malus($qte);
                    $details[] = sprintf('%+d malus', $qte);
                    break;

                case "pr":
                    if ((int) $qte === 0) {
                        break;
                    }
                    (new ReputationService())->add((int) $player->id, (float) $qte);
                    $player->refresh_data();
                    $details[] = sprintf('%+d PR', $qte);
                    break;

                case "pf":
                    if ((int) $qte === 0) {
                        break;
                    }
                    $player->put_pf($qte);
                    $details[] = sprintf('%+d PF', $qte);
                    break;

                // put_xp grants the matching PI, capped for the season
                case "xp":
                    if ((int) $qte === 0) {
                        break;
                    }
                    $player->put_xp((int) $qte);
                    $details[] = sprintf('%+d XP', $qte);
                    break;

                case "effet":
                    /* Durations, when the item carries them, sit beside the
                       names in `effetDuree` — a name-keyed map, so an entry
                       without one keeps the historical default below. */
                    $durations = (array) ($item->data->effetDuree ?? []);
                    $intensities = (array) ($item->data->effetIntensite ?? []);
                    $degressiveEffects = (array) ($item->data->effetDegressif ?? []);
                    //dans le json de l'objet, les effet sont dans un tableau du type ["-sang","poison"]
                    foreach ($qte as $effet) {
                        //supression d'un effet
                        if (str_starts_with($effet, '-')) {

                            $player->end_effect(str_replace("-", "", $effet));
                            $details[] = 'dissipe ' . str_replace("-", "", $effet);
                        }
                        //ajout d'un effet
                        else {
                            $hidden = $player->effectService->isHidden($effet)
                                || $effet == "poison" || $effet == "poison_magique";

                            /* Les effets cachés (poison…) ne s'éteignent pas
                             * d'eux-mêmes : il faut être soigné. Avec les
                             * durées en tours, zéro veut dire « terminé » —
                             * l'infini est explicite. C'est le défaut : une
                             * durée réglée sur l'objet le remplace. */
                            $duration = array_key_exists($effet, $durations)
                                ? (int) $durations[$effet]
                                : ($hidden ? PlayerEffectService::DURATION_INFINITE : 1);

                            $player->add_effect($effet, $duration, max(1, (int) ($intensities[$effet] ?? 1)), false, (bool) ($degressiveEffects[$effet] ?? false));
                            if (!$hidden) {
                                /* les effets cachés (poison…) restent
                                 * muets dans le message de retour */
                                $label = $player->effectService->getEffectByName($effet)?->getLabel() ?: $effet;
                                $details[] = 'effet ' . $label;
                            }
                        }
                    }
                    break;
            }
        }

        return $details;
    }
}
