<?php

namespace App\Service;

use App\Action\DeathReport;
use App\Enum\EntityCategory;
use App\Discovery\CreatureBook;
use App\Monster\MonsterLife;
use App\ReadModel\Matricule;
use Classes\Db;
use Classes\Player;
use Classes\Log;


class PlayerService
{
    private Db $db;
    private int $playerId;
    private $playerCache = [];

    public function __construct(int $playerId)
    {
        $this->playerId = $playerId;
        $this->db = new Db();
    }

    /**
     * The one definition of the "inactive" cutoff: no login within INACTIVE_TIME.
     * Static so roster/list code can reuse it without constructing a
     * PlayerService (whose id it does not need). The instance method below
     * delegates here for the existing entity/service callers.
     */
    public static function isInactiveSince(int $lastLoginTime): bool
    {
        return $lastLoginTime < time() - INACTIVE_TIME;
    }

    /**
     * Helper function to calculate if a login time is considered inactive
     * @param int $lastLoginTime The last login time to check
     * @return bool True if inactive, false otherwise
     */
    public function isInactive(int $lastLoginTime): bool
    {
        return self::isInactiveSince($lastLoginTime);
    }

    /** @return list<array{label: string, value: int, name: string}> */
    public function searchNonAnonymePlayer(string $searchKey): array
    {
        
        $sql = 'select players.id, players.display_id, players.name, coalesce(races.label, players.race) as race
                from players
                left JOIN players_options on players_options.player_id=players.id and players_options.name = "anonymeMode"
                left JOIN races on CONVERT(races.name USING utf8mb4) = CONVERT(players.race USING utf8mb4)
                where players.name like ?
                and players_options.player_id is null
                and players.player_type IN (' . EntityCategory::addressableSql() . ')
                order by players.name, players.id
                ';

        $res = $this->db->exe($sql, '%'.$searchKey.'%');
        $list= array();

        // jQuery UI autocomplete items: label is shown, value (the id) tells homonyms apart.
        while($row = $res->fetch_object()){
            $list[] = [
                'label' => $row->name . ' (' . $row->race . ', mat. ' . Matricule::forIds((int) $row->id, (int) $row->display_id ?: (int) $row->id) . ')',
                'value' => (int) $row->id,
                'name'  => $row->name,
            ];
        }
        return $list;
    }

    public function GetPlayer($id, bool $readCache=true, bool $writeCache=true)
    {
        if($readCache && isset($this->playerCache[$id])){
            return $this->playerCache[$id];
        }
        $result = new Player($id);

        if($writeCache){
            $this->playerCache[$id] = $result;
        }

        return $result;
    }

    public function updateLastActionTime(): void {
        (new TurnService())->touchLastAction($this->playerId);
    }

    /**
     * A character killed with no killer — the ground they walk on, or an
     * effect they landed on themselves: no XP to share and no kill counted;
     * the log, the XP loss and the trip to the enfers are the same.
     * $cause completes « a succombé … » (« aux éléments », « à ses propres effets »).
     */
    public static function processSelfDeath(Player $player, string $cause): void
    {
        if ($player->getRemaining('pv') > 0) {
            return;
        }

        Log::put($player, $player, $player->data->name . ' a succombé ' . $cause . '.', type: "kill", hiddenText: '', logTime: time());

        if (MonsterLife::isMonster((int) $player->id)) {
            (new MonsterLife())->die($player);

            return;
        }

        $rank = (int) $player->data->rank;
        $player->put_xp(-DEATH_XP * $rank);
        $player->death($rank);
    }

