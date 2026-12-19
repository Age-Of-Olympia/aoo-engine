<?php

namespace App\Service;

use App\Action\Schema\TechnicalLabels;
use App\Factory\EntityManagerFactory;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BoardChanges;
use App\Service\Map\EntityPlacementService;
use App\Service\Map\GroundNoise;
use Classes\View;
use Doctrine\DBAL\Connection;

/**
 * Lays the rules of the new underworld on the death plan: today's level 0
 * (the Tartarus, its dead and its NPCs included) raised to level 1 once,
 * leaving level 0 to the lava; the three levels and their names, a biome per
 * level with its rules (moves, allowed actions), the exits of the Elysian
 * Fields, Mylame's temple brought under the lava as a cavern, its stairs
 * down from the lava, and stairs between the levels. Safe to run again: it
 * updates what it finds. The tiles, buildings and salt deposits are drawn
 * in Tiled; the modules are switched on the admin page.
 */
final class UnderworldSetupService
{
    /** level => [name, biome type, type label, colour, free moves, allowed actions] */
    public const LEVELS = [
        UnderworldService::BOTTOMS_LEVEL => ['Le Phlégéthon', 'enfers_phlegethon', 'Phlégéthon', '#b3261e', 1, ['actions' => [], 'types' => []]],
        UnderworldService::TARTARUS_LEVEL => ['Le Tartare', 'enfers_tartare', 'Tartare', '#5a4a6a', null,
            ['actions' => ['fouiller'], 'types' => ['pray', 'rest', 'consume', 'equip', 'give', 'gesture']]],
        UnderworldService::ELYSIUM_LEVEL => ['Les Champs Élysées', 'enfers_champs', 'Champs Élysées', '#c9b458', null,
            ['actions' => ['fouiller'], 'types' => ['pray', 'rest', 'consume', 'equip', 'give', 'gesture', 'craft', 'train', 'work']]],
    ];

    /** The exit of the Elysian Fields, as the Tartarus has it */
    private const EXIT_CELLS = [[0, 0], [1, 0], [0, 1], [1, 1]];

    /** The lava closes level 0 on its last cells */
    private const LAVA_RIM = 3;

    /**
     * The stairs between the lava and the Tartarus, UnderworldService's
     * five: [x, y, lower level]. None lead to the Elysian Fields: the
     * Tartarus' gate lifts the high ranks there. The map makers move them in
     * Tiled.
     */
    private const STAIRS = [
        [UnderworldService::STAIRS_UP[0][0], UnderworldService::STAIRS_UP[0][1], UnderworldService::BOTTOMS_LEVEL],
        [UnderworldService::STAIRS_UP[1][0], UnderworldService::STAIRS_UP[1][1], UnderworldService::BOTTOMS_LEVEL],
        [UnderworldService::STAIRS_UP[2][0], UnderworldService::STAIRS_UP[2][1], UnderworldService::BOTTOMS_LEVEL],
        [UnderworldService::STAIRS_UP[3][0], UnderworldService::STAIRS_UP[3][1], UnderworldService::BOTTOMS_LEVEL],
        [UnderworldService::STAIRS_UP[4][0], UnderworldService::STAIRS_UP[4][1], UnderworldService::BOTTOMS_LEVEL],
    ];

    /**
     * Above level 0 one walks on tiles only: the Tartarus gets a floor on
     * the square around the exit, with holes onto the lava where the noise
     * runs above the threshold (about 30 % of the cells).
     * [floor tile, hole threshold, seed]
     */
    private const TARTARUS_FLOOR = ['sol_rouge_enfer', 0.1, 6661];

    /**
     * The Elysian Fields float in the air: an outer ring with a wavy edge,
     * a central isle around the gate, five isles around it, one of them the
     * Pavillon de Charon's, and bridges from the centre to each isle, from
     * isle to isle, and out to the ring. Paved like the Praetorium, roads on
     * the bridges, grass patches; the adonis grows on them all (POPULATIONS).
     */
    private const FIELDS_TILE = 'praetorium';
    private const FIELDS_SEED = 7771;
    /**
     * The ring's width, the isles' distance from the gate and radius, in
     * cells: each isle draws its own offset and size from the noise, within
     * these spreads, and a ragged edge.
     */
    private const FIELDS_RING = 7;
    private const FIELDS_ISLE_DISTANCE = [16, 3];
    private const FIELDS_ISLE_RADIUS = [5.2, 1.3];
    private const FIELDS_ISLE_ANGLE_SPREAD = 14;
    private const FIELDS_CENTRE_RADIUS = 6.6;
    private const FIELDS_RAGGED = 2.2;
    /** A bridge spans this many cells either side of its line: 3 wide, one player blocks no one */
    private const FIELDS_BRIDGE_HALF_WIDTH = 1;
    /** Two bridges from each isle out to the ring, this far apart either side, in radians */
    private const FIELDS_SPOKE_SPREAD = 0.3;
    /** The death screen's words for this underworld (DeathScreenTextService) */
    private const DEATH_SCREEN = [
        DeathScreenTextService::LEAD => 'On ne vous attendait pas si tôt : le Styx vous a recraché sur les rives brûlantes du Phlégéthon, tout au fond du royaume de Hadès.',
        DeathScreenTextService::GUIDE => "Tant que vous êtes à cet étage, marcher ne fatigue pas, mais la lave brûle : trouvez votre chemin.\nCinq escaliers montent au Tartare ; trouvez-en un. Là-haut, la porte se trouvera au centre.",
        DeathScreenTextService::FATE_LOW => 'Une âme débutante comme la vôtre y trouvera un portail pour retourner sur Olympia. Si vous progressez assez, qui sait… Vous atteindrez peut-être les Champs Élysées.',
        DeathScreenTextService::FATE_HIGH => 'Les âmes de votre rang pourront continuer à monter : la porte du Tartare les mène aux Champs Élysées, où Charon attend.',
        DeathScreenTextService::FATE_RANK => '3',
    ];

