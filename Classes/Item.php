<?php
namespace Classes;

use App\Interface\ActorInterface;
use App\Service\RecipeService;
use Exception;

class Item{

    /**
     * Types d'objets à comportement câblé (items.type) — source unique
     * des littéraux, revue DRY 2026-07-18 :
     * - TYPE_CONSTRUCTIBLE : se construit DEPUIS L'INVENTAIRE en vraie
     *   entité bâtiment (action générique construire, choix de case).
     * - TYPE_QUETE : objet de quête (carte, clef, relique…) — AUCUNE
     *   mécanique câblée : ni équipable ni consommable, il tombe sur le
     *   « sans usage direct » de l'inventaire. Un objet scénarisé qui se
     *   porte (dague de sarx…) reste un equipement.
     */
    public const TYPE_CONSTRUCTIBLE = 'constructible';
    public const TYPE_QUETE = 'quete';

    /**
     * Groupes de colonnes du catalogue items — sources uniques (revue
     * ménage n°2) : l'admin (formulaire + save), le seeder et les
     * bundles dérivent d'ICI, jamais de listes littérales.
     */
    public const SPECIAL_KEYS = [
        'esquive', 'pr', 'pf', 'malus', 'spellMalus', 'fixedF', 'mDamage',
        'demolition', 'lootChance', 'grow_rate', 'xp',
    ];
    public const FLAG_KEYS = ['cursed', 'vorpal', 'is_bankable', 'is_deprecated', 'vanish_on_break', 'fragile', 'magique', 'lockable', 'blocks_passage', 'blocks_projectiles', 'off_limit'];
    /**
     * The events the PER-TURN engine still covers. `attack` and `defense`
     * left it: striking and taking a hit now wear immediately, by the
     * WearService rules, without the catalogue having to ask for them.
     */
    public const WEAR_TRIGGERS = ['move', 'usage', 'fire'];
    public const JSON_COLUMNS = ['add_effects', 'forbid', 'extra'];

    public $id;
    public $row;
    public $data;

    /** Memo of the catalog recipe resolved for this object (name => count). */
    private ?array $recipeFromCatalog = null;

    function __construct($itemId, $row=false,$checked=false){


        $this->id = $itemId;

        if(!$row){

            $db = new Db();

            $res = $db->get_single('items', $this->id);

            $row = $res->fetch_object();

        }

        if($checked && $row==null)
        {
            ExitError("Item not found");
        }

        $this->row = $row;
    }


    /* A broken exemplar stays worn but no longer works as an item:
     * no caracs, no weapon type. Stacks have no durability, never broken. */
    public function isBroken(): bool
    {
        return isset($this->row->durability)
            && \App\Service\ItemInstanceService::isBroken((int) $this->row->durability);
    }

    public function get_data(){


        /* Stats in the columns (stats_in_db): the data object is rebuilt
         * from them, in the sparse shape of the old JSON files (zero/empty
         * keys absent, consumers test with !empty/isset); `extra` is merged
         * verbatim. A row without that flag is served as-is. */
        $itemJson = !empty($this->row->stats_in_db) ? $this->buildDataFromRow() : null;

        if(!$itemJson){

            $itemJson = clone $this->row;
            $itemJson->price ??= 1;
            $itemJson->text ??= "Description de l'objet.";
        }


        // magique is a flag column, absent from buildDataFromRow and from the
        // frozen JSON copies: surfaced here so get_item_carac sees it.
        if (!empty($this->row->magique)) {
            $itemJson->magique = 1;
        }

        $itemJson->img = (!empty($itemJson->img)) ? $itemJson->img : 'img/items/'. $this->row->name .'.webp';

        $itemJson->mini = (!empty($itemJson->mini)) ? $itemJson->mini : 'img/items/'. $this->row->name .'_mini.webp';

        $itemJson->name = ucfirst($itemJson->name);


        $this->data = $itemJson;

        return $itemJson;
    }


