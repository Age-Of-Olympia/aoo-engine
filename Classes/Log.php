<?php
namespace Classes;

use App\Enum\CoordType;
use App\Interface\ActorInterface;

class Log{

    /** Types d'événements visibles par leur seul propriétaire (récap de tour, passif appris, réception d'un échange). */
    public const PRIVATE_TYPES = ['turn', 'learn', 'player_exchange_received', 'biome', 'element', 'revelation'];

    /** Public character events that remain witness-visible on hidden-character plans. */
    public const PUBLIC_CHARACTER_TYPES = ['player_exchange'];

    // Propriétés pour l'injection de dépendances (tests)
    private static $dbInstance = null;
    private static $viewClass = null;
    /** @var callable|null (string $plan) => object|false, ex plan JSON read */
    private static $planReader = null;

    // Méthodes pour les tests
    public static function setDbInstance($db): void { self::$dbInstance = $db; }
    public static function setViewClass(string $class): void { self::$viewClass = $class; }
    public static function setPlanReader(?callable $reader): void { self::$planReader = $reader; }
    public static function resetTestInstances(): void {
        self::$dbInstance = null;
        self::$viewClass = null;
        self::$planReader = null;
    }

    // Getters pour les dépendances
    private static function getDb() { return self::$dbInstance ?? new Db(); }
    private static function getViewClass(): string { return self::$viewClass ?? 'Classes\View'; }
    private static function planConfig(string $plan) { return self::$planReader ? (self::$planReader)($plan) : plans()->read($plan); }

    private static function getPerception(ActorInterface $player)
    {
        // Player initializes caracs as an empty object: probe the property.
        if (!isset($player->caracs->p)) {
            $player->get_caracs();
        }

        return $player->caracs->p;
    }

    /**
     * Decide whether a fetched log row is visible to $player.
     * Returns the row when it should be displayed, null otherwise.
     * Shared by get() and get2() so the visibility rules stay in one place.
     */
    private static function isRowVisibleTo(object $row, ActorInterface $player, $perception, string $type): ?object
    {
        if ($row->type == "move" && $type == "light") {
            return null;
        }

        /* « birdland » est le plan fictif où Log::put() range les événements
         * d'un acteur discret (incognitoMode / invisibleMode) : ils restent
         * en base pour la postérité, sans être lus par personne.
         *
         * Sans personne, l'auteur compris — et comme ce test précédait le
         * contrôle de propriété plus bas, un PNJ discret ne voyait pas ses
         * PROPRES actions dans son fil, seulement la version écrite du point
         * de vue de sa cible, qui n'est pas discrète elle.
         *
         * L'incognito cache aux AUTRES. On s'en cache pas à soi-même. */
        if ($row->plan == "birdland" && $row->player_id != $player->id) {
            return null;
        }

        /* L'entrée de réception ne décrit que le point de vue du destinataire.
         * L'entrée d'envoi reste publique dans la perception des témoins. */
        if ($row->type === 'player_exchange_received') {
            return (int) $row->player_id === (int) $player->id ? $row : null;
        }
        if ($row->type === 'player_exchange') {
            if ((int) $row->player_id === (int) $player->id) {
                return $row;
            }
            if ((int) $row->target_id === (int) $player->id) {
                return null;
            }
        }

        // If the event is about the player, as doer or as target, it is displayed once
        if ($row->player_id == $player->id) {
            return $row->type != "hidden_action_other_player" ? $row : null;
        }

        if ($row->target_id == $player->id) {
            return $row->type != "hidden_action" ? $row : null;
        }

        /* Événements PRIVÉS (récap de tour…) : visibles par leur SEUL
         * propriétaire — jamais par proximité, un voisin ne lit pas vos
         * gains de tour. La vue complète admin (getAllPlanEvents) ne
         * passe pas par ce filtre et les montre comme le reste. */
        if (in_array($row->type, self::PRIVATE_TYPES)) {
            return null;
        }

        $planJson = self::planConfig($row->plan);

        // For PNJs, check if event is in their current plan
        if ($player->id <= 0) {
            if ($row->plan != $player->coords->plan) {
                return null;
            }
        }
        // For normal players, use explicit visibility conditions
        else {
            $planRequestsHideCharacters = !$planJson || (isset($planJson->player_visibility) && $planJson->player_visibility === false);
            $isAlwaysVisibleCharacter = $row->player_id <= 0
                || in_array((string) $row->type, self::PUBLIC_CHARACTER_TYPES, true);

            if ($planRequestsHideCharacters && !$isAlwaysVisibleCharacter) {
                return null;
            }
        }

        // Otherwise, display only if it happened within the player's perception
        // radius around where the player stood then: coords_computed is "x_y_z_plan"
        // (the plan may hold underscores itself, hence the limit of 4 parts).
        [$x, $y, $z, $plan] = array_pad(explode('_', (string) $row->coords_computed, 4), 4, '');

        $movementPlan = $row->movement_plan;
        $movementX = $row->movement_x;
        $movementY = $row->movement_y;
        $movementZ = $row->movement_z;
        if ($row->type === 'player_exchange' && $movementPlan === null) {
            $movementCoords = $player->getCoords();
            $movementPlan = $movementCoords->plan ?? null;
            $movementX = $movementCoords->x ?? null;
            $movementY = $movementCoords->y ?? null;
            $movementZ = $movementCoords->z ?? null;
        }

        // No known position, or no cell for the row: out of range. Cast to
        // strings, both would read '' and match anywhere.
        $inRange = $movementPlan !== null && $plan !== ''
            && (string) $movementPlan === $plan
            && (string) $movementZ === $z
            && abs((int) $x - (int) $movementX) <= $perception
            && abs((int) $y - (int) $movementY) <= $perception;

        return $inRange ? $row : null;
    }