    /** The dead land at least this far from the gate (DeathArrivalService) */
    private const ARRIVAL_MIN = 20;

    /** The high ranks land on the Fields at most this many days of walk from the Fields' gate */
    private const DAYS_IN_FIELDS = 2;

    /** The choice the Tartarus' gate offers the high ranks, then its two buttons: up to the Fields, or back now, still weakened */
    private const ELEVATE_QUESTION = 'La porte du Tartare peut vous rendre au monde dès maintenant, encore affaibli par la mort.'
        . ' Vous pouvez aussi monter aux Champs Élysées : vous en ressortirez en pleine santé.'
        . '|Champs Élysées|Olympia';

    /** The building type of the keeping counter set on the Fields (game data: KeepingPavilion migration) */
    private const PAVILION_TYPE = 'pavillon_charon';

    /** The isle that carries the Pavillon de Charon, among the five */
    private const FIELDS_PAVILION_ISLE = 0;
    private const FIELDS_GRASS = [9991, 0.2, 'herbe'];

    /**
     * What grows on each level, through the biomes' nightly growth: a type,
     * 1 chance in N per free cell and per night, up to a density per 100
     * cells with ground. level => list of [type, N, density]
     */
    private const POPULATIONS = [
        UnderworldService::BOTTOMS_LEVEL => [['ronce', 10, 6.0]],
        UnderworldService::TARTARUS_LEVEL => [['fleur_de_sel', 10, 4.0]],
        UnderworldService::ELYSIUM_LEVEL => [['adonis', 10, 3.0]],
    ];

    /**
     * The lava of level 0 comes in patches, as in Zagnadar: the `lave`
     * element where the noise passes 0.07 (about 32 % of the cells), `feu`
     * at their hottest, past 0.3, off the lanes (lavaLanes) that lead to the
     * stairs. [threshold, element], hottest last.
     */
    private const LAVA = [[0.07, 'lave'], [0.3, 'feu']];

    /** The lanes through the lava (lavaLanes) span this many cells either side: one cell wide */
    private const LAVA_LANE_HALF_WIDTH = 0;
    private const LAVA_SEED = 1717;

    /**
     * The passage to the temple hides under a bramble, the plant the biome
     * grows all over the lava level (POPULATIONS): one among many, without a
     * stair to give it away.
     */
    private const PASSAGE_PLANT = 'ronce';

    /** The noise's patches span about this many cells */
    private const NOISE_SCALE = 8;

    /** The arch over each gate, as the Tartarus has it: type, label, sprite, cell */
    private const GATE_ARCH = ['porte_des_enfers', 'Porte des enfers', 'img/foregrounds/porte_des_enfers-00.png', 0, 1];

    /** Where the living who take the way from the Crossroads arrive, in the lava, away from the exit */
    private const ENTRY = [-40, -40];

    /**
     * Under the lava, the temple is a cavern: a type of its own that looks
     * like the caverns (their colour) but allows what the Tartarus allows,
     * no fighting; its label, and the name of its level.
     */
    private const TEMPLE_CAVERN = ['enfers_caverne', 'Caverne', 'La caverne du temple'];
    private const CAVERN_LOOK = 'caverne';

    /**
     * Mylame's temple, a plan of its own today, on level -1 around the door:
     * its cells join the death plan as they are.
     */
    private const TEMPLE_PLAN = 'plan_de_mylame_s2';

    /** Without the temple plan, the cavern reaches this far around the door */
    private const TEMPLE_RADIUS = 5;