    /**
     * Reconstruit l'objet data depuis les colonnes de la table items
     * (stats_in_db = 1), au format éparse des JSON historiques : les
     * scalaires vides/à zéro ne sont pas émis, les colonnes JSON
     * (munitions, add_effects, forbid) sont décodées, `extra` est
     * fusionné verbatim (garantie sans-perte du seed).
     */
    private function buildDataFromRow(): object {

        $data = (object) array(
            'id' => (int) $this->row->id,
            // The name players read; '' falls back to the technical name (ucfirst by get_data).
            'name' => trim((string) ($this->row->label ?? '')) !== '' ? $this->row->label : $this->row->name,
            'private' => (int) $this->row->private,
            'price' => (int) $this->row->price,
            'text' => (string) ($this->row->text ?? ''),
        );

        foreach (\App\Service\ItemStatsSeeder::SCALAR_KEYS as $key) {
            if ($key === 'text' || $key === 'price') {
                continue;
            }
            $value = $this->row->$key ?? null;
            if ($value === null || $value === '' || (is_numeric($value) && (int) $value === 0)) {
                continue;
            }
            $data->$key = is_numeric($value) ? (int) $value : $value;
        }

        foreach (['munitions' => 'munitions', 'add_effects' => 'addEffects', 'forbid' => 'forbid'] as $column => $key) {
            if (!empty($this->row->$column)) {
                $decoded = json_decode((string) $this->row->$column);
                if ($decoded !== null) {
                    $data->$key = $decoded;
                }
            }
        }

        if (!empty($this->row->extra)) {
            $extra = json_decode((string) $this->row->extra);
            if (is_object($extra)) {
                foreach (get_object_vars($extra) as $key => $value) {
                    $data->$key = $value;
                }
            }
        }

        return $data;
    }


    public function add_item($player, int $n, bool $bank=false):bool {
        if(!is_numeric($n) || $n == 0){
            exit('error n '. $n);
        }

        $bankSuffix = ($bank === true) ? '_bank' : '';

        if (is_numeric($player)) {
            $player = new Player($player);
        }

        if ($n < 0) {
            // Garde STRICTEMENT sur la pile : add_item ne sait décrémenter
            // que des piles, compter les instances ouvrirait une duplication.
            $available = $this->get_n($player, $bank, includeInstances: false);
            if ($available + $n < 0) {
                return false;
            }
        }

        $db = new Db();
        $db->start_transaction('add_item');

        $sql = '
        INSERT INTO players_items' . $bankSuffix . '
        (player_id, item_id, n)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE
        n = n + VALUES(n);
        ';

        $db->exe($sql, array($player->id, $this->id, $n));

        if ($n < 0) {
            // Bag rows only: the walls (slot fabric) are not the bag's to purge.
            $sql = '
            DELETE FROM players_items' . $bankSuffix . '
            WHERE player_id = ? AND n <= 0' . ($bankSuffix === '' ? ' AND slot = \'\'' : '') . '
            ';
            $db->exe($sql, $player->id);
        }

        $db->commit_transaction('add_item');

