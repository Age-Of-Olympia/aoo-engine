<?php

namespace App\Service;

use App\Interface\ActorInterface;
use Classes\Db;
use Classes\Player;
use Classes\Item;
use Classes\Log;
use App\Enum\EquipResult;


class InventoryService
{
    /**
     * @param int|null $instanceId instance PRÉCISE à jeter (clic sur une
     *        ligne d'instance — arme usée…) : elle descend au sol avec
     *        son identité via dropAt (entité posée au sol), là où la
     *        pile part en bourse de case (map_items)
     */
    public static function dropItem(Player $player, Item $item, ?int $instanceId = null)
    {
        if ($item->row->cursed) {

            echo '<div id="data">Objet Maudit!</div>';
            exit();
        }

        if ($instanceId !== null) {
            if (!(new ItemInstanceService())->isExemplarOf($instanceId, (int) $player->id, (int) $item->id)) {
                echo '<div id="data">Cet exemplaire ne vous appartient pas.</div>';
                exit();
            }

            try {
                (new ItemInstanceService())->dropAt($instanceId, (int) $player->data->coords_id);
            } catch (\InvalidArgumentException $e) {
                echo '<div id="data">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
                exit();
            }

            $text = $player->data->name . ' a déposé ' . $item->data->name . '.';

            Log::put($player, $player, $text, type: 'use');
            // The bourse marker joins the boards: purge the cached views.
            \App\Service\Map\BoardChanges::cell($player->getCoords());
            return;
        }

        if (!is_numeric($_POST['n']) || (int)$_POST['n'] < 1) {
            echo '<div id="data">Mauvais nombre</div>';
            exit();
        }
        $countToDrop=(int)$_POST['n'];
        $player->drop($item, $countToDrop);
        // The bourse marker joins the boards: purge the cached views.
        \App\Service\Map\BoardChanges::cell($player->getCoords());


        $text = $player->data->name . ' a déposé ' . $item->data->name . ' x' . $countToDrop . '.';

        Log::put($player, $player, $text, type: 'use');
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
     * data-use-kind) ET du refus serveur (useItem) : un clic qui ne fait
     * rien n'existe plus.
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
     * @param int|null $instanceId instance PRÉCISE à équiper (clic sur
     *        une ligne d'instance) — transmis jusqu'à
     *        ItemInstanceService::equipCatalogItem
     */
    public static function useItem(Player $player, Item $item, ?int $instanceId = null, ?bool $clickedEquippedLine = null): void
    {
        /* détail de consommation : visible du seul buveur, via le
         * hiddenText des événements */
        $hiddenText = '';

        if (self::useKind($item) === null) {

            exit('Cet objet ne peut pas être utilisé.');
        }

        $text = $player->data->name . ' a utilisé ' . $item->data->name . '.';


        if (!empty($item->data->emplacement)) {


            $return = $player->equip($item, instanceId: $instanceId, clickedEquippedLine: $clickedEquippedLine, bagGuard: true);

            if ($return == EquipResult::BagFull) {

                exit('<div id="data">Votre sac est plein.</div>');
            }

            if ($return == EquipResult::Equip) {

                if ($player->getRemaining('ae') < 1) {


                    // undo equip
                    $player->equip($item);

                    exit('error ae');
                }

                $text = $player->data->name . ' a équipé ' . $item->data->name . '.';

                $ae = 1;
            } elseif ($return == EquipResult::Unequip) {

                $text = $player->data->name . ' a déséquipé ' . $item->data->name . '.';
            }
        } elseif ($item->data->type == 'consommable') {
            //cas des objets consommables :
            // costs 1 Ac (consumable action)
            if ($player->getRemaining('ac') < 1) {

                exit('error ac');
            }

            $details = self::applyConsumablePayload($player, $item);

            $player->putBonus(array('ac' => -1));

            //on enlève un exemplaire de l'objet
            $item->add_item($player, -1);

            $text = $player->data->name . ' a consommé ' . $item->data->name . '.';
            if (!empty($details)) {

                $hiddenText = 'Effet : ' . implode(', ', $details) . '.';
            }

            //coût en Ae à 0
            $ae = 0;
        }


        // use ae
        if (!empty($ae)) {

            $player->putBonus(array('ae' => -$ae));
        }


        Log::put($player, $player, $text, type: 'use', hiddenText: $hiddenText);
    }

    /**
     * Applique la CHARGE d'un consommable (bonus pv/pm/mvt/a/ae/ac, malus,
     * PR, PF, XP, effets ±) sans toucher au coût ni à la pile — source unique
     * partagée entre le geste d'inventaire (useItem) et l'action
     * générique « consommer » (ApplyConsumableOutcomeInstruction).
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

                            $player->add_effect($effet, $duration, max(1, (int) ($intensities[$effet] ?? 1)));
                            if (!$hidden) {
                                /* les effets cachés (poison…) restent
                                 * muets dans le message de retour */
                                $details[] = 'effet ' . $effet;
                            }
                        }
                    }
                    break;
            }
        }

        return $details;
    }
}
