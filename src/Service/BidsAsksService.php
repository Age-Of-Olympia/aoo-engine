<?php

namespace App\Service;

use App\Exception\RefusalException;
use Classes\Db;
use Classes\Item;
use Classes\Player;
use Classes\Log;

/**
 * Sale offers (bids) and purchase requests (asks). Each gesture succeeds
 * whole or throws a RefusalException, and then nothing has moved.
 */
class BidsAsksService
{
    private Db $db;

    public function __construct()
    {
        $this->db = new Db();
    }

    /** @throws RefusalException with $failure when the gesture breaks for another reason than a rule */
    private function inTransaction(string $failure, callable $gesture): void
    {
        $this->db->beginTransaction();
        try {
            $gesture();
            $this->db->commit();
        } catch (RefusalException $e) {
            $this->db->rollBack();
            throw $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            error_log('[BidsAsksService] ' . $e);
            throw new RefusalException($failure, 0, $e);
        }
    }

    /** The contract, locked: nobody buys from it or cancels it until the transaction ends. */
    private function lockContract(string $type, int $id): ?object
    {
        return $this->db->exe('SELECT * FROM items_' . $type . ' WHERE id = ? FOR UPDATE', [$id])->fetch_object() ?: null;
    }

    public function Cancel(string $type, int $id, $player): string
    {
        $this->inTransaction("Erreur lors de l'annulation", function () use ($type, $id, $player): void {
            $row = $this->lockContract($type, $id);
            if ($row === null || (int) $row->player_id !== (int) $player->id) {
                throw new RefusalException('Aucun contrat trouvé.');
            }

            if ($type == 'bids') {
                $this->returnToBag($row, $player);
            } else {
                // The gold held for the request comes back
                Item::get_item_by_name(GoldService::ITEM, checked: true)->add_item($player, $row->stock * $row->price, bank: false);
            }

            $this->db->delete('items_' . $type, ['id' => $id]);
        });

        return $type == 'asks' ? "La demande a été annulée." : "L'offre a été annulée.";
    }

    /**
     * An exemplar comes back by changing place: crediting a stack instead
     * would make a blank unit and leave the exemplar on sale forever.
     */
    private function returnToBag(object $offer, Player $player): void
    {
        if (!empty($offer->instance_id)) {
            try {
                (new ItemInstanceService())->releaseFromMarket((int) $offer->instance_id, (int) $player->id);
            } catch (\InvalidArgumentException $e) {
                throw new RefusalException($e->getMessage(), 0, $e);
            }

            return;
        }

        $item = new Item($offer->item_id, row: false, checked: true);
        $bag = new ContainerService();
        if ($bag->stackNeedsRoom((int) $player->id, (int) $item->id) && !$bag->hasRoomForALine((int) $player->id)) {
            throw new RefusalException('Votre sac est plein.');
        }
        if (!$item->add_item($player, $offer->stock, bank: false)) {
            throw new RefusalException('Erreur lors du retour des objets dans le sac');
        }
    }