        return true;
    }


    /**
     * @param bool $includeInstances compter aussi les objets
     *        individualisés (défaut). Les MUTATEURS de piles (add_item,
     *        coûts consommés) doivent passer false : leur garde porte sur
     *        ce qu'ils peuvent réellement décrémenter — compter les
     *        instances y ouvrirait une duplication (retirer une unité de
     *        pile inexistante pendant que l'instance survit).
     */
    public function get_n($player, bool $bank=false, bool $equiped=false, bool $includeInstances=true): int {
        if (!isset($this->row) || !isset($this->row->name)) {
            return 0;
        }

        $bankSuffix = ($bank === true) ? '_bank' : '';

        if ($bank && $equiped) {
            return 0; // Cannot check equipped items in bank
        }

        $equipedCondition = $equiped ? 'AND equiped != ""' : '';

        $playerId = is_numeric($player) ? $player : (isset($player->id) ? $player->id : 0);
        if (!$playerId) {
            return 0;
        }

        $sql = '
        SELECT n, name
        FROM players_items' . $bankSuffix . '
        INNER JOIN items ON item_id = items.id
        WHERE player_id = ? AND name = ? ' . $equipedCondition
            . ($bankSuffix === '' ? ' AND slot = \'\'' : '') . '
        ';

        $db = new Db();
        $res = $db->exe($sql, array($playerId, $this->row->name));

        $stackN = 0;
        if ($res && $res->num_rows) {
            $stackN = (int) $res->fetch_object()->n;
        }

        // Double comptage : les instances vivantes comptent
        // avec les piles (contrat pinné par ItemInstanceService::countOwned).
        if (!$bank && $includeInstances) {
            $stackN += (new \App\Service\ItemInstanceService())
                ->countInstances((int) $playerId, (int) $this->id, $equiped);
        }

        return $stackN;
    }


    public function give_item(ActorInterface $player, ActorInterface $target, int $n, bool $fromBank=false,bool $toBank=false) {
        if ($n < 1) {
            return false;
        }
        if (!is_object($player) || !is_object($target)) {
            return false;
        }

        $db = new Db();
        $db->start_transaction('give_item');

        if (!$this->add_item($player, -$n, $fromBank)) {
            $db->rollback_transaction('give_item');
            return false;
        }

        if (!$this->add_item($target, $n, $toBank)) {
            $db->rollback_transaction('give_item');
            return false;
        }

        $db->commit_transaction('give_item');
        return true;
    }


    public function is_crafted_with($ingredients){


        if(!is_array($ingredients)){


            $ingredients = array($ingredients);
        }

        $recipe = $this->get_recipe();

        foreach($ingredients as $e){


            if(!isset($recipe[$e])){

                return false;
            }
        }

        return true;
    }

    /**
     * What this object is crafted from, as ingredient name => count.
     * The craft_recipes catalog answers; the deprecated flag reads the
     * oldcrafts archive kept for season refunds.
     */
    public function get_recipe(bool $deprecated=false) : array{


        if(!$deprecated){

            if($this->recipeFromCatalog === null){

                $this->recipeFromCatalog = (new RecipeService())->ingredientsForResult($this->row->name);
            }

            return $this->recipeFromCatalog;
        }

        $craftJson = json()->decode('', 'oldcrafts');

        if(!$craftJson){

           throw new Exception('oldcrafts json not found');
        }
        $return = array();

        foreach($craftJson as $occurrence){


            foreach($occurrence as $recipe){


                if($recipe->name != $this->row->name){

                    continue;
                }


                foreach($recipe->recette as $items){

                    $return[$items->name] = $items->n;
                }

                break;
            }
        }

        return $return;
    }


    public function is_bankable(){
        return $this->row->is_bankable;
    }

    public function get_version($options){


        $options = array_merge((array) $this->row, $options);


        $conditions = array(
            'name = "'. $this->row->name .'"',
            'private = '. $this->row->private
        );

        $newOptions = array(
            'name'=>$this->row->name,
            'private'=>$this->row->private
        );

        foreach(ITEMS_OPT as $k=>$e){


            $newOptions[$k] = $options[$k];
            $conditions[$k] = $k .' = "'. $options[$k] .'"';

            if(in_array($k, array('spell','blessed_by_id'))){


                if(empty($options[$k])){

                    unset($newOptions[$k]);
                    unset($conditions[$k]);
                }
            }
        }

        $db = new Db();

        $sql = '
        SELECT
        id
        FROM
        items
        WHERE
        '. implode(' AND ', $conditions) .'
        ';

        $res = $db->exe($sql);

        if($res->num_rows){


            $row = $res->fetch_object();

            $newId = $row->id;
        }
        else{

            // The variant copies its source's catalogue row, stats included
            $source = $db->get_single('items', $this->id)->fetch_assoc();
            unset($source['id']);

            $db->insert('items', array_merge($source, $newOptions));

            $newId = $db->get_last_id('items');
        }

        return $newId;
    }


    // STATIC
    public static function put_item($name, $private=0, $options=false) : int{


        $db = new Db();

        $values = array(
            'name'=>strtolower($name),
            'private'=>$private
        );


        if($options && is_array($options)){


            $values = array_merge($values, $options);
        }


        $db->insert('items', $values);

        return $db->get_last_id('items');
    }


    public static function get_item_by_name($name, $checked=false){

        $db = new Db();

        $sql = 'SELECT * FROM items WHERE name = ?';

        $res = $db->exeCached(['items'], $sql, $name);

        if(!$res->num_rows){
            if($checked)
            {
                ExitError("Item by name not found");
            }
            return false;
        }

        $row = $res->fetch_object();

        return new Item($row->id,$row, $checked);
    }


    public static function get_equiped_list($player) : array {

        return self::get_item_list($player, bank:false, equiped:true);
    }


    public static function get_item_list($player, $bank=false, $equiped=false) : array {


        $equipedOrder = 'equiped DESC,';

        if($bank){

            $bank = '_bank';
            $equipedOrder = '';
        }
        else{

            $bank = '';
        }


        if($equiped){

            $equiped = 'AND equiped != ""';
        }
        else{

            $equiped = '';
        }


        if(!is_numeric($player)){

            $playerId = $player->id;
        }
        else{

            $playerId = $player;
        }

        $return = array();


        $sql = '
        SELECT
        *
        FROM
        players_items'. $bank .'
        INNER JOIN
        items
        ON
        item_id = items.id
        WHERE
        player_id = ?
        '. $equiped .'
        '. ($bank === '' ? 'AND slot = \'\'' : '') .'
        ORDER BY
        '. $equipedOrder .' items.name
        ';

        $db = new Db();

        $res = $db->exeCached(['players_items'. $bank, 'items'], $sql, $playerId);

        while($row = $res->fetch_object()){


            $return[$row->id] = $row;
        }


        /* Double lecture (items Phase 2) — double
         * lecture : les objets individualisés (item_instances) rejoignent
         * la liste, façonnés comme des lignes de pile (n=1) + méta
         * d'instance. Clés : par id catalogue quand on liste l'ÉQUIPÉ
         * (contrat des emplacements/caracs — au plus un par emplacement),
         * par 'i{instanceId}' sinon (chaque individu = sa propre ligne). */
        $instanceService = new \App\Service\ItemInstanceService();

        if(!$bank){

            $instances = $instanceService->listForInventory($playerId, $equiped !== '');

            foreach($instances as $instanceRow){

                $row = (object) $instanceRow;
                $key = ($equiped !== '') ? $row->id : 'i'. $row->instance_id;
                $return[$key] = $row;
            }
        }
        else{

            /* La banque a la même double lecture : sans elle, un objet
             * individualisé rangé au coffre disparaissait de la liste
             * (et sa durabilité avec — retour joueur). Jamais d'équipé
             * en banque, donc la clé est toujours celle de l'individu. */
            foreach($instanceService->listForBank($playerId) as $instanceRow){

                $row = (object) $instanceRow;
                $return['i'. $row->instance_id] = $row;
            }
        }

        // or
        if(!isset($return[1]) && !$equiped){

            $return[1] = (object) array('id'=>1,'name'=>'or','price'=>1,'n'=>0, 'equiped'=>'', 'is_bankable'=>1);

            foreach(ITEMS_OPT as $k=>$e){

                $return[1]->$k = 0;
            }
        }

        /* Tri final : les ÉQUIPÉS d'abord (piles héritées comme
         * instances — le SQL ne couvre que les piles), puis par nom.
         * uasort préserve les clés (contrat des consommateurs). */
        uasort($return, static function ($a, $b): int {
            $aEquiped = !empty($a->equiped);
            $bEquiped = !empty($b->equiped);
            if ($aEquiped !== $bEquiped) {
                return $aEquiped ? -1 : 1;
            }
            return strcasecmp((string) ($a->name ?? ''), (string) ($b->name ?? ''));
        });

        return $return;
    }


    public static function get_formatted_name($name, $row){

        foreach(ITEMS_OPT as $k=>$e){
            if(!empty($row->$k)){ $name = $e . $name . $e; }
        }

        return $name;
    }


    public static function get_unformatted_name($name){


        foreach(ITEMS_OPT as $e){

            $name = str_replace($e, '', $name);
        }

        return $name;
    }


    /**
     * An item's sheet as data, as a click on its picture shows it: its
     * name, its description (a rich text tree), its picture and its
     * characteristics (caracs()).
     *
     * @return array{name: string, text: list<mixed>, img: string, caracs: list<array{text: string, tone: string, struck: bool}>}
     */
    public static function sheet(object $data): array
    {
        return [
            'name' => (string) $data->name,
            'text' => \Classes\Str::richTextTree((string) ($data->text ?? '')),
            'img' => (string) $data->img,
            'caracs' => self::caracs($data),
        ];
    }

    /**
     * Attributes of an item picture outside the inventory (craft, market):
     * a click opens its sheet in the HUD (js/hud.js initItemSheet), a hover
     * shows its caracs and description.
     */
    public static function sheetAttributes(object $data): string
    {
        $caracs = implode(', ', self::get_item_carac($data));
        $text = (string) ($data->text ?? '');
        $hover = trim($data->name . "\n" . strip_tags($caracs) . "\n" . strip_tags($text));

        return ' class="item-sheet-link"'
            . ' data-name="' . htmlspecialchars((string) $data->name, ENT_QUOTES) . '"'
            . ' data-text="' . htmlspecialchars($text, ENT_QUOTES) . '"'
            . ' data-img="' . htmlspecialchars((string) $data->img, ENT_QUOTES) . '"'
            . ' data-caracs="' . htmlspecialchars($caracs, ENT_QUOTES) . '"'
            . ' title="' . htmlspecialchars($hover, ENT_QUOTES) . '"';
    }


    /**
     * An item's characteristics as HTML pieces, one per value: a bonus in
     * blue, a malus in red (Item::caracs says which).
     *
     * @param ?array $strikeEffects the item's item_effects rows when the caller
     *                              fetched them for a whole list (mapForItems);
     *                              null = read them here
     * @return list<string>
     */
    public static function get_item_carac($itemJson, ?array $strikeEffects = null){

        return array_map(static function (array $carac): string {
            $text = htmlspecialchars($carac['text'], ENT_QUOTES, 'UTF-8');
            if ($carac['tone'] === 'magic') {
                return '<font color="green">'. $text .'</font>';
            }

            return '<span class="tx-'. $carac['tone'] .'">'. ($carac['struck'] ? '<del>'. $text .'</del>' : $text) .'</span>';
        }, self::caracs($itemJson, $strikeEffects));
    }

    /**
     * An item's characteristics, one per value, as data: its text, its tone
     * (bonus, fail for a malus, magic) and whether it is struck out (a
     * spell malus).
     *
     * @param ?array $strikeEffects as get_item_carac
     * @return list<array{text: string, tone: string, struck: bool}>
     */
    public static function caracs(object $itemJson, ?array $strikeEffects = null): array
    {
        $carac = static fn (string $text, string $tone = 'bonus', bool $struck = false): array => ['text' => $text, 'tone' => $tone, 'struck' => $struck];
        // Positive is a bonus, negative a malus; zero is not shown
        $signed = static fn (string $label, int|float|string $value): array => (float) $value > 0 ? [$carac($label .'+'. $value)] : ((float) $value < 0 ? [$carac($label . $value, 'fail')] : []);
        $return = [];

        if (!empty($itemJson->spellMalus)) {
            $return[] = $carac('M', 'fail', true);
        } elseif (!empty($itemJson->spell)) {
            /* An item with a spell (items.spell), resolved against the actions
             * catalogue in DB; an unknown one is not shown */
            $spell = (new \App\Service\ActionService())->getCastableSpellNames()[$itemJson->spell] ?? null;
            if ($spell !== null) {
                $return[] = $carac($spell);
            }
        }

        foreach (CARACS as $k => $e) {
            if ($k == 'f' && !empty($itemJson->fixedF)) {
                $return[] = $carac($e .'='. $itemJson->fixedF);
                continue;
            }
            if ($k == 'f' && !empty($itemJson->mDamage)) {
                $return[] = $carac($e .'=M');
                continue;
            }
            if (isset($itemJson->$k)) {
                array_push($return, ...$signed($e, $itemJson->$k));
            }
        }

        // Special effects: one starting with a minus helps
        $effects = new \App\Service\EffectService();
        foreach ($itemJson->effet ?? [] as $effet) {
            $isCure = str_starts_with($effet, '-');
            $return[] = $carac(($isCure ? '-' : '') . $effects->getLabel(ltrim($effet, '-')), $isCure ? 'bonus' : 'fail');
        }
        if (!empty($itemJson->pf)) {
            array_push($return, ...$signed('PF', $itemJson->pf));
        }
        if (!empty($itemJson->xp)) {
            array_push($return, ...$signed('XP', $itemJson->xp));
        }
        // A malus is the other way round: less is better
        if (!empty($itemJson->malus)) {
            $return[] = $itemJson->malus < 0 ? $carac('Malus'. $itemJson->malus) : $carac('Malus+'. $itemJson->malus, 'fail');
        }
        if (!empty($itemJson->demolition)) {
            $return[] = $carac('démolition+'. $itemJson->demolition);
        }
        if (!empty($itemJson->esquive)) {
            $return[] = $carac('Esq'. $itemJson->esquive, $itemJson->esquive > 0 ? 'bonus' : 'fail');
        }
        if (!empty($itemJson->magique)) {
            $return[] = $carac('Magique', 'magic');
        }

        if ($strikeEffects === null && !empty($itemJson->id)) {
            $strikeEffects = (new \App\Service\ItemEffectService())->listForItems([(int) $itemJson->id]);
        }
        foreach ($strikeEffects ?? [] as $effect) {
            $return[] = $carac('+'. $effects->getLabel($effect->name) . ($effect->outcome === 'miss' ? ' (raté)' : ''));
        }
        if (!empty($itemJson->pr)) {
            $return[] = $carac('Pr+'. $itemJson->pr);
        }

        return $return;
    }


    /** Emplacements that do NOT count toward the ITEM_LIMIT equip cap. */
    public const EQUIP_LIMIT_EXEMPT = array('trophee', 'munition', 'doigt');

    /**
     * Whether an emplacement counts toward the ITEM_LIMIT cap. A ring (doigt),
     * a munition and a trophee are worn on top of the limit, as is an item
     * whose `off_limit` says so. Shared so the simulator applies the same
     * equip rule as the game.
     */
    public static function countsTowardEquipLimit(string $emplacement, bool $offLimit = false): bool
    {
        return !$offLimit && !in_array($emplacement, self::EQUIP_LIMIT_EXEMPT, true);
    }

    public static function get_free_emplacement($player) : int{


        $values = ITEM_EMPLACEMENT_FORMAT;


        foreach($values as $k=>$e){

            if(!self::countsTowardEquipLimit($e)){

                unset($values[$k]);
            }
        }


        // count emplacements — piles héritées ET instances
        $sql = '
        SELECT
        (SELECT COUNT(*) FROM players_items AS pi
         INNER JOIN items AS i ON i.id = pi.item_id AND i.off_limit = 0
         WHERE pi.player_id = ? AND pi.equiped IN('. Db::print_in($values) .'))
        +
        (SELECT COUNT(*) FROM players AS e
         INNER JOIN item_instances AS ii ON ii.entity_id = e.id
         INNER JOIN items AS i ON i.id = ii.item_id AND i.off_limit = 0
         WHERE e.holder_id = ? AND e.slot IN('. Db::print_in($values) .'))
        AS n
        ';

        $params = array_merge(array($player->id), $values, array($player->id), $values);

        $db = new Db();

        $res = $db->exe($sql, $params);

        $row = $res->fetch_object();

        if($row->n >= ITEM_LIMIT){

            return 0;
        }

        return ITEM_LIMIT - $row->n;
    }


    public static function get_cost($costs){


        $return = array();

        foreach($costs as $k=>$e){

            $return[] = $e . CARACS[$k];
        }

        return $return;
    }

    public function isMagical() : bool {
        // Flag column: the DB is its source, whatever the stats storage path.
        return !empty($this->row->magique);
    }

    /** @return list<object{name: string, duration: int, value: int, outcome: string, target: string, degressive: bool}> */
    public function getItemEffects() : array {
        return (new \App\Service\ItemEffectService())->listForItems([(int) $this->row->id]);
    }
}