    public static function ProcessTargetDeath(Player $player, Player $target): DeathReport
    {
        if ($target->getRemaining('pv') > 0) {
            throw new \LogicException('error not dead');
        }

        // Une structure ne meurt pas comme un personnage : pas de partage
        // d'XP (elle n'en porte pas), pas de compteurs de kills, pas d'âme.
        // Branche destruction du plan bâtiments (§4.7) — via EntityCategory
        // pour couvrir TOUTE la branche structure (building ET unique).
        if (EntityCategory::fromPlayerType($target->getPlayerType()) === EntityCategory::Structure) {
            self::processStructureDestruction($player, $target);

            return new DeathReport(DeathReport::DESTROYED);
        }


        $timestamp = time();
        $text = $player->data->name . ' a tué ' . $target->data->name . '.';

        Log::put($player, $target, $text, type: "kill", hiddenText: '', logTime: $timestamp);

        $text = $target->data->name . ' a été tué par ' . $player->data->name . '.';

        Log::put($target, $player, $text, type: "kill", hiddenText: '', logTime: $timestamp);

        $distributedXp = $target->distribute_xp();
        $xpGains = [];

        foreach ($distributedXp as $k => $e) {
            if ($k == 'xp_to_distribute') {
                continue;
            }
            if ($k == 'remaining_xp') {
                $xpGains[] = ['name' => (string) $player->data->name, 'xp' => (int) $e, 'bonus' => true];
                $player->put_xp($e);
                continue;
            }
            if (is_numeric($k)) {
                $assistant = new Player($k);
                $assistant->get_data();
                $assistant->put_xp($e);
                $assist = ($assistant->id == $player->id) ? 0 : 1;
                $assistant->put_kill($target, $e, $assist, ($target->data->isInactive ? 1 : 0));
                $xpGains[] = ['name' => (string) $assistant->data->name, 'xp' => (int) $e, 'bonus' => false];
            }
        }
        $target->refresh_kills(); //clear html cache pour le tué 

        $loot = null;
        if (MonsterLife::isMonster((int) $target->id)) {
            $spoils = (new MonsterLife())->die($target, $player);
            $loot = $spoils?->sentence();
            if ($loot !== null) {
                Log::put($player, $player, $loot, type: 'loot');
            }
            // Everyone who took part knows it better now
            foreach (array_unique([(int) $player->id, ...array_filter(array_keys($distributedXp), is_int(...))]) as $hunterId) {
                (new CreatureBook())->kill($hunterId, (string) $target->data->race, $spoils?->items() ?? []);
            }
        } else {
            //Retrait de 10xRang XP/PI au personnage tué (param dans constants.php)
            $rank = (int) $target->data->rank;
            $target->put_xp(-DEATH_XP * $rank);

            $target->death($rank);
        }

        return new DeathReport(
            DeathReport::KILLED,
            (int) $distributedXp['xp_to_distribute'],
            (bool) $target->data->isInactive,
            $xpGains,
            $loot,
        );
    }

    /**
     * Branche destruction du chemin de mort pour les structures.
     *
     * Journalise la destruction des deux côtés puis :
     * - bâtiment : il DISPARAÎT du plateau (BuildingService::vanish) —
     *   pas d'enfers, la ligne players est remisée hors-plateau pour que
     *   les événements restent vrais et que l'id ne soit pas recyclé ;
     * - objet unique : l'entité disparaît et l'instance enveloppée tombe
     *   BRISÉE au sol (bourse) — cohérent avec les deux états de la carte
     *   et réparable un jour.
     * Le butin de matériaux est la question ouverte n°4 du plan ; il se
     * greffera ici sans retoucher le chemin de mort des personnages.
     */
    private static function processStructureDestruction(Player $player, Player $target): void
    {
        $timestamp = time();

        /* Un exemplaire POSÉ ne disparaît pas : il tombe brisé sur sa case et
         * garde sa ligne. Les objets uniques d'animateur suivent le même
         * chemin tant qu'ils enveloppent un exemplaire. */
        if ($target->getPlayerType() === \App\Service\ItemInstanceService::ENTITY_TYPE) {
            // L'entité disparaît (sa ligne players et ses logs avec) : on
            // détruit d'abord, puis on journalise côté attaquant seulement
            // — un log ciblant la ligne supprimée violerait la FK.
            (new PlacedExemplarService())->destroyToGround($target->id);

            $text = $player->data->name . ' a détruit ' . $target->data->name . '.';
            Log::put($player, $player, $text, type: "kill", hiddenText: '', logTime: $timestamp);
        } else {
            $text = $player->data->name . ' a détruit ' . $target->data->name . '.';
            Log::put($player, $target, $text, type: "kill", hiddenText: '', logTime: $timestamp);

            $text = $target->data->name . ' a été détruit par ' . $player->data->name . '.';
            Log::put($target, $player, $text, type: "kill", hiddenText: '', logTime: $timestamp);

            /* Type/plan/faction BEFORE vanish: the row is shelved off the
             * board (coords gone). The type's behavior fires AFTER, so it
             * sees the world without the destroyed building. */
            $lifecycle = (new BuildingLifecycleRegistry())->of((string) $target->data->race);
            $goCoords = $lifecycle !== null ? $target->getCoords() : null;
            $faction = (string) ($target->data->faction ?? '');

            (new BuildingService())->vanish($target->id);

            if ($lifecycle !== null && $goCoords !== null) {
                $lifecycle->fell((int) $target->id, (string) $goCoords->plan, $faction);
            }
        }
    }

    public function playerUpdateVisible($value): void
    {
        $sql = '
            UPDATE
            players
            SET
            visible = ?
            WHERE
            id = ?
            ';

        $this->db->exe($sql, array($value, $this->playerId));
    }
}