    /** The stairs down to Mylame's temple, on level 0 today: they go to the lava */
    private const TEMPLE_DOOR = [-22, 22];

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return list<string> what was done, or would be with $apply false */
    public function run(bool $apply): array
    {
        $plan = plans()->deathPlan();
        $planId = $this->db->fetchOne('SELECT id FROM plans WHERE slug = ?', [$plan]);
        if ($planId === false) {
            return ['Le plan des morts « ' . $plan . ' » n\'existe pas.'];
        }
        $report = [];
        $raised = $this->db->fetchOne('SELECT name FROM plan_z_levels WHERE plan_id = ? AND z = ?', [$planId, UnderworldService::BOTTOMS_LEVEL])
            === self::LEVELS[UnderworldService::BOTTOMS_LEVEL][0];
        if (!$raised) {
            $report[] = 'Le niveau 0 actuel, ses morts et ses PNJ compris, monte au niveau ' . UnderworldService::TARTARUS_LEVEL . ' ; la lave prend le niveau 0.';
            $report[] = 'Le temple de Mylame (plan « ' . self::TEMPLE_PLAN . ' ») rejoint le niveau ' . UnderworldService::TEMPLE_LEVEL
                . ' tel quel ; son passage, en ' . implode(',', self::TEMPLE_DOOR) . ', part de la lave, caché sous une ronce.';
            $report[] = 'Depuis les autres plans (la Croisée des chemins), on arrive dans la lave en ' . implode(',', self::ENTRY) . '.';
            if ($apply) {
                $this->raiseLevels((int) $planId, $plan);
                $this->bringTemple($plan);
                $this->moveTempleDoor($plan);
                $this->redirectArrivals($plan);
                // entity_cells copies the plan and level of each cell
                $this->db->executeStatement('UPDATE entity_cells e INNER JOIN coords c ON c.id = e.coords_id SET e.plan = c.plan, e.z = c.z WHERE c.plan = ?', [$plan]);
                $report = [...$report, ...$this->layFloors($plan)];
                BoardChanges::plan($plan);
                BoardChanges::plan(self::TEMPLE_PLAN);
            }
        }
        $admin = new BiomeAdminService($this->db);
        foreach (self::LEVELS as $z => [$levelName, $typeName, $typeLabel, $color, $freeMoves, $allowed]) {
            $allowedLabels = array_merge(array_map(TechnicalLabels::actionType(...), $allowed['types']), $allowed['actions']);
            $report[] = 'Niveau ' . $z . ' : « ' . $levelName . ' », biome ' . $typeLabel
                . ($freeMoves === null ? '' : ', déplacements gratuits')
                . ', ' . (count($allowedLabels) === 0 ? 'aucune action' : 'actions : ' . implode(', ', $allowedLabels));
            if (!$apply) {
                continue;
            }
            $this->saveLevel((int) $planId, $z, $levelName);
            $typeId = (int) ($this->db->fetchOne('SELECT id FROM biome_types WHERE name = ?', [$typeName]) ?: $admin->saveType(0, $typeName, $typeLabel, $color));
            // The lava shows the way up to the Tartarus: its stairs, never the temple's
            $admin->saveRules($typeId, ['free_moves' => $freeMoves, 'compass' => $z === UnderworldService::BOTTOMS_LEVEL ? 1 : null]);
            $admin->saveAllowedActions($typeId, $allowed);
            $biomeId = (int) ($this->db->fetchOne('SELECT id FROM biomes WHERE plan_id = ? AND biome_type_id = ?', [$planId, $typeId]) ?: 0);
            $saved = $admin->saveBiome($biomeId, $plan, $typeId, $levelName, self::outline($z), 0, null, $z, $z);
            // What grows there, night after night (the biomes' growth): regrows once picked
            foreach (self::POPULATIONS[$z] as [$race, $chance, $density]) {
                $raceId = $this->db->fetchOne('SELECT id FROM races WHERE name = ?', [$race]);
                if ($raceId !== false) {
                    $admin->savePopulation($saved['id'], (int) $raceId, $chance, $density, $z, $z);
                }
            }
        }

        $report[] = 'Sorties des Champs Élysées en 0,0 (niveau ' . UnderworldService::ELYSIUM_LEVEL . ').';
        $report[] = 'Niveau ' . UnderworldService::TEMPLE_LEVEL . ' : « ' . self::TEMPLE_CAVERN[2] . ' », biome Caverne sur le temple, sans combat.';
        foreach (self::STAIRS as [$x, $y, $z]) {
            $report[] = "Escalier en $x,$y entre les niveaux $z et " . ($z + 1) . '.';
        }
        $report[] = 'Écran de mort et arrivée des morts : les réglages des Enfers (modifiables dans l\'admin).';
        $report[] = 'Porte du Tartare : un déclencheur « elevate » propose aux rangs ' . UnderworldService::ELYSIUM_RANK . ' et plus de monter aux Champs Élysées ; les deux portes rendent la santé (« restore ») : celle des Champs Élysées à tous, celle du Tartare aux rangs ' . (UnderworldService::ELYSIUM_RANK - 1) . ' et moins.';
        if ($apply) {
            (new DeathScreenTextService())->save(self::DEATH_SCREEN);
            // The dead land in the lava, away from the gate, inside its rim
            (new DeathArrivalService())->save([
                DeathArrivalService::LEVEL => UnderworldService::BOTTOMS_LEVEL,
                DeathArrivalService::CENTER_X => UnderworldService::EXIT[0],
                DeathArrivalService::CENTER_Y => UnderworldService::EXIT[1],
                DeathArrivalService::MIN => self::ARRIVAL_MIN,
                DeathArrivalService::MAX => UnderworldService::RADIUS[UnderworldService::BOTTOMS_LEVEL] - self::LAVA_RIM - 1,
            ]);
            // The Tartarus' gate lifts the high ranks onto the Fields, two days of walk from their gate
            foreach (self::EXIT_CELLS as [$x, $y]) {
                $this->putTrigger('elevate', UnderworldService::ELYSIUM_LEVEL . ',' . UnderworldService::ELYSIUM_RANK . ',' . self::DAYS_IN_FIELDS . ',' . self::ELEVATE_QUESTION,
                    $this->coordsId($x, $y, UnderworldService::TARTARUS_LEVEL, $plan));
                // Both gates give back full health before sending to the world: the Fields' to all, the Tartarus' to the low ranks
                $this->putTrigger('restore', '', $this->coordsId($x, $y, UnderworldService::ELYSIUM_LEVEL, $plan));
                $this->putTrigger('restore', (string) (UnderworldService::ELYSIUM_RANK - 1), $this->coordsId($x, $y, UnderworldService::TARTARUS_LEVEL, $plan));
            }
            foreach (self::EXIT_CELLS as [$x, $y]) {
                $this->putTrigger('rez', '', $this->coordsId($x, $y, UnderworldService::ELYSIUM_LEVEL, $plan));
            }
            $this->templeCavern((int) $planId, $plan, $admin);
            foreach (self::STAIRS as [$x, $y, $z]) {
                $this->putStairs($x, $y, $z, $z + 1, $plan, 'escalier_vers_le_haut');
                $this->putStairs($x, $y, $z + 1, $z, $plan, 'escalier_vers_le_bas');
            }
        }

        return $report;
    }