    /** Keep the witness wording on disk and address the recipient in their own journal. */
    private static function forReader(object $row, int $viewerId): object
    {
        if (in_array($row->type, ['special', 'action'], true) && !empty($row->hiddenText)) {
            $row->hiddenText = self::detailsForReader($row->hiddenText, (int) $row->player_id === $viewerId);
        }
        return $row;
    }

    public static function detailsForReader(string $details, bool $isActor): string
    {
        if (!str_contains($details, '<span data-self=')) {
            return $details;
        }
        return preg_replace(
            '#<span data-self="(Vous gagnez|Vous perdez|Vous avez dépensé)">([^<]*)</span>#',
            $isActor ? '$1' : '$2', $details
        ) ?? $details;
    }

    // STATIC

    public static function get(ActorInterface $player,$maxLogAge=THREE_DAYS,$type='', ?array& $steps=null){
        
        $return = array();
        $db = self::getDb();
        $typeCondition = '';

        switch ($type) {
            case 'mdj':
                $typeCondition = ' WHERE pl.type = \'mdj\'';
                break;
            default:
                // mdj_edited (superseded messages) belongs to neither feed
                $typeCondition = ' WHERE pl.type NOT LIKE \'mdj%\'';
                break;
        }

        $timeLimit = time()-$maxLogAge;
        $perception = self::getPerception($player);
        [$sightSql, $sightParams] = self::sightFilter($player, (int) $perception);

        $sql = 'SELECT 
            final_logs.id,
            final_logs.player_id,
            final_logs.target_id,
            final_logs.text,
            final_logs.hiddenText,
            final_logs.type,
            final_logs.plan,
            final_logs.time,
            final_logs.coords_id,
            final_logs.coords_computed,
            final_logs.last_player_movement_coords_id AS last_player_coords_id,
            c.plan AS movement_plan,
            c.x AS movement_x,
            c.y AS movement_y,
            c.z AS movement_z
        FROM (
            SELECT 
                logs.*,
                logs_player.coords_id AS last_player_movement_coords_id
            FROM (
                SELECT pl.*,
                    (
                        SELECT MAX(pl2.id)
                        FROM players_logs pl2
                        WHERE pl2.player_id = ?
                        AND pl2.time <= pl.time
                        AND pl2.type = \'move\'
                        ORDER BY pl2.time DESC
                        LIMIT 1
                    ) AS last_player_move_id
                FROM players_logs pl
                '.$typeCondition.'
                AND pl.time > ?
                AND '.$sightSql.') logs
            LEFT JOIN players_logs logs_player ON logs.last_player_move_id = logs_player.id
            
        ) AS final_logs
        LEFT JOIN coords c ON final_logs.last_player_movement_coords_id = c.id
        ORDER BY final_logs.time DESC, final_logs.id DESC';
        if(is_array($steps)) {
            $steps[] = array("PrepQuerry",microtime(true));
        }
        $res = $db->exe($sql, array_merge(array($player->id, $timeLimit), $sightParams));
        if(is_array($steps)) {
            $steps[] = array("executeQuery",microtime(true));
        }
        while($row = $res->fetch_object()){
            if (self::isRowVisibleTo($row, $player, $perception, $type) !== null) {
                $return[] = self::forReader($row, (int) $player->id);
            }
        }
        if(is_array($steps)) {
            $steps[] = array("fetch & prefilter",microtime(true));
        }
        $return = Log::filterRows($return, $player->id);
        if(is_array($steps)) {
            $steps[] = array("filter",microtime(true));
        }
        return $return;
    }