    /**
     * @param int|null $instanceId exemplaire individualisé mis en vente.
     *        L'offre porte alors une RÉFÉRENCE : l'usure et le nom
     *        restent sur item_instances, rien n'est recopié. Réservé aux
     *        offres de vente — une demande d'achat n'entiercit que de
     *        l'or et porte un objet de catalogue.
     */
    public function Create(string $type, int $itemId, int $price, int $quantity, $player, ?int $instanceId = null, int $minCondition = 0): string
    {
        $item = new Item($itemId, row: false, checked: true);
        $item->get_data();

        if ($instanceId !== null && $type !== 'bids') {
            throw new RefusalException("Un exemplaire ne peut être mis qu'en vente.");
        }
        if ($instanceId !== null && !(new ItemInstanceService())->isExemplarOf($instanceId, (int) $player->id, (int) $item->id)) {
            throw new RefusalException('Cet exemplaire ne vous appartient pas.');
        }

        /* Un exemplaire est unique : la quantité n'a pas de sens, et
         * l'accepter ouvrirait une duplication (une offre « x3 »
         * pointant un seul objet). Le client l'impose déjà, le serveur
         * ne s'y fie pas. */
        if ($instanceId !== null) {
            $quantity = 1;
        }

        if (!empty($item->data->forbid->market)) {
            throw new RefusalException("Impossible de créer un contrat sur cet objet");
        }

        if ($price < 1) {
            $auditService = new AuditService();
            $auditService->addAuditLog("Tentative de triche bids/asks");
            throw new RefusalException("Prix invalide");
        }

        if ($quantity < 1) {
            $auditService = new AuditService();
            $auditService->addAuditLog("Tentative de triche bids/asks");
            throw new RefusalException("Quantité invalide");
        }
        $this->inTransaction("Erreur lors de la création de l'offre/demande", function () use ($type, $item, $price, $quantity, $player, $instanceId, $minCondition): void {
            $values = array(
                'item_id' => $item->id,
                'player_id' => $player->id,
                'n' => $quantity,
                'price' => $price,
                'stock' => $quantity
            );

            if ($type == 'bids') {

                /* Exemplaire : on ne débite AUCUNE pile — c'était le
                 * bug. add_item garde strictement sur la pile, si bien
                 * qu'un vendeur possédant aussi une pile du même objet
                 * la voyait débitée à la place de l'exemplaire cliqué :
                 * son arme usée restait au coffre et une unité vierge
                 * partait au marché, sans message. L'exemplaire change
                 * ici d'emplacement, pas de propriétaire. */
                if ($instanceId !== null) {

                    $instanceService = new ItemInstanceService();

                    try {
                        $instanceService->escrowForMarket($instanceId, (int) $player->id);
                    } catch (\InvalidArgumentException $e) {
                        throw new RefusalException($e->getMessage(), 0, $e);
                    }

                    $values['instance_id'] = $instanceId;
                    $this->db->insert('items_bids', $values);

                    $label = $instanceService->describe($instanceId);
                    Log::put($player, $player, "Vous avez mis en vente un objet",
                        "hidden_action", "{$label} à {$price} Or.", time());
                } elseif ($item->add_item($player, -$quantity, bank: false)) {
                    $this->db->insert('items_bids', $values);
                    $logTime = time();
                    $targetLog = "Vous avez mis en vente des objets";
                    $objects = "{$quantity} {$item->row->name} à {$price} Or l'unité.";
                    Log::put($player, $player, $targetLog, "hidden_action", $objects, $logTime);
                } else {
                    throw new RefusalException("Vous ne possédez pas assez d'objets dans votre inventaire");
                }
            }

            if ($type == 'asks') {
                $total = $quantity * $price;

                /* L'acheteur bloque son or À L'AVANCE : il doit pouvoir
                 * dire quel état il accepte, sinon il paie sans savoir
                 * ce qu'on lui livrera. Un palier inconnu vaut « aucune
                 * contrainte » plutôt que d'échouer — l'ancien client
                 * n'envoie rien. */
                $values['min_durability_pct'] =
                    isset(\App\Service\ItemInstanceService::CONDITION_LEVELS[$minCondition])
                        ? $minCondition
                        : 0;

                //remove money to "block" it
                $gold = Item::get_item_by_name(GoldService::ITEM, checked: true);
                if ($gold->add_item($player, -$total, bank: false)) {
                    $this->db->insert('items_asks', $values);
                    $logTime = time();
                    $targetLog = "Vous avez créé une demande d'Achat";
                    $objects = "{$quantity} {$item->row->name} à {$price} Or l'unité.";
                    Log::put($player, $player, $targetLog, "hidden_action", $objects, $logTime);
                } else {
                    throw new RefusalException("Vous ne possédez pas assez d'Or pour acheter {$quantity} {$item->row->name}.");
                }
            }
        });

        return "L'offre/demande a été créée.";
    }