    /** Every level shows the lava's square: around the upper ones, the air shows what lies below */
    private function saveLevel(int $planId, int $z, string $name): void
    {
        $r = UnderworldService::RADIUS[UnderworldService::BOTTOMS_LEVEL];
        $this->db->executeStatement(
            'INSERT INTO plan_z_levels (plan_id, z, name, map_unavailable, visible_bounds_min_x, visible_bounds_max_x, visible_bounds_min_y, visible_bounds_max_y, chests_allowed)
             VALUES (?, ?, ?, 0, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE name = VALUES(name), visible_bounds_min_x = VALUES(visible_bounds_min_x), visible_bounds_max_x = VALUES(visible_bounds_max_x),
                visible_bounds_min_y = VALUES(visible_bounds_min_y), visible_bounds_max_y = VALUES(visible_bounds_max_y)',
            [$planId, $z, $name, -$r, $r, -$r, $r]
        );
    }

    /** The level's square around the exit, on cell corners */
    private static function outline(int $z): string
    {
        [$from, $to] = [-UnderworldService::RADIUS[$z], UnderworldService::RADIUS[$z] + 1];

        return "$from,$from $to,$from $to,$to $from,$to";
    }

    /**
     * Level 0 and above go one level up: every cell keeps what it holds
     * (dead, NPCs, tiles, triggers), and the teleports within the plan
     * follow. Highest first, so that no cell lands on one not moved yet.
     */
    private function raiseLevels(int $planId, string $plan): void
    {
        $this->db->executeStatement('UPDATE coords SET z = z + 1 WHERE plan = ? AND z >= 0 ORDER BY z DESC', [$plan]);
        $this->db->executeStatement('UPDATE plan_z_levels SET z = z + 1 WHERE plan_id = ? AND z >= 0 ORDER BY z DESC', [$planId]);
        foreach ($this->teleportsTo($plan, true) as $id => $parts) {
            if ((int) $parts[2] >= 0) {
                $parts[2] = (string) ((int) $parts[2] + 1);
                $this->db->executeStatement('UPDATE map_triggers SET params = ? WHERE id = ?', [implode(',', $parts), $id]);
            }
        }
    }

    /** The ways in from other plans (the Crossroads) lead to the entry in the lava */
    private function redirectArrivals(string $plan): void
    {
        foreach ($this->teleportsTo($plan, false) as $id => $parts) {
            [$parts[0], $parts[1], $parts[2]] = [...array_map('strval', self::ENTRY), (string) UnderworldService::BOTTOMS_LEVEL];
            $this->db->executeStatement('UPDATE map_triggers SET params = ? WHERE id = ?', [implode(',', $parts), $id]);
        }
    }

    /**
     * The teleports to $plan with a numeric level, placed on it or elsewhere.
     *
     * @return array<int, list<string>> trigger id => "x,y,z,plan[,condition]" split
     */
    private function teleportsTo(string $plan, bool $within): array
    {
        $rows = $this->db->fetchAllKeyValue(
            "SELECT t.id, t.params FROM map_triggers t INNER JOIN coords c ON c.id = t.coords_id
             WHERE t.name = 'tp' AND t.params LIKE ? AND (c.plan = ?) = ?",
            ['%,' . $plan . '%', $plan, (int) $within]
        );
        $found = [];
        foreach ($rows as $id => $params) {
            $parts = explode(',', (string) $params, 5);
            if (($parts[3] ?? '') === $plan && is_numeric($parts[2])) {
                $found[(int) $id] = $parts;
            }
        }

        return $found;
    }

    /**
     * The temple's cells become cells of the death plan, with all they hold:
     * tiles, walls and statues, trees, Styx, items, its exit and its stairs
     * back up, which already lead to the door's cell on level 0. Its level
     * shares nothing with the death plan's level -1 but a corner far away;
     * a shared cell would stop the move.
     */
    private function bringTemple(string $plan): void
    {
        if (!(new PlanAdminService())->planExists(self::TEMPLE_PLAN)) {
            return;
        }
        $this->db->executeStatement('UPDATE coords SET plan = ? WHERE plan = ?', [$plan, self::TEMPLE_PLAN]);
    }

    /** @return list<string> */
    private function layFloors(string $plan): array
    {
        $report = [];
        $kept = [self::ENTRY, self::TEMPLE_DOOR, ...array_map(fn (array $s) => [$s[0], $s[1]], self::STAIRS), ...self::EXIT_CELLS];
        $z = UnderworldService::TARTARUS_LEVEL;
        [$tile, $threshold, $seed] = self::TARTARUS_FLOOR;
        $noise = new GroundNoise($seed);
        $ids = $this->squareCoords($plan, $z, fn (int $x, int $y, bool $used) => $used || self::near($x, $y, $kept)
            || $noise->at($x / self::NOISE_SCALE, $y / self::NOISE_SCALE) <= $threshold);
        $tiled = array_flip(array_map('intval', $this->db->fetchFirstColumn(
            'SELECT t.coords_id FROM map_tiles t INNER JOIN coords c ON c.id = t.coords_id WHERE c.plan = ? AND c.z = ?',
            [$plan, $z]
        )));
        // Whatever stands out of the square (the dead, NPCs, scenery, items of today) keeps a floor under it
        $r = UnderworldService::RADIUS[$z];
        $outside = array_map('intval', $this->db->fetchFirstColumn(
            'SELECT c.id FROM coords c WHERE c.plan = ? AND c.z = ? AND (ABS(c.x) > ? OR ABS(c.y) > ?)
               AND (EXISTS (SELECT 1 FROM players p WHERE p.coords_id = c.id) OR EXISTS (SELECT 1 FROM entity_cells e WHERE e.coords_id = c.id)
                 OR EXISTS (SELECT 1 FROM map_elements m WHERE m.coords_id = c.id) OR EXISTS (SELECT 1 FROM map_triggers m WHERE m.coords_id = c.id)
                 OR EXISTS (SELECT 1 FROM map_items m WHERE m.coords_id = c.id))',
            [$plan, $z, $r, $r]
        ));
        $rows = array_map(fn (int $id) => [$tile, $id], array_values(array_filter([...array_values($ids), ...$outside], fn (int $id) => !isset($tiled[$id]))));
        $this->insertRows('map_tiles', ['name', 'coords_id'], $rows);
        $report[] = 'Niveau ' . $z . ' : ' . count($rows) . ' cases de sol « ' . $tile . ' », troué sur le niveau du dessous.';
        $report = [...$report, ...$this->layFields($plan)];

        $noise = new GroundNoise(self::LAVA_SEED);
        $rows = [];
        $lanes = self::lavaLanes();
        // Every cell of the level, so each one has a floor tile: the biome grows its plants on floors only
        $ids = $this->squareCoords($plan, UnderworldService::BOTTOMS_LEVEL, function (int $x, int $y, bool $used) use ($noise, $kept, $lanes, &$rows): bool {
            if (max(abs($x), abs($y)) > UnderworldService::RADIUS[UnderworldService::BOTTOMS_LEVEL] - self::LAVA_RIM) {
                $rows["$x,$y"] = ['lave'];

                return true;
            }
            if (self::near($x, $y, $kept) || isset($lanes["$x,$y"])) {
                return true;
            }
            $heat = $noise->at($x / self::NOISE_SCALE, $y / self::NOISE_SCALE);
            foreach (self::LAVA as [$threshold, $element]) {
                if ($heat > $threshold) {
                    $rows["$x,$y"][] = $element;
                }
            }

            return true;
        });
        $elements = [];
        foreach ($rows as $key => $names) {
            foreach ($names as $element) {
                $elements[] = [$element, $ids[$key]];
            }
        }
        $this->insertRows('map_elements', ['name', 'coords_id'], $elements);
        $report[] = 'Niveau ' . UnderworldService::BOTTOMS_LEVEL . ' : ' . count($elements) . ' éléments de lave et de feu, en coulées.';

        // The floor looks like the plan's own background (img/tiles/<plan>.png), one tile a cell
        $tiled = array_flip(array_map('intval', $this->db->fetchFirstColumn(
            'SELECT t.coords_id FROM map_tiles t INNER JOIN coords c ON c.id = t.coords_id WHERE c.plan = ? AND c.z = ?',
            [$plan, UnderworldService::BOTTOMS_LEVEL]
        )));
        $floor = array_map(fn (int $id) => [$plan, $id], array_values(array_filter(array_map('intval', $ids), fn (int $id) => !isset($tiled[$id]))));
        $this->insertRows('map_tiles', ['name', 'coords_id'], $floor);
        $report[] = 'Niveau ' . UnderworldService::BOTTOMS_LEVEL . ' : ' . count($floor) . ' cases de sol « ' . $plan . ' », où le biome fait pousser ses ronces.';

        // The passage's own bramble: placed once, the growth only adds others around it
        [$x, $y] = self::TEMPLE_DOOR;
        $passage = $this->coordsId($x, $y, UnderworldService::BOTTOMS_LEVEL, $plan);
        if ($this->db->fetchOne("SELECT 1 FROM players WHERE coords_id = ? AND player_type = 'plant'", [$passage]) === false) {
            PlantsService::plantAt(self::PASSAGE_PLANT, $passage);
        }

        return $report;
    }

    /** @return list<string> */
    private function layFields(string $plan): array
    {
        $z = UnderworldService::ELYSIUM_LEVEL;
        ['cells' => $cells, 'pavilion' => $pavilion, 'isles' => $isles] = self::fieldsShape();
        $ids = $this->squareCoords($plan, $z, fn (int $x, int $y, bool $used) => isset($cells["$x,$y"]));
        $tiled = array_flip(array_map('intval', $this->db->fetchFirstColumn(
            'SELECT t.coords_id FROM map_tiles t INNER JOIN coords c ON c.id = t.coords_id WHERE c.plan = ? AND c.z = ?',
            [$plan, $z]
        )));
        $rows = array_map(fn (int $id) => [self::FIELDS_TILE, $id], array_values(array_filter($ids, fn (int $id) => !isset($tiled[$id]))));
        $this->insertRows('map_tiles', ['name', 'coords_id'], $rows);
        $bridges = count(array_filter($cells));

        return [
            'Niveau ' . $z . ' : ' . (count($cells) - $bridges) . ' cases d\'îles et d\'anneau, ' . $bridges . ' de ponts, le reste dans le vide.',
            ...$this->buildFields($plan, $ids, $pavilion),
            $this->decoratePlazas($plan, $ids, $cells, $isles),
            $this->decorateFields($plan, $ids, $cells),
        ];
    }

    /**
     * The Fields' cells: the ring (its edge waved by a noise), the isles,
     * the bridges traced between their centres, and the Pavillon's 3 × 3
     * cells on its isle, the gate's on the central one.
     *
     * @return array{cells: array<string, bool>, pavilion: array{int, int}, isles: list<array{float, float, float}>} "x,y" => whether a bridge; the Pavillon's top-left cell; the isles' centres and radii, the central one first, the Pavillon's second
     */
    private static function fieldsShape(): array
    {
        $r = UnderworldService::RADIUS[UnderworldService::ELYSIUM_LEVEL];
        $noise = new GroundNoise(self::FIELDS_SEED);
        $wobble = fn (int $x, int $y): float => 2.0 * $noise->at($x / 5, $y / 5);
        // A draw in [-1, 1] per isle and purpose, from the noise far off the map
        $draw = fn (int $k, int $purpose): float => max(-1.0, min(1.0, 2.5 * $noise->at(100.3 + 7.1 * $k, 50.7 + 3.3 * $purpose)));
        $isles = [[0.5, 0.5, self::FIELDS_CENTRE_RADIUS]];
        for ($k = 0; $k < 5; $k++) {
            $a = deg2rad(54 + 72 * $k + self::FIELDS_ISLE_ANGLE_SPREAD * $draw($k, 0));
            $distance = self::FIELDS_ISLE_DISTANCE[0] + self::FIELDS_ISLE_DISTANCE[1] * $draw($k, 1);
            $isles[] = [cos($a) * $distance, sin($a) * $distance, self::FIELDS_ISLE_RADIUS[0] + self::FIELDS_ISLE_RADIUS[1] * $draw($k, 2)];
        }
        $ragged = new GroundNoise(self::FIELDS_SEED + 1);
        $cells = [];
        for ($x = -$r; $x <= $r; $x++) {
            for ($y = -$r; $y <= $r; $y++) {
                $d = hypot($x, $y) + $wobble($x, $y);
                $inIsle = false;
                foreach ($isles as [$cx, $cy, $ir]) {
                    $inIsle = $inIsle || hypot($x - $cx, $y - $cy) + self::FIELDS_RAGGED * $ragged->at($x / 2.5, $y / 2.5) <= $ir;
                }
                if ($inIsle || ($d <= $r && $d > $r - self::FIELDS_RING)) {
                    $cells["$x,$y"] = false;
                }
            }
        }

        $lines = [];
        for ($k = 1; $k <= 5; $k++) {
            [$cx, $cy] = $isles[$k];
            $lines[] = [$isles[0], $isles[$k]];
            $lines[] = [$isles[$k], $isles[$k % 5 + 1]];
            foreach ([-self::FIELDS_SPOKE_SPREAD, self::FIELDS_SPOKE_SPREAD] as $spread) {
                $a = atan2($cy, $cx) + $spread;
                $lines[] = [$isles[$k], [cos($a) * ($r - 1), sin($a) * ($r - 1)]];
            }
        }
        foreach ($lines as [$from, $to]) {
            foreach (self::thickLine($from, $to, self::FIELDS_BRIDGE_HALF_WIDTH) as $key => [$bx, $by]) {
                // A spoke stops at the ring's outer edge: no stub sticks out into the air
                if (hypot($bx, $by) + $wobble($bx, $by) <= $r) {
                    $cells[$key] ??= true;
                }
            }
        }

        [$cx, $cy] = $isles[1 + self::FIELDS_PAVILION_ISLE];
        $pavilion = [(int) round($cx) - 1, (int) round($cy) + 1];
        for ($dx = 0; $dx < 3; $dx++) {
            for ($dy = 0; $dy < 3; $dy++) {
                $cells[($pavilion[0] + $dx) . ',' . ($pavilion[1] - $dy)] = false;
            }
        }
        foreach (self::EXIT_CELLS as [$x, $y]) {
            $cells["$x,$y"] = false;
        }

        // The Pavillon's isle second, so the plazas know it
        $pavilionIsle = $isles[1 + self::FIELDS_PAVILION_ISLE];
        unset($isles[1 + self::FIELDS_PAVILION_ISLE]);

        return ['cells' => $cells, 'pavilion' => $pavilion, 'isles' => [$isles[0], $pavilionIsle, ...array_slice(array_values($isles), 1)]];
    }

    /**
     * The Fields' arch over their gate and the Pavillon de Charon, before
     * the roads take the free cells.
     *
     * @param array<string, int> $floor "x,y" => coords id of the Fields' floor
     * @param array{int, int} $pavilion its top-left cell
     * @return list<string>
     */
    private function buildFields(string $plan, array $floor, array $pavilion): array
    {
        $placement = new EntityPlacementService($this->db);
        [$arch, $archLabel, $archSprite, $ax, $ay] = self::GATE_ARCH;
        $placement->create('scenery', $arch, $floor["$ax,$ay"], $archLabel, $archSprite);
        $report = ['Niveau ' . UnderworldService::ELYSIUM_LEVEL . ' : la porte des enfers au-dessus de la sortie.'];

        $type = self::PAVILION_TYPE;
        [$px, $py] = $pavilion;
        if ($this->db->fetchOne('SELECT 1 FROM races WHERE name = ?', [$type]) === false) {
            return [...$report, 'Pas de type « ' . $type . ' » : migration à passer, Pavillon de Charon non posé.'];
        }
        // As a building, with its row and its dialogue: the keeping counter
        (new BuildingService())->place($type, (object) ['x' => $px, 'y' => $py, 'z' => UnderworldService::ELYSIUM_LEVEL, 'plan' => $plan]);

        return [...$report, 'Niveau ' . UnderworldService::ELYSIUM_LEVEL . " : le Pavillon de Charon en $px,$py."];
    }

    /**
     * The Fields' plazas, as in the Praetorium: on each outer isle a
     * fountain at the centre (not on the Pavillon's), statues and pillars
     * around its edge; pillars framing the gate on the central isle;
     * torches spaced along the ring. Only on isle cells, before the roads
     * and the growth of flowers.
     *
     * @param array<string, int> $floor "x,y" => coords id of the Fields' floor
     * @param array<string, bool> $cells "x,y" => whether a bridge
     * @param list<array{float, float, float}> $isles centre and radius, the central one first, the Pavillon's second
     */
    private function decoratePlazas(string $plan, array $floor, array $cells, array $isles): string
    {
        $z = UnderworldService::ELYSIUM_LEVEL;
        $buildings = new BuildingService();
        $placed = 0;
        $put = function (string $type, int $x, int $y) use ($buildings, $floor, $cells, $plan, $z, &$placed): void {
            if (!isset($floor["$x,$y"]) || ($cells["$x,$y"] ?? true) || $this->db->fetchOne('SELECT 1 FROM races WHERE name = ?', [$type]) === false) {
                return;
            }
            try {
                $buildings->place($type, (object) ['x' => $x, 'y' => $y, 'z' => $z, 'plan' => $plan]);
                $placed++;
            } catch (\Throwable) {
                // An occupied or blocked cell: the plaza does without
            }
        };
        $fountains = [];
        foreach ($isles as $k => [$cx, $cy, $r]) {
            [$ix, $iy] = [(int) round($cx), (int) round($cy)];
            $edge = max(2, (int) floor($r) - 1);
            if ($k === 0) {
                foreach ([[-3, 3], [4, 3], [-3, -2], [4, -2]] as [$dx, $dy]) {
                    $put('pilier', $ix + $dx, $iy + $dy);
                }
                continue;
            }
            foreach ([[0, $edge, 'statue_noble'], [0, -$edge, 'statue_noble'], [$edge, 0, 'statue_heroique'], [-$edge, 0, 'statue_heroique']] as [$dx, $dy, $type]) {
                $put($type, $ix + $dx, $iy + $dy);
            }
            $diagonal = max(1, $edge - 1);
            foreach ([[1, 1], [1, -1], [-1, 1], [-1, -1]] as [$sx, $sy]) {
                $put('pilier', $ix + $sx * $diagonal, $iy + $sy * $diagonal);
            }
            if ($k !== 1) {
                foreach ([[0, 0], [1, 0], [0, -1], [1, -1]] as [$dx, $dy]) {
                    if (isset($floor[($ix + $dx) . ',' . ($iy + $dy)])) {
                        $fountains[] = ['eau', $floor[($ix + $dx) . ',' . ($iy + $dy)]];
                    }
                }
            }
        }
        $this->insertRows('map_elements', ['name', 'coords_id'], $fountains);

        // Torches along the ring, every 30 degrees
        $r = UnderworldService::RADIUS[$z] - intdiv(self::FIELDS_RING, 2) - 1;
        for ($a = 0; $a < 360; $a += 30) {
            $put('torche_sol', (int) round(cos(deg2rad($a)) * $r), (int) round(sin(deg2rad($a)) * $r));
        }

        return 'Niveau ' . $z . ' : ' . $placed . ' statues, piliers et torches, ' . intdiv(count($fountains), 4) . ' fontaines.';
    }

    /**
     * @param array<string, int> $floor "x,y" => coords id of the Fields' floor
     * @param array<string, bool> $cells "x,y" => whether a bridge
     */
    private function decorateFields(string $plan, array $floor, array $cells): string
    {
        $taken = array_flip(array_map('intval', $this->db->fetchFirstColumn(
            'SELECT coords_id FROM entity_cells WHERE plan = ? AND z = ?',
            [$plan, UnderworldService::ELYSIUM_LEVEL]
        )));
        $grassNoise = new GroundNoise(self::FIELDS_GRASS[0]);
        $roads = [];
        $grass = [];
        foreach ($floor as $key => $id) {
            if (isset($taken[$id])) {
                continue;
            }
            [$x, $y] = array_map('intval', explode(',', $key));
            [$nx, $ny] = [$x / self::NOISE_SCALE, $y / self::NOISE_SCALE];
            if ($cells[$key] ?? false) {
                $roads[] = ['race' => 'route', 'coordsId' => $id, 'name' => 'Route', 'avatar' => 'img/routes/route.png'];
                continue;
            }
            if ($grassNoise->at($nx, $ny) > self::FIELDS_GRASS[1]) {
                $grass[] = $id;
            }
        }
        foreach (array_chunk($grass, 500) as $chunk) {
            $this->db->executeStatement(
                'UPDATE map_tiles SET name = ? WHERE coords_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                [self::FIELDS_GRASS[2], ...$chunk]
            );
        }
        $placement = new EntityPlacementService($this->db);
        $placement->createMany('route', $roads);

        return 'Niveau ' . UnderworldService::ELYSIUM_LEVEL . ' : ' . count($roads) . ' cases de route, ' . count($grass) . ' d\'herbe.';
    }

    /**
     * The cells of the square around the exit on level $z that $keep wants,
     * their coords created when missing. $keep learns whether the cell
     * already has a coords row (it holds something, or someone went there).
     *
     * @param callable(int, int, bool): bool $keep
     * @return array<string, int> "x,y" => coords id
     */
    private function squareCoords(string $plan, int $z, callable $keep): array
    {
        $r = UnderworldService::RADIUS[$z];
        $existing = $this->db->fetchAllKeyValue(
            "SELECT CONCAT(x, ',', y), id FROM coords WHERE plan = ? AND z = ? AND x BETWEEN ? AND ? AND y BETWEEN ? AND ?",
            [$plan, $z, -$r, $r, -$r, $r]
        );
        $wanted = [];
        $missing = [];
        for ($x = -$r; $x <= $r; $x++) {
            for ($y = -$r; $y <= $r; $y++) {
                if ($keep($x, $y, isset($existing["$x,$y"]))) {
                    $wanted[] = "$x,$y";
                    if (!isset($existing["$x,$y"])) {
                        $missing[] = [$x, $y, $z, $plan];
                    }
                }
            }
        }
        $this->insertRows('coords', ['x', 'y', 'z', 'plan'], $missing);
        $existing = $this->db->fetchAllKeyValue(
            "SELECT CONCAT(x, ',', y), id FROM coords WHERE plan = ? AND z = ? AND x BETWEEN ? AND ? AND y BETWEEN ? AND ?",
            [$plan, $z, -$r, $r, -$r, $r]
        );

        return array_map('intval', array_intersect_key($existing, array_flip($wanted)));
    }

    /**
     * The cells of a line $halfWidth cells thick either side, from one point
     * to another.
     *
     * @param array{float|int, float|int} $from
     * @param array{float|int, float|int} $to
     * @return array<string, array{int, int}> "x,y" => [x, y]
     */
    private static function thickLine(array $from, array $to, int $halfWidth): array
    {
        [$x0, $y0, $x1, $y1] = [$from[0], $from[1], $to[0], $to[1]];
        $steps = max(1, (int) ceil(2 * max(abs($x1 - $x0), abs($y1 - $y0))));
        $cells = [];
        for ($i = 0; $i <= $steps; $i++) {
            [$cx, $cy] = [(int) round($x0 + ($x1 - $x0) * $i / $steps), (int) round($y0 + ($y1 - $y0) * $i / $steps)];
            for ($dx = -$halfWidth; $dx <= $halfWidth; $dx++) {
                for ($dy = -$halfWidth; $dy <= $halfWidth; $dy++) {
                    $cells[($cx + $dx) . ',' . ($cy + $dy)] = [$cx + $dx, $cy + $dy];
                }
            }
        }

        return $cells;
    }

    /**
     * The lava's lanes, free of it: from each stairs straight out to the
     * rim. The labyrinth between them is to be found; once on a lane, it
     * leads to a stairs.
     *
     * @return array<string, array{int, int}>
     */
    private static function lavaLanes(): array
    {
        $rim = UnderworldService::RADIUS[UnderworldService::BOTTOMS_LEVEL];
        $lanes = [];
        foreach (UnderworldService::STAIRS_UP as [$sx, $sy]) {
            $scale = $rim / max(1, hypot($sx, $sy));
            $lanes += self::thickLine([$sx, $sy], [$sx * $scale, $sy * $scale], self::LAVA_LANE_HALF_WIDTH);
        }

        return $lanes;
    }

    /**
     * Within two cells of a stairs, an exit, the temple door or the entry:
     * neither lava nor hole there.
     *
     * @param list<array{int, int}> $cells
     */
    private static function near(int $x, int $y, array $cells): bool
    {
        foreach ($cells as [$cx, $cy]) {
            if (max(abs($x - $cx), abs($y - $cy)) <= 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $columns
     * @param list<list<int|string>> $rows
     */
    private function insertRows(string $table, array $columns, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db->executeStatement(
                'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES '
                . implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($columns), '?')) . ')')),
                array_merge(...$chunk)
            );
        }
    }

    /** The way down, raised with the Tartarus, goes back to the lava and leads into the temple, now on the same plan: no stair shows it */
    private function moveTempleDoor(string $plan): void
    {
        [$x, $y] = self::TEMPLE_DOOR;
        $from = $this->coordsId($x, $y, UnderworldService::TARTARUS_LEVEL, $plan);
        $to = $this->coordsId($x, $y, UnderworldService::BOTTOMS_LEVEL, $plan);
        $this->db->executeStatement(
            "UPDATE map_triggers SET coords_id = ?, params = REPLACE(params, ?, ?) WHERE coords_id = ? AND name = 'tp'",
            [$to, ',' . self::TEMPLE_PLAN, ',' . $plan, $from]
        );
        $this->db->executeStatement("DELETE FROM map_tiles WHERE coords_id IN (?, ?) AND name LIKE 'escalier%'", [$from, $to]);
    }

    /**
     * Level -1 becomes the temple's cavern: a cavern biome over the temple
     * (around the door without it), and the level, which shows only a few
     * cells around 0,0 today, widened to the temple.
     */
    private function templeCavern(int $planId, string $plan, BiomeAdminService $admin): void
    {
        [$x, $y] = self::TEMPLE_DOOR;
        [$typeName, $typeLabel, $name] = self::TEMPLE_CAVERN;
        $r = self::TEMPLE_RADIUS;
        $box = $this->db->fetchNumeric(
            'SELECT l.visible_bounds_min_x, l.visible_bounds_min_y, l.visible_bounds_max_x, l.visible_bounds_max_y
             FROM plan_z_levels l INNER JOIN plans p ON p.id = l.plan_id WHERE p.slug = ? AND l.z = ?',
            [self::TEMPLE_PLAN, UnderworldService::TEMPLE_LEVEL]
        );
        [$x0, $y0, $x1, $y1] = $box !== false && !in_array(null, $box, true)
            ? array_map('intval', $box)
            : [$x - $r, $y - $r, $x + $r, $y + $r];
        $typeId = $this->db->fetchOne('SELECT id FROM biome_types WHERE name = ?', [$typeName]);
        if ($typeId === false) {
            $color = $this->db->fetchOne('SELECT color FROM biome_types WHERE name = ?', [self::CAVERN_LOOK]);
            $typeId = $admin->saveType(0, $typeName, $typeLabel, is_string($color) ? $color : '#5b4a3a');
        }
        $admin->saveAllowedActions((int) $typeId, self::LEVELS[UnderworldService::TARTARUS_LEVEL][5]);
        $biomeId = (int) ($this->db->fetchOne('SELECT id FROM biomes WHERE plan_id = ? AND biome_type_id = ? AND z_min = ?', [$planId, $typeId, UnderworldService::TEMPLE_LEVEL]) ?: 0);
        // The outline runs on cell corners: one past the last cell
        [$ex, $ey] = [$x1 + 1, $y1 + 1];
        $admin->saveBiome($biomeId, $plan, (int) $typeId, $name, "$x0,$y0 $ex,$y0 $ex,$ey $x0,$ey", 0, null, UnderworldService::TEMPLE_LEVEL, UnderworldService::TEMPLE_LEVEL);
        $this->db->executeStatement(
            'INSERT INTO plan_z_levels (plan_id, z, name, map_unavailable, visible_bounds_min_x, visible_bounds_max_x, visible_bounds_min_y, visible_bounds_max_y, chests_allowed)
             VALUES (?, ?, ?, 0, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE name = VALUES(name), visible_bounds_min_x = LEAST(COALESCE(visible_bounds_min_x, VALUES(visible_bounds_min_x)), VALUES(visible_bounds_min_x)),
                visible_bounds_max_x = GREATEST(COALESCE(visible_bounds_max_x, VALUES(visible_bounds_max_x)), VALUES(visible_bounds_max_x)),
                visible_bounds_min_y = LEAST(COALESCE(visible_bounds_min_y, VALUES(visible_bounds_min_y)), VALUES(visible_bounds_min_y)),
                visible_bounds_max_y = GREATEST(COALESCE(visible_bounds_max_y, VALUES(visible_bounds_max_y)), VALUES(visible_bounds_max_y))',
            [$planId, UnderworldService::TEMPLE_LEVEL, $name, $x0, $x1, $y0, $y1]
        );
    }

    /** A stairs tile and its tp from level $from to the same cell on level $to */
    private function putStairs(int $x, int $y, int $from, int $to, string $plan, string $tile): void
    {
        $coordsId = $this->coordsId($x, $y, $from, $plan);
        // The tile is also the ground: a level below lands nobody on rock
        $this->db->executeStatement('DELETE FROM map_tiles WHERE coords_id = ?', [$coordsId]);
        $this->db->insert('map_tiles', ['name' => $tile, 'coords_id' => $coordsId]);
        $this->putTrigger('tp', "$x,$y,$to,$plan", $coordsId);
    }

    /** The trigger on the cell, with these params: added, or its params brought up to date */
    private function putTrigger(string $name, string $params, int $coordsId): void
    {
        if ($this->db->fetchOne('SELECT 1 FROM map_triggers WHERE coords_id = ? AND name = ?', [$coordsId, $name]) === false) {
            $this->db->insert('map_triggers', ['name' => $name, 'coords_id' => $coordsId, 'params' => $params]);

            return;
        }
        $this->db->executeStatement('UPDATE map_triggers SET params = ? WHERE coords_id = ? AND name = ?', [$params, $coordsId, $name]);
    }

    private function coordsId(int $x, int $y, int $z, string $plan): int
    {
        return (int) View::get_coords_id((object) ['x' => $x, 'y' => $y, 'z' => $z, 'plan' => $plan]);
    }
}