    /**
     * What isRowVisibleTo() may keep, in SQL, so the game's other events of
     * the period are not all fetched to be thrown away. A superset: the
     * player's own rows, the rows without a cell (PHP decides), and the rows
     * whose cell lies within perception of a box around the player's moves
     * of each plan and level, since a visible event happened within
     * perception of one of them. A PNJ sees its whole plan: no box.
     *
     * The cell is read from coords_computed, as isRowVisibleTo() does:
     * "x_y_z_plan", the plan possibly holding underscores.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private static function sightFilter(ActorInterface $player, int $perception): array
    {
        if ($player->id <= 0) {
            return ['1 = 1', []];
        }

        $x = "CAST(SUBSTRING_INDEX(pl.coords_computed, '_', 1) AS SIGNED)";
        $y = "CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(pl.coords_computed, '_', 2), '_', -1) AS SIGNED)";
        $z = "CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(pl.coords_computed, '_', 3), '_', -1) AS SIGNED)";
        $plan = "SUBSTR(pl.coords_computed, CHAR_LENGTH(SUBSTRING_INDEX(pl.coords_computed, '_', 3)) + 2)";

        $params = [$player->id, $player->id];
        $boxes = [];
        $res = self::getDb()->exe(
            'SELECT c.plan, c.z, MIN(c.x) AS x0, MAX(c.x) AS x1, MIN(c.y) AS y0, MAX(c.y) AS y1
               FROM players_logs m JOIN coords c ON c.id = m.coords_id
              WHERE m.player_id = ? AND m.type = \'move\'
              GROUP BY c.plan, c.z',
            [$player->id]
        );
        while ($box = $res->fetch_object()) {
            $boxes[] = "({$plan} = ? AND {$z} = ? AND {$x} BETWEEN ? AND ? AND {$y} BETWEEN ? AND ?)";
            array_push($params, $box->plan, (int) $box->z,
                (int) $box->x0 - $perception, (int) $box->x1 + $perception,
                (int) $box->y0 - $perception, (int) $box->y1 + $perception);
        }

        $sql = '(pl.player_id = ? OR pl.target_id = ? OR pl.coords_computed IS NULL'
            . ($boxes === [] ? '' : ' OR ' . implode(' OR ', $boxes))
            . ')';

        return [$sql, $params];
    }

private static function filterRows(array $rows, int $playerId): array {
    $filtered = [];

    $count = count($rows);
    for ($i = 0; $i < $count; $i++) {
        // Check if we can form a pair with the next row
        if ($i < $count - 1) {
            $current = $rows[$i];
            $next = $rows[$i + 1];

            $isPair = (
                ($current->time === $next->time)
                &&
                ((($current->type === "action" && $next->type === "action_other_player") ||
                ($current->type === "action_other_player" && $next->type === "action")) 
                ||
                (($current->type === "hidden_action" && $next->type === "hidden_action_other_player") ||
                ($current->type === "hidden_action_other_player" && $next->type === "hidden_action")) 
                ||
                ($current->type === "kill" && $next->type === "kill"))
                &&
                (
                    $current->player_id === $next->target_id ||
                    $current->target_id === $next->player_id
                )
            );

            if ($isPair) {
                if ($current->player_id === $playerId) {
                    $filtered[] = $current;
                }
                if ($next->player_id === $playerId) {
                    $filtered[] = $next;
                }
                if (($current->player_id != $playerId) && ($next->player_id != $playerId)) {
                    $filtered[] = $next;
                }

                $i++; // Move past the pair
                continue;
            }
        }

        // If not part of a filtered pair, just keep the row
        $filtered[] = $rows[$i];
    }

    return $filtered;
}

    /** Highest log id: the events feed rendered now is current up to it. */
    public static function lastId(): int
    {
        $row = self::getDb()->exe('SELECT MAX(id) AS id FROM players_logs')->fetch_object();

        return (int) ($row->id ?? 0);
    }