    /**
     * @param int|null $instanceId exemplaire que le VENDEUR livre pour
     *        satisfaire une demande d'achat. Une demande n'entiercit que
     *        de l'or : l'exemplaire va donc directement du sac du
     *        vendeur à la banque de l'acheteur, sans étape intermédiaire.
     */
    public function Accept(string $type, int $id, int $quantity, $player, ?int $instanceId = null): string
    {
         if ($quantity < 1) {
                $auditService = new AuditService();
                $auditService->addAuditLog("Tentative de triche bids/asks");
                throw new RefusalException("Quantité invalide");
            }
        $this->inTransaction("Erreur lors de l'acceptation", function () use ($type, $id, $quantity, $player, $instanceId): void {

            $row = $this->lockContract($type, $id);
            if ($row === null) {
                throw new RefusalException("Aucun contrat trouvé.");
            }

            /* Un exemplaire ne s'achète pas par lots : l'offre part en
             * entier ou pas du tout. */
            if (!empty($row->instance_id)) {
                $quantity = 1;
            }

            if ($quantity > $row->stock) {
                throw new RefusalException("Erreur de stock");
            }
            if($row->price < 1) {
                throw new RefusalException("Prix invalide");
            }
            // total cost
            $total = $quantity * $row->price;

            if ($type == 'asks') {
                // player sells item to target and receives gold

                $target = new Player($row->player_id);

                $item = new Item($row->item_id, row: false, checked: true);

                /* Livraison d'un EXEMPLAIRE : une demande n'entiercit
                 * que de l'or, il n'y a donc pas de séquestre à
                 * dénouer — l'objet passe du sac du vendeur à la
                 * banque de l'acheteur, et c'est son propriétaire qui
                 * change. Le seuil d'état est vérifié ICI : le client
                 * ne propose que des exemplaires éligibles, mais un
                 * POST se forge. */
                if ($instanceId !== null) {

                    $quantity = 1;
                    $total = $row->price;

                    $instanceService = new ItemInstanceService();
                    $state = (new Db())->exe(
                        'SELECT ' . ItemInstanceService::WEAR_SELECT . '
                           FROM item_instances i
                           JOIN items it ON it.id = i.item_id
                           ' . ItemInstanceService::WEAR_JOIN . '
                         JOIN players e ON e.id = i.entity_id
                         WHERE i.id = ? AND e.holder_id = ? AND i.item_id = ? AND i.destroyed = 0',
                        array($instanceId, $player->id, $row->item_id)
                    )->fetch_object();

                    if ($state === null) {
                        throw new RefusalException("Cet exemplaire ne vous appartient pas.");
                    }

                    if (!ItemInstanceService::meetsCondition(
                        (int) $state->durability,
                        (int) $state->durability_max,
                        (int) ($row->min_durability_pct ?? 0)
                    )) {
                        throw new RefusalException("Cet exemplaire est trop abîmé pour cette demande.");
                    }

                    $label = $instanceService->describe($instanceId);

                    try {
                        $instanceService->deliverEscrow(
                            $instanceId,
                            (int) $player->id,
                            (int) $target->id,
                            ItemInstanceService::LOCATION_INVENTORY,
                            ItemInstanceService::LOCATION_BANK
                        );
                    } catch (\InvalidArgumentException $e) {
                        throw new RefusalException($e->getMessage(), 0, $e);
                    }

                    $gold = Item::get_item_by_name(GoldService::ITEM, checked: true);
                    $gold->add_item($player, $total, bank: false);

                    $logTime = time();
                    Log::put($player, $player, "Vous avez vendu un objet.",
                        "hidden_action", "{$label} à {$row->price} Or.", $logTime);
                    Log::put($target, $target, "Un objet que vous demandiez vous a été vendu.",
                        "hidden_action", "{$label} à {$row->price} Or.", $logTime);
                } else {

                    // transfer item to target bank
                    if (!$item->give_item($player, $target, $quantity, fromBank:false, toBank: true)) {
                        throw new RefusalException("Vous n'avez pas assez de cet objet dans l'inventaire.");
                    }

                    // transfer gold to player inv from market
                    $gold = Item::get_item_by_name(GoldService::ITEM, checked: true);
                    $gold->add_item($player, $total, bank: false);

                    $logTime = time();
                    $targetLog = "Vous avez vendus des objets.";
                    $objects = "{$quantity} {$item->row->name} à {$row->price} Or l'unité.";
                    Log::put($player, $player, $targetLog, "hidden_action", $objects, $logTime);

                    $targetLog = "Des objets que vous demandez vous ont été vendus.";
                    $objects = "{$quantity} {$item->row->name} à {$row->price} Or l'unité.";
                    Log::put($target, $target, $targetLog, "hidden_action", $objects, $logTime);
                }

            } elseif ($type == 'bids') {
                // player buys item from target and send gold

                // The purchase goes to the bag: check the room before any gold moves
                $bag = new ContainerService();
                $needsLine = !empty($row->instance_id) || $bag->stackNeedsRoom((int) $player->id, (int) $row->item_id);
                if ($needsLine && !$bag->hasRoomForALine((int) $player->id)) {
                    throw new RefusalException('Votre sac est plein.');
                }

                // transfer gold to target bank
                $target = new Player($row->player_id);
                $gold = Item::get_item_by_name(GoldService::ITEM, checked: true);

                if (!$gold->give_item($player, $target, $total, fromBank:false, toBank: true)) {
                    throw new RefusalException("Pas assez d'Or.");
                }

                // transfer item from market to player bag
                $item = new Item($row->item_id, row: false, checked: true);

                /* Exemplaire : c'est le SEUL geste du cycle où
                 * l'exemplaire change de propriétaire. Transfert
                 * conditionnel et atomique — deux acheteurs simultanés,
                 * un seul l'emporte, l'autre lève. Sans ça on livrerait
                 * deux fois un objet qui n'existe qu'en un exemplaire. */
                if (!empty($row->instance_id)) {

                    $instanceService = new ItemInstanceService();
                    $label = $instanceService->describe((int) $row->instance_id);

                    try {
                        $instanceService->deliverEscrow(
                            (int) $row->instance_id,
                            (int) $target->id,
                            (int) $player->id,
                            ItemInstanceService::LOCATION_MARKET,
                            ItemInstanceService::LOCATION_INVENTORY
                        );
                    } catch (\InvalidArgumentException $e) {
                        throw new RefusalException($e->getMessage(), 0, $e);
                    }

                    $logTime = time();
                    Log::put($player, $player, "Vous avez acheté un objet.",
                        "hidden_action", "{$label} à {$row->price} Or.", $logTime);
                    Log::put($target, $target, "Un objet que vous vendiez vous a été acheté.",
                        "hidden_action", "{$label} à {$row->price} Or.", $logTime);
                } else {

                    if (!$item->add_item($player, $quantity, bank: false)) {
                        throw new RefusalException("Erreur lors du transfert de l'objet vers le sac.");
                    }
                    $logTime = time();
                    $targetLog = "Vous avez acheté des objets.";
                    $objects = "{$quantity} {$item->row->name} à {$row->price} Or l'unité.";
                    Log::put($player, $player, $targetLog, "hidden_action", $objects, $logTime);

                    $targetLog = "Des objets que vous vendez vous ont été achetés.";
                    $objects = "{$quantity} {$item->row->name} à {$row->price} Or l'unité.";
                    Log::put($target, $target, $targetLog, "hidden_action", $objects, $logTime);
                }
            }


            $sql = 'UPDATE items_' . $type . ' SET stock = stock - ? WHERE id=?';

            $this->db->exe($sql, array($quantity, $row->id));


            /* Purge SCOPÉE à l'offre réglée. Le DELETE portait sur
             * « stock = 0 » sans autre critère : il balayait les
             * contrats épuisés de TOUS les joueurs, y compris ceux
             * qu'une autre transaction venait de vider. Anodin sur des
             * piles, destructeur dès qu'un exemplaire y transite — sa
             * ligne d'offre est la seule trace de son séquestre. */
            $this->db->exe(
                'DELETE FROM items_' . $type . ' WHERE id = ? AND stock <= 0',
                array($row->id)
            );
        });

        return "L'offre a été acceptée.";
    }
}