    /** Was anything the events feed may show logged after $id? Moves never show in it. */
    public static function hasFeedEventsAfter(int $id): bool
    {
        $res = self::getDb()->exe(
            'SELECT 1 FROM players_logs WHERE id > ? AND type <> \'move\' AND type NOT LIKE \'mdj%\' LIMIT 1',
            $id
        );

        return $res->num_rows > 0;
    }

    public static function getAllPlanEvents($plan, $maxLogAge=THREE_DAYS){

        $return = array();
        $player = new Player($_SESSION['playerId']);

        $db = self::getDb();
        $timeLimit = time()-$maxLogAge;

        $sql = 'SELECT
            players_logs.id,
            players_logs.player_id,
            players_logs.target_id,
            players_logs.text,
            players_logs.hiddenText,
            players_logs.type,
            players_logs.plan,
            players_logs.time,
            players_logs.coords_id
        FROM players_logs
        WHERE players_logs.time > ? AND plan = ?
        ORDER BY players_logs.time DESC';

        $res = $db->exe($sql, array($timeLimit, $plan));

        while($row = $res->fetch_object()){
            $return[] = self::forReader($row, (int) $player->id);
        }

        return $return;
    }


    public static function put(ActorInterface $player, $target, $text, $type='', $hiddenText='', $logTime=''){


        $coords = $player->getCoords();

        /* Une entité sans case — rangée hors du monde, ou portée par une autre —
         * n'apporte pas de plan. Celui de l'autre partie le remplace, faute de
         * quoi l'entrée n'apparaîtrait sur aucun plan. */
        $plan = $coords->plan ?? null;

        if ($plan === null && $target instanceof ActorInterface) {

            $plan = $target->getCoords()->plan ?? null;
        }

        $plan ??= '';

        // hide log in incognitoMode or invisibleMode
        if($player->have_option('incognitoMode') || $player->have_option('invisibleMode')){
            $text = "Plan d'origine : ".$plan." - ".$text;
            $plan = "birdland"; // show logs in birdlands for posterity
        }

        $targetId = (is_numeric($target)) ? $target : $target->id;

        if (str_starts_with($type, "hidden_")) {
            $coordsId = NULL;
            $coordToLog = NULL;
        } else {
            $viewClass = self::getViewClass();
            $coordsId = $viewClass::get_coords_id($player->coords);
            $coordToLog = $player->coords->x."_".$player->coords->y."_".$player->coords->z."_".$player->coords->plan;
        }

        if ($logTime != '') {
            $time = $logTime;
        } else {
            $time = time();
        }

        $values = array(
            'player_id'=>$player->id,
            'target_id'=>$targetId,
            'text'=>$text,
            'plan'=>$plan,
            'time'=>$time,
            'type'=>$type,
            'coords_id'=>$coordsId,
            'coords_computed'=>$coordToLog,
            'hiddenText'=>$hiddenText
        );

        $db = self::getDb();

        $res = $db->insert('players_logs', $values);
    }
}
