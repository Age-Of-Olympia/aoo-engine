<?php

namespace App\Service;

use App\Entity\BuildingDetails;
use App\Factory\EntityManagerFactory;
use App\Factory\PlayerFactory;
use App\Service\DialogService;
use App\Service\Map\SceneryFootprintDeriver;
use Classes\View;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creation and lookup of buildings — `players` rows with
 * player_type='building' plus their 1:1 `buildings` satellite row.
 *
 * Mirrors Player::put_player(): reserved id range, display id, coords
 * row reuse. The building's max PV comes from its type's
 * non-playable pseudo-race (§4.6) through the untouched caracs
 * pipeline, so damage works with zero new code
 * (putBonus / getRemaining on the legacy Player).
 */
class BuildingService
{
    /** Taken off the roll for each character, and each obstacle, a shot crosses. */
    public const CHARACTER_MALUS = 2;
    public const OBSTACLE_MALUS = 5;

    /**
     * Valeur d'avatar/portrait d'un type sans visuel dédié : vide — le
     * rendu (View.php damier, StructureSheetView) dessine alors le repli
     * « initiales dans un cadre » (\App\Board\BoardImages::structureInitialsAvatar).
     */
    public const NO_IMAGE = '';

    /** Types the editors offer a god for. */
    public const GOD_TYPES = ['altar'];

    private EntityManagerInterface $entityManager;
    private RaceService $raceService;
    private FactionService $factionService;
    private DialogService $dialogService;

    /** Shared by every place() of this instance: an editor import places thousands. */
    private ?\App\Service\Map\EntityTypeFootprintService $footprints = null;

    public function __construct(
        ?RaceService $raceService = null,
        ?FactionService $factionService = null,
        ?DialogService $dialogService = null,
    ) {
        $this->entityManager = EntityManagerFactory::getEntityManager();
        $this->raceService = $raceService ?? new RaceService();
        $this->factionService = $factionService ?? new FactionService();
        $this->dialogService = $dialogService ?? new DialogService();
    }

    /**
     * Démontage COMPLET d'une ligne d'entité : composants, logs (les
     * deux sens de la FK), puis la ligne players — appelé DANS la
     * transaction du site (retrait de bâtiment, reprise/destruction
     * d'objet unique : trois sites, une seule séquence).
     */
    public static function deleteEntityRows(\Doctrine\DBAL\Connection $conn, int $playerId): void
    {
        // players_options aussi : toute ligne d'option restée sur l'entité
        // (héritage d'anciennes données) bloquait le DELETE par sa FK.
        foreach (['players_bonus', 'players_effects', 'players_items', 'players_options'] as $table) {
            $conn->executeStatement("DELETE FROM {$table} WHERE player_id = ?", [$playerId]);
        }
        // Kills et assists référencent players des deux côtés : une entité
        // qui a COMBATTU (assist enregistré sur elle) bloquait le DELETE.
        foreach (['players_logs', 'players_kills', 'players_assists'] as $table) {
            $conn->executeStatement("DELETE FROM {$table} WHERE player_id = ? OR target_id = ?", [$playerId, $playerId]);
        }
        $conn->executeStatement('DELETE FROM players WHERE id = ?', [$playerId]);
    }

    /**
     * Ligne de tir entre deux points du même plan : les cases traversées
     * (Bresenham, extrémités exclues) et le premier obstacle — toute
     * entité dont la race arrête les projectiles
     * (races.blocks_projectiles : les structures par défaut, un
     * personnage seulement si sa race est cochée — par défaut les tirs
     * passent). Les ressources en font partie depuis leur conversion :
     * arbre, pilier, statue arrêtent la flèche parce que leur type le dit,
     * et non plus parce qu'ils vivaient dans une table à part. Sert au refus
     * du tir (DistanceCompute) et à l'affichage de la trajectoire sur le
     * damier (observe).
     *
     * @return array{tiles: list<array{int,int}>, blocker: ?array{int,int}, blockerName: ?string, blockers: list<array{int,int}>, path: list<array{int,int}>, characters: list<array{int,int}>, obstacles: list<array{int,int}>, characterMalus: int, obstacleMalus: int, passWall: bool}
     */
    public function lineOfFireReport(object $from, object $to, ?int $targetEntityId = null, bool $passWall = false): array
    {
        $tiles = \App\Action\Combat\LineOfFire::tilesBetween(
            (int) $from->x, (int) $from->y, (int) $to->x, (int) $to->y
        );

        if ($tiles === [] || ($from->plan ?? '') !== ($to->plan ?? '') || (int) ($from->z ?? 0) !== (int) ($to->z ?? 0)) {
            return [
                'tiles' => $tiles, 'blocker' => null, 'blockerName' => null, 'blockers' => [],
                'path' => [], 'characters' => [], 'obstacles' => [],
                'characterMalus' => 0, 'obstacleMalus' => 0, 'passWall' => $passWall,
            ];
        }

        $conn = $this->entityManager->getConnection();
        $pairs = [];
        $tileParams = [(int) ($from->z ?? 0), (string) $from->plan];
        foreach ($tiles as [$x, $y]) {
            $pairs[] = '(c.x = ? AND c.y = ?)';
            $tileParams[] = $x;
            $tileParams[] = $y;
        }
        $tileFilter = 'c.z = ? AND c.plan = ? AND (' . implode(' OR ', $pairs) . ')';

        $blockersByTile = [];

        $blockingBy = (new \App\Service\ObstructionService($conn, $this->raceService))
            ->projectileBlockingTypeNames();

        // The same opening governs step and shot. Doors are race types only,
        // so the discriminator guards against homonymous items. Characters
        // are gathered separately: they can be crossed and add roll malus.
        $doors = $this->raceService->getDoorRaceNames();

        $cellSays = static fn(bool $verdict): array => array_keys(array_filter(
            \App\Service\Map\EntityCellService::SHOT_VERDICTS,
            static fn(bool $v): bool => $v === $verdict
        ));

        // An entity screens every cell it HOLDS, not just the one it
        // stands on: a 2×2 wall used to stop arrows on a quarter of
        // itself. A cell whose role decides the shot is taken at its
        // word; the others (`part`, `block`) defer to their type.
        /* A construction SITE screens nothing: bare posts and scaffolds
         * let the arrow through — while still blocking the step. The
         * satellite row is the state; the last stone removes it and the
         * finished walls start screening. */
        $rows = $conn->fetchAllAssociative(
            'SELECT c.x, c.y, p.id, p.name
             FROM players p
             JOIN entity_cells ec ON ec.player_id = p.id
             JOIN coords c ON c.id = ec.coords_id
             LEFT JOIN construction_sites cs ON cs.player_id = p.id
             WHERE ' . $tileFilter . '
               AND cs.player_id IS NULL
               AND ec.role NOT IN (' . self::placeholders($cellSays(false)) . ')
               AND NOT (p.is_open = 1 AND p.player_type <> ? AND p.race IN (' . self::placeholders($doors) . '))
               AND p.player_type NOT IN (\'real\', \'tutorial\', \'npc\') AND p.player_type IS NOT NULL
               AND (
                    ec.role IN (' . self::placeholders($cellSays(true)) . ')
                 OR (p.player_type <> ? AND p.race IN (' . self::placeholders($blockingBy['race']) . '))
                 OR (p.player_type =  ? AND p.race IN (' . self::placeholders($blockingBy['item']) . '))
               )',
            array_merge(
                $tileParams,
                $cellSays(false),
                [\App\Service\ObstructionService::ITEM_TYPE],
                $doors ?: [''],
                $cellSays(true),
                [\App\Service\ObstructionService::ITEM_TYPE],
                $blockingBy['race'] ?: [''],
                [\App\Service\ObstructionService::ITEM_TYPE],
                $blockingBy['item'] ?: ['']
            )
        );
        /* A target does not screen itself. With a single cell the
         * question did not arise — that cell is an endpoint, excluded
         * from the corridor — but a multi-cell object stopped a shot
         * meant for it as soon as a far cell was aimed at. */
        $ownCells = $targetEntityId === null ? [] : $this->cellKeysOf($targetEntityId);

        foreach ($rows as $row) {
            $key = $row['x'] . ',' . $row['y'];

            if (!isset($ownCells[$key])) {
                $blockersByTile[$key][(int) $row['id']] = (string) $row['name'];
            }
        }

        $solidGround = new \App\Service\Map\SolidGroundService($conn);
        $solid = $solidGround->solidAmong((string) $from->plan, (int) ($from->z ?? 0), $tiles);
        foreach (array_keys($solid) as $key) {
            // A full material cell has no entity id, so use its coordinate as
            // a stable obstacle id for path scoring and de-duplication.
            $blockersByTile[$key]['solid:' . $key] = '';
        }

        // An invisible character is neither reported nor counted: the malus alone would give it away.
        $charactersByTile = [];
        $characters = $conn->fetchAllAssociative(
            'SELECT c.x, c.y, p.id, p.name
               FROM players p
               JOIN coords c ON c.id = p.coords_id
              WHERE ' . $tileFilter . " AND (p.player_type IN ('real', 'tutorial', 'npc') OR p.player_type IS NULL)
                AND NOT EXISTS (SELECT 1 FROM players_options o WHERE o.player_id = p.id AND o.name = 'invisibleMode')",
            $tileParams
        );
        foreach ($characters as $character) {
            if ($targetEntityId !== null && (int) $character['id'] === $targetEntityId) {
                continue;
            }
            $key = $character['x'] . ',' . $character['y'];
            $charactersByTile[$key][(int) $character['id']] = (string) $character['name'];
        }

        /* A shot passes if some traversal is CLEAR — the shooter threads
         * through — unless this action is configured to pass walls. Asking it per CELL ("is this one on both traversals?")
         * does not compose: each cell of a three-wide base is individually
         * avoidable, no traversal avoids them all, and the shot went through
         * the wall. On exact 1:2 slopes the intersection was even empty, so
         * nothing could block at all. */
        $evaluations = [];
        foreach (\App\Action\Combat\LineOfFire::paths(
            (int) $from->x, (int) $from->y, (int) $to->x, (int) $to->y
        ) as $path) {
            $pathCharacters = [];
            $pathObstacles = [];
            $hit = null;

            foreach ($path as $tile) {
                $key = $tile[0] . ',' . $tile[1];
                foreach ($charactersByTile[$key] ?? [] as $id => $name) {
                    $pathCharacters[$id] ??= ['name' => $name, 'tile' => $tile];
                }
                foreach ($blockersByTile[$key] ?? [] as $id => $name) {
                    // A projectile-blocking character gets the character
                    // malus only, not a second obstacle malus.
                    if (!isset($charactersByTile[$key][$id])) {
                        $pathObstacles[$id] ??= ['name' => $name, 'tile' => $tile];
                    }
                }
                if ($hit === null && isset($blockersByTile[$key])) {
                    $hit = $tile;
                }
            }

            $evaluations[] = [
                'path' => $path,
                'hit' => $hit,
                'characters' => array_values($pathCharacters),
                'obstacles' => array_values($pathObstacles),
                'penalty' => count($pathCharacters) * self::CHARACTER_MALUS + ($passWall ? count($pathObstacles) * self::OBSTACLE_MALUS : 0),
            ];
        }

        $clearPaths = array_values(array_filter(
            $evaluations,
            static fn (array $evaluation): bool => $passWall || $evaluation['hit'] === null
        ));
        $candidates = $clearPaths !== [] ? $clearPaths : $evaluations;
        usort($candidates, static fn (array $left, array $right): int => $left['penalty'] <=> $right['penalty']);
        $chosen = $candidates[0];
        $blocked = !$passWall && $clearPaths === [];

        $first = null;
        $blockerName = null;
        if ($blocked) {
            $hits = array_values(array_filter(array_map(
                static fn (array $evaluation): ?array => $evaluation['hit'],
                $evaluations
            )));
            if ($hits !== []) {
                $first = self::nearestAlongTheShot($hits, $from, $to);
                foreach ($blockersByTile[$first[0] . ',' . $first[1]] ?? [] as $name) {
                    if ($name !== '') {
                        $blockerName = $name;
                        break;
                    }
                }
                if ($blockerName === null) {
                    $blockerName = (new \App\Service\Map\MaterialService($conn))->at((object) [
                        'x' => $first[0],
                        'y' => $first[1],
                        'z' => $from->z,
                        'plan' => $from->plan,
                    ])['label'];
                }
            }
        }

        /* The dots are one per OBSTACLE, and the two traversals each stop at
         * their own first one: a corridor holding three walls in a row named
         * at most two cells, and one single cell whenever both traversals
         * met the same wall — which is most of the time. The screen promises
         * a mark on everything in the way, so the list is the whole corridor
         * that screens, in trajectory order. The impact point stays the
         * nearest hit: that is where the trace turns red. */
        $blockers = [];

        if ($blocked) {
            foreach ($tiles as $tile) {
                if (isset($blockersByTile[$tile[0] . ',' . $tile[1]])) {
                    $blockers[] = $tile;
                }
            }
        }

        $coordinates = static fn (array $entries): array => array_map(
            static fn (array $entry): array => $entry['tile'],
            $entries
        );
        $crossedCharacters = $coordinates($chosen['characters']);
        $crossedObstacles = $coordinates($chosen['obstacles']);

        return [
            'tiles' => $tiles,
            'blocker' => $first,
            'blockerName' => $blockerName,
            'blockers' => $blockers,
            'path' => $chosen['path'],
            'characters' => $crossedCharacters,
            'obstacles' => $crossedObstacles,
            'characterMalus' => count($crossedCharacters) * self::CHARACTER_MALUS,
            'obstacleMalus' => $passWall ? count($crossedObstacles) * self::OBSTACLE_MALUS : 0,
            'passWall' => $passWall,
        ];
    }

    /**
     * The tiles an entity holds, keyed "x,y", for excluding it from its own
     * line of fire.
     *
     * @return array<string, true>
     */
    private function cellKeysOf(int $entityId): array
    {
        $keys = [];

        foreach ((new \App\Service\Map\EntityCellService($this->entityManager->getConnection()))->cellsOf($entityId) as $cell) {
            $keys[$cell['x'] . ',' . $cell['y']] = true;
        }

        return $keys;
    }

    /**
     * The blocker whose projection on the shot line is closest to the shooter.
     *
     * @param non-empty-list<array{int, int}> $blockers
     * @return array{int, int}
     */
    private static function nearestAlongTheShot(array $blockers, object $from, object $to): array
    {
        $dx = (int) $to->x - (int) $from->x;
        $dy = (int) $to->y - (int) $from->y;

        $along = static fn(array $tile): int =>
            ($tile[0] - (int) $from->x) * $dx + ($tile[1] - (int) $from->y) * $dy;

        $nearest = $blockers[0];

        foreach ($blockers as $tile) {
            if ($along($tile) < $along($nearest)) {
                $nearest = $tile;
            }
        }

        return $nearest;
    }

    /** What a building under construction looks like, whatever it will become. */
    public static function siteImage(bool $large): string
    {
        return $large ? 'img/ui/view/chantier_grand.png' : 'img/ui/view/chantier_petit.png';
    }

    /** Whether $path is an image of the type's stock (img/avatars/<type>/), present on disk. */
    public static function isStockImage(string $type, string $path): bool
    {
        return $path === 'img/avatars/' . $type . '/' . basename($path)
            && is_file(dirname(__DIR__, 2) . '/' . $path);
    }

    /**
     * What an instance shows, and the image it keeps: its own stock image
     * (players.portrait) while that image exists, else the type's; the
     * type's _broken sprite while damaged, else its _open sprite while an
     * open door — the first of them the type has art for. Damage wins: a
     * wrecked door shows its wreck, open or not.
     *
     * @return array{0: string, 1: string} [avatar, base image]
     */
    private static function spriteOf(string $type, string $portrait, bool $broken, bool $open = false): array
    {
        $plain = self::resolveAvatar($type);
        $base = self::isStockImage($type, $portrait) ? $portrait : $plain;

        if ($broken && ($sprite = self::resolveAvatar($type, '_broken')) !== $plain) {
            return [$sprite, $base];
        }
        if ($open && ($sprite = self::resolveAvatar($type, '_open')) !== $plain) {
            return [$sprite, $base];
        }

        return [$base, $base];
    }

    /** Whether the entity shows its type's _open sprite: an open door or storage. */
    private function showsOpen(?\App\Interface\LockableInterface $type, int $isOpen): bool
    {
        return $isOpen === 1 && $type !== null && LockService::hasOpenSprite($type);
    }

    /**
     * Sprite of a structure type, in fallback order: the sprite stitched
     * from its pieces (img/walls/{type}_{n}.png) → dedicated avatar
     * (img/avatars/{type}.webp) → the FIRST image of the type's stock
     * (img/avatars/{type}/, admin → Bâtiments → Images — same thumbnail
     * as the admin lists, one visual everywhere) → the picture in the
     * kind's folder (img/foregrounds/{type}.png for a decor) → the map-wall
     * sprite of the same name (img/walls/{type}.png — a built mur_bois
     * looks like a mur_bois) → the generic placeholder. View.php renders
     * players.avatar directly. A state variant ('_broken', '_open') is
     * looked up in the flat files only, first the one the admin uploads
     * (RaceImageService::statePath), and falls back to the base sprite.
     */
    public static function resolveAvatar(string $type, string $variant = ''): string
    {
        $root = dirname(__DIR__, 2);

        $candidates = $variant === '' ? [] : ['img/avatars/' . $type . $variant . '.png'];
        $candidates[] = 'img/avatars/' . $type . $variant . '.webp';
        if ($variant === '') {
            // A type cut in pieces (img/walls/{type}_{n}.png) shows the
            // sprite stitched from them, as a scenery figure does.
            $composed = (new \App\Service\Map\EntitySpriteService())->spriteOf($type);
            if ($composed !== null) {
                array_unshift($candidates, $composed);
            }

            // Le stock n'a pas de variantes d'état : _broken et _open
            // sont servies par les fichiers plats seulement.
            try {
                $stock = (new RaceImageService())->firstImagePath(\App\Enum\ImageType::AVATAR, $type);
            } catch (\RuntimeException) {
                $stock = null; // nom hors canon (PNJ legacy…) : pas de stock
            }
            if ($stock !== null) {
                $candidates[] = $stock;
            }
        }
        // A decor's own picture lives in its kind's folder (img/foregrounds).
        $kindDir = (new \App\Service\Map\EntitySpriteService())->imageDirOf($type);
        if ($kindDir !== null && $kindDir !== 'walls') {
            $candidates[] = 'img/' . $kindDir . '/' . $type . $variant . '.png';
        }
        $candidates[] = 'img/walls/' . $type . $variant . '.png';

        foreach ($candidates as $candidate) {
            if (is_file($root . '/' . $candidate)) {
                return $candidate;
            }
        }

        return $variant !== '' ? self::resolveAvatar($type) : self::NO_IMAGE;
    }

    /** The name players read for a buildable type: its structure's label, else its object's. */
    public static function typeLabel(string $type): string
    {
        $race = (new RaceService())->getRaceByName($type);

        return $race?->isStructureKind() === true
            ? $race->getLabel()
            : ItemInstanceService::catalogLabel(EntityManagerFactory::getEntityManager()->getConnection(), $type);
    }

    /** The catalogue chest (items.lockable) this type names, or null. */
    public static function chestItemId(string $type): ?int
    {
        $id = EntityManagerFactory::getEntityManager()->getConnection()
            ->fetchOne('SELECT id FROM items WHERE name = ? AND lockable = 1', [$type]);

        return $id === false ? null : (int) $id;
    }

    /**
     * Place a building of the given type on the map.
     *
     * The type is a races row of kind 'structure' (the races table is the
     * catalog of entity base stats); it lands in players.race like any
     * entity — no duplicate "archetype" storage.
     *
     * @param string      $type     structure-kind race name ('palissade', …)
     * @param object      $goCoords stdClass {x, y, z, plan} — the target tile
     * @param int|null    $ownerId  players.id of the owning character, if any
     * @param string      $faction  faction CODE from the catalog, '' = neutral
     * @param string|null $name     display name; defaults to the race label
     * @param string|null $image one of the type's stock images (editor brush,
     *                         admin) ; null or unknown = the type's first image
     * @param bool $asConstructionSite the player's construire gesture: a type
     *                         declaring work (build_work > 0) is then born a
     *                         SITE — admin and editor placements keep raising
     *                         finished buildings
     *
     * @return int the new building's players.id (ENTITY_ID_RANGES['building'])
     *
     * @throws \InvalidArgumentException on unknown/non-structure type,
     *                                   unknown faction code or unknown owner
     */
    /**
     * Why this type cannot stand at this origin, naming the first refused
     * cell; null when every cell is buildable. Run under place()'s lock, and
     * before payment by BuildSiteCondition.
     */
    public static function siteRefusal(
        \Doctrine\DBAL\Connection $conn,
        string $type,
        object $origin,
        bool $overScenery = false,
        ?\App\Service\Map\EntityTypeFootprintService $footprints = null
    ): ?string {
        $occupancy = new \App\Service\Map\TileOccupancyService($conn);
        $solidGround = new \App\Service\Map\SolidGroundService($conn);
        $rules = new \App\Service\Map\BiomeRulesService($conn);

        /* Every cell of the type's cut-out, from the same source syncCells
         * lays them from: a 2×2 édifice claims four cells, not just the origin. */
        $footprint = ($footprints ?? new \App\Service\Map\EntityTypeFootprintService())->catalogue()[$type] ?? null;
        $cells = $footprint === null
            ? [[(int) $origin->x, (int) $origin->y]]
            : $footprint->cellsAround((int) array_key_first($footprint->offsets()), (int) $origin->x, (int) $origin->y);

        $anyBiome = (new \App\Cooking\CookingPlaces($conn))->isBuiltInAnyBiome($type);

        foreach ($cells as [$cellX, $cellY]) {
            $cellCoordsId = (int) View::get_coords_id((object) [
                'x' => $cellX, 'y' => $cellY, 'z' => (int) $origin->z, 'plan' => (string) $origin->plan,
            ]);
            $conn->fetchOne('SELECT id FROM players WHERE coords_id = ? FOR UPDATE', [$cellCoordsId]);

            // An animator composes the map: only a player has to dig first
            $cell = (object) ['x' => $cellX, 'y' => $cellY, 'z' => $origin->z, 'plan' => $origin->plan];
            $refusal = $overScenery ? null : ($anyBiome ? null : $rules->buildRefusal($cell))
                ?? ($solidGround->isSolid($cell) ? \App\Service\Map\SolidGroundService::REFUSAL : null);
            $refusal ??= $occupancy->buildRefusal($cellCoordsId, $overScenery);
            if ($refusal !== null) {
                return "Case ({$cellX}, {$cellY}, {$origin->plan}) : " . lcfirst($refusal);
            }
        }

        return null;
    }

    public function place(
        string $type,
        object $goCoords,
        ?int $ownerId = null,
        string $faction = '',
        ?string $name = null,
        bool $overScenery = false,
        bool $asConstructionSite = false,
        ?string $image = null
    ): int {
        // A chest is the object itself, never a building, even when a race
        // carries its name: a building has no instance to hold its contents.
        $chestItemId = self::chestItemId($type);
        if ($chestItemId !== null) {
            $id = (new ItemInstanceService())->installFromCatalogAt(
                $chestItemId,
                (int) View::get_coords_id($goCoords),
                null,
                $ownerId,
                $faction
            );
            \App\Service\Map\BoardChanges::cell($goCoords);
            (new AuditService())->addAuditLog("BuildingService::place {$type} #{$id} (object) at ({$goCoords->x},{$goCoords->y},{$goCoords->plan})");

            return $id;
        }

        $race = $this->raceService->getRaceByName($type);
        if ($race === null) {
            throw new \InvalidArgumentException(
                "Type inconnu : '{$type}' (aucune entrée de ce nom au catalogue races)."
            );
        }
        /* La CLASSE tranche, plus la colonne `kind` : un type qui n'est pas une
         * structure ne peut pas être posé, et l'analyse statique le sait — ce
         * qui rend lisible, plus bas, la lecture de son inscription par défaut. */
        if (!$race instanceof \App\Entity\StructureType) {
            throw new \InvalidArgumentException(
                "'{$type}' n'est pas un type de structure — une race de personnage ne peut pas être posée en bâtiment."
            );
        }
        /* A decor or a resource laid here would become a building row (Tiled
         * buildings layer, web editor): only the building family goes through. */
        if ($race->familyKey() !== \App\Entity\Race::FAMILY_BUILDING) {
            throw new \InvalidArgumentException(
                "'{$type}' n'est pas un type de bâtiment (catégorie {$race->getStructureNature()}) : posez-le sur sa propre couche."
            );
        }

        if ($faction !== '' && $this->factionService->getFactionByCode($faction) === null) {
            throw new \InvalidArgumentException("Faction inconnue : '{$faction}'.");
        }

        $conn = $this->entityManager->getConnection();

        if ($ownerId !== null) {
            $ownerExists = $conn->fetchOne('SELECT id FROM players WHERE id = ?', [$ownerId]);
            if ($ownerExists === false) {
                throw new \InvalidArgumentException("Propriétaire inconnu : joueur #{$ownerId}.");
            }
        }

        $id = getNextEntityId('building');
        $displayId = getNextDisplayId('building');
        $coordsId = View::get_coords_id($goCoords);

        // Un id recyclé (fixture de test, entité retirée hors remove())
        // peut laisser de vieux caches par-entité : sans purge, le
        // nouveau bâtiment ressert l'IDENTITÉ du précédent (get_data lit
        // le .json avant la base).
        \App\Service\Map\BoardChanges::viewer($id);

        $avatar = $image !== null && self::isStockImage($type, $image) ? $image : self::resolveAvatar($type);

        // Une seule transaction pour la paire players + buildings : un échec
        // du satellite ne doit pas laisser une ligne players orpheline qui
        // occupe la case sans apparaître dans listBuildings(). La case doit
        // être LIBRE (ni entité, ni mur) — vérifié ici, source unique de la
        // règle, sous verrou pour resserrer la fenêtre concurrente.
        $footprints = $this->footprints ??= new \App\Service\Map\EntityTypeFootprintService($conn);

        $conn->transactional(function ($conn) use ($id, $displayId, $name, $race, $type, $avatar, $coordsId, $ownerId, $faction, $goCoords, $overScenery, $footprints): void {
            /* Le verrou reste ICI : c'est lui qui resserre la fenêtre entre
             * deux poses concurrentes, et il doit vivre dans la transaction.
             * La RÈGLE, elle, est partie dans TileOccupancyService avec les
             * deux autres questions d'occupation. */
            $refusal = self::siteRefusal($conn, $type, $goCoords, $overScenery, $footprints);
            if ($refusal !== null) {
                throw new \InvalidArgumentException($refusal);
            }

            $conn->executeStatement(
                /* L'inscription vient de la NATURE de l'objet
                 * (races.default_text), vide par défaut : un bâtiment
                 * neuf n'a rien d'écrit dessus. Il faut le poser
                 * explicitement, la colonne ayant pour défaut « Je suis
                 * nouveau, frappez-moi! » — qui a du sens pour un
                 * personnage naissant et aucun pour un mur. */
                'INSERT INTO players
                    (id, player_type, display_id, name, race, avatar, portrait, coords_id, slot, registerTime, text)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $id,
                    'building',
                    $displayId,
                    $name ?? $race->getLabel(),
                    $type,
                    $avatar,
                    $avatar,
                    $coordsId,
                    \App\Service\Map\EntityLocationService::SLOT_INSTALLED,
                    time(),
                    $race->getDefaultText(),
                ]
            );

            /* The structure's cells: its origin, plus whatever its type's
             * cut-out adds around it. A type without one holds a single cell. */
            (new \App\Service\Map\EntityCellService($conn))->syncCells((int) $id, $footprints);

            // The type's default dialogue, copied like its inscription.
            $conn->executeStatement(
                'INSERT INTO buildings (player_id, build_state, dialog) VALUES (?, ?, ?)',
                [$id, BuildingDetails::STATE_BUILT, $race->getDefaultDialog()]
            );

            if ($faction !== '') {
                $conn->executeStatement('UPDATE players SET faction = ? WHERE id = ?', [$faction, $id]);
            }

            // Le propriétaire est porté par l'entité, comme pour tout ce qui
            // peut appartenir à quelqu'un.
            if ($ownerId !== null) {
                $conn->executeStatement('UPDATE players SET owner_id = ? WHERE id = ?', [$ownerId, $id]);
            }
        });

        /* Only a player's `construire` gesture enrols a construction in
         * decay, and $asConstructionSite is exactly that gesture — admin and
         * editor placements never pass it. Provenance is known HERE and
         * nowhere later: a finished site cannot tell how it was raised.
         * A site carries its row while still being built; the decay pass
         * leaves it alone until the last stone. */
        if ($asConstructionSite) {
            (new \App\Service\Decay\StructureDecayService())->enrol($id);
        }

        // Doors start open (is_open defaults to 1).
        if ($race->isDoor()) {
            $this->refreshWoundSprite($id);
        }

        if ($asConstructionSite && $race->getBuildWork() > 0) {
            (new ConstructionSiteService())->open($id, $race->getBuildWork());
        }

        // Le damier de chaque joueur est un SVG caché : invalider le
        // voisinage pour que le bâtiment apparaisse sans attendre un
        // déplacement.
        \App\Service\Map\BoardChanges::cell($goCoords);

        (new AuditService())->addAuditLog("BuildingService::place {$type} #{$id} at ({$goCoords->x},{$goCoords->y},{$goCoords->plan})");

        return $id;
    }

    /**
     * The building's satellite row, or null when the id is not a building.
     */
    public function getDetails(int $playerId): ?BuildingDetails
    {
        return $this->entityManager->find(BuildingDetails::class, $playerId);
    }

    /**
     * Seuil de fermeture sur dégâts, en % de PV restants : en dessous, le
     * bâtiment est fermé (dialogue tu) — aligné sur le seuil du sprite
     * « brisé » des murs legacy (moitié des PV).
     */
    public const CLOSED_BELOW_PV_PCT = 50;

    /**
     * The one closure a LATCH explains — every other closureReason()
     * answer (ruin, construction, damage) jams the lock: the state
     * shuts the thing, no hand reopens it.
     */
    public const CLOSED_BY_HAND = 'fermé volontairement';

    /**
     * Pourquoi cette entité est-elle fermée — ou null si elle est OUVERTE.
     * Source unique de la règle d'ouverture (observe, HUD, admin) : ce qui est
     * fermé tait son dialogue.
     *
     * La fermeture volontaire se lit sur l'ENTITÉ, si bien que la règle vaut
     * déjà pour ce qui n'a pas de satellite de bâtiment. L'état de
     * construction reste propre au bâtiment : un exemplaire n'est jamais à
     * demi forgé — et la quantité de travail existe désormais, portée par
     * le satellite construction_sites (ConstructionSiteService).
     *
     * @param int $pvPct PV restants en % (l'appelant les a déjà —
     *                   observe.php les calcule pour le voile de dégâts)
     */
    public function closureReason(int $entityId, ?BuildingDetails $details, int $pvPct): ?string
    {
        if ($details !== null && $details->getBuildState() === BuildingDetails::STATE_RUIN) {
            return 'en ruine';
        }
        if ($details !== null && $details->getBuildState() === BuildingDetails::STATE_CONSTRUCTION) {
            return 'en construction';
        }
        if ($pvPct < self::CLOSED_BELOW_PV_PCT) {
            return 'endommagé';
        }
        /* Fermée volontairement seulement si elle PEUT l'être : un mur dont
         * le drapeau traînerait à zéro ne se déclare pas fermé, il n'a pas de
         * porte à fermer. */
        if (!$this->isEntityOpen($entityId) && (new LockService())->isLockable($entityId)) {
            return self::CLOSED_BY_HAND;
        }

        return null;
    }

    /**
     * La même règle de fermeture, calculée depuis la seule entité — pour
     * les appelants qui n'ont pas déjà les PV sous la main (gardes
     * d'accès, recherche de bâtiment ouvert).
     */
    public function closureReasonOf(int $entityId): ?string
    {
        $legacy = PlayerFactory::legacy($entityId);
        $legacy->get_data();
        $legacy->get_caracs();
        $maxPv = (int) ($legacy->caracs->pv ?? 0);
        $pvPct = $maxPv > 0 ? (int) floor($legacy->getRemaining('pv') / $maxPv * 100) : 100;

        return $this->closureReason($entityId, $this->getDetails($entityId), $pvPct);
    }

    /**
     * Refus de comptoir : la cible est un BÂTIMENT fermé — ou null (pas un
     * bâtiment, ou ouvert). Partagé par les gardes d'accès Market et
     * WarSchool : l'URL directe ne contourne pas la fiche, qui tait déjà
     * le dialogue d'un bâtiment fermé (StructureSheetView).
     */
    public function closedCounterNotice(\Classes\Player $target): ?string
    {
        if ((($target->get_data(false)->player_type) ?? 'real') !== 'building') {
            return null;
        }

        $closure = $this->closureReasonOf((int) $target->id);
        if ($closure === null) {
            return null;
        }

        return 'Fermé' . ($closure !== self::CLOSED_BY_HAND ? ' (' . $closure . ')' : '') . ' — personne ne répond.';
    }

    /**
     * L'entité tient-elle ce comptoir — et, si demandé, cet ONGLET ?
     * C'est un BÂTIMENT dont le dialogue mène à l'écran
     * (« merchant.php », « warschool.php »), voire au drapeau (`bank`,
     * `bids`, `melee`…).
     *
     * Le rôle n'est plus une option de personne : le dialogue du
     * bâtiment fait foi, une seule source pour les gardes d'accès, la
     * carte de la case, les corps de page et les API d'écriture.
     */
    public function servesCounter(int $entityId, string $script, ?string $tab = null): bool
    {
        $details = $this->getDetails($entityId);
        if ($details === null) {
            return false;
        }

        return $this->dialogService->opensScreen($details->getDialog(), $script, $tab);
    }

    /**
     * The nearest OPEN building around a cell — or why the way is barred.
     *
     * Every cell the building holds counts for the distance (a 2×2 forge
     * is reachable from each of its sides), Chebyshev like every range in
     * the game. An empty type list accepts any building type. The one
     * closure rule answers for the state; the nearest shut candidate
     * lends the refusal its reason.
     *
     * @param array<int, string> $typeNames races.name codes (kind building)
     * @return array{open: ?int, shut: ?string}
     */
    public function openBuildingNearby(object $coords, array $typeNames, int $range): array
    {
        $x = (int) $coords->x;
        $y = (int) $coords->y;

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT ec.player_id AS id, p.race,
                    MIN(GREATEST(ABS(c.x - ?), ABS(c.y - ?))) AS distance
               FROM entity_cells ec
               JOIN coords c ON c.id = ec.coords_id
               JOIN players p ON p.id = ec.player_id
              WHERE p.player_type = \'building\'
                AND c.plan = ? AND c.z = ?
                AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?
              GROUP BY ec.player_id, p.race
              ORDER BY distance ASC, ec.player_id ASC',
            [
                $x, $y,
                (string) $coords->plan, (int) $coords->z,
                $x - $range, $x + $range,
                $y - $range, $y + $range,
            ]
        );

        $shut = null;
        foreach ($rows as $row) {
            if ($typeNames !== [] && !in_array((string) $row['race'], $typeNames, true)) {
                continue;
            }

            $id = (int) $row['id'];
            $reason = $this->closureReasonOf($id);
            if ($reason === null) {
                return ['open' => $id, 'shut' => null];
            }
            $shut ??= $reason;
        }

        return ['open' => null, 'shut' => $shut];
    }

    /**
     * The first BUILT building of one of the given types standing on the
     * plan — the patron-building lookup (RequiresPlanBuilding). The origin
     * cell is enough: plan membership is no matter of footprint. A site or
     * a ruin does not count. Race filtered in PHP — races and players
     * collate differently.
     *
     * @param array<int, string> $typeNames races.name codes; [] accepts any
     */
    public function builtBuildingInPlan(string $plan, array $typeNames): ?int
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT p.id, p.race
               FROM players p
               JOIN buildings b ON b.player_id = p.id
               JOIN coords c ON c.id = p.coords_id
              WHERE p.player_type = 'building' AND b.build_state = ? AND c.plan = ?",
            [BuildingDetails::STATE_BUILT, $plan]
        );

        foreach ($rows as $row) {
            if ($typeNames === [] || in_array((string) $row['race'], $typeNames, true)) {
                return (int) $row['id'];
            }
        }

        return null;
    }

    /**
     * Building entities holding a cell, through their EMPRISE — every cell
     * laid in entity_cells counts, the origin stays as a fallback for an
     * entity whose cells were never synced. The one lookup the editor's
     * erasers share; each applies its own policy to the rows.
     *
     * @return array<int, array{player_id: int, owner_id: ?int, faction: string, build_state: string}>
     */
    public function holdingCell(int $coordsId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT b.player_id, p.owner_id, p.faction, b.build_state
               FROM buildings b
               JOIN players p ON p.id = b.player_id
               LEFT JOIN entity_cells ec ON ec.player_id = p.id
              WHERE p.coords_id = ? OR ec.coords_id = ?',
            [$coordsId, $coordsId]
        );

        return array_map(static fn (array $row): array => [
            'player_id'   => (int) $row['player_id'],
            'owner_id'    => $row['owner_id'] !== null ? (int) $row['owner_id'] : null,
            'faction'     => (string) $row['faction'],
            'build_state' => (string) $row['build_state'],
        ], $rows);
    }

    /**
     * Placed objects (a chest is an item exemplar standing on a cell, with no
     * `buildings` row) holding a cell through their emprise. Intact or worn:
     * wear is a `pv` wound, not a state, so it never hides them.
     *
     * @return array<int, array{player_id: int, owner_id: ?int, faction: string, holds: bool}>
     */
    public function placedObjectsOn(int $coordsId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT p.id AS player_id, p.owner_id, p.faction,
                    EXISTS (SELECT 1 FROM players_items pi WHERE pi.player_id = p.id)
                      OR EXISTS (SELECT 1 FROM players h WHERE h.holder_id = p.id) AS holds
               FROM players p
               LEFT JOIN entity_cells ec ON ec.player_id = p.id
              WHERE p.player_type = ? AND (p.coords_id = ? OR ec.coords_id = ?)',
            [ItemInstanceService::ENTITY_TYPE, $coordsId, $coordsId]
        );

        return array_map(static fn (array $row): array => [
            'player_id' => (int) $row['player_id'],
            'owner_id'  => $row['owner_id'] !== null ? (int) $row['owner_id'] : null,
            'faction'   => (string) $row['faction'],
            'holds'     => (bool) $row['holds'],
        ], $rows);
    }

    /**
     * May $actorId take this building's commands? Refusals speak the
     * words the player reads. Driving asks the household rule — the
     * owner, a member of its faction, and a thing with neither belongs
     * to everyone — plus what the thing itself must be: a playable
     * type, standing, finished, not a ruin.
     */
    public function assertDrivable(int $buildingId, int $actorId): void
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT p.player_type, p.coords_id, p.owner_id, p.faction, b.build_state, r.playable
               FROM players p
               JOIN buildings b ON b.player_id = p.id
               LEFT JOIN races r ON CONVERT(r.name USING utf8mb4) = CONVERT(p.race USING utf8mb4)
              WHERE p.id = ?',
            [$buildingId]
        );

        if ($row === false || (string) $row['player_type'] !== 'building') {
            throw new \RuntimeException('Ce n\'est pas un bâtiment.');
        }
        if (empty($row['playable'])) {
            throw new \RuntimeException('Ce bâtiment ne se pilote pas.');
        }
        if ($row['coords_id'] === null) {
            throw new \RuntimeException('Ce bâtiment ne tient plus debout.');
        }
        if ((string) $row['build_state'] === 'ruin') {
            throw new \RuntimeException('Une ruine ne se pilote pas.');
        }
        if ((new ConstructionSiteService())->isUnderConstruction($buildingId)) {
            throw new \RuntimeException('Un chantier ne se pilote pas.');
        }
        if (!(new LockService())->mayActOn($buildingId, $actorId)) {
            throw new \RuntimeException('Vous n\'êtes pas des siens.');
        }

        /* Within a faction, the RANK says who takes the commands: the
         * owner is at home, everyone else needs the flag. */
        $ownerId = $row['owner_id'] === null ? null : (int) $row['owner_id'];
        if (
            (string) $row['faction'] !== ''
            && $ownerId !== $actorId
            && !$this->factionService->mayManage($actorId, 'driveBuilding')
        ) {
            throw new \RuntimeException('Votre rang ne permet pas de piloter les bâtiments.');
        }
    }

    /** @param list<string> $values */
    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, max(1, count($values)), '?'));
    }

    /** La fermeture volontaire, lue là où elle vit désormais : sur l'entité. */
    private function isEntityOpen(int $entityId): bool
    {
        return (bool) $this->entityManager->getConnection()->fetchOne(
            'SELECT is_open FROM players WHERE id = ?',
            [$entityId]
        );
    }

    /**
     * Édition d'identité d'un bâtiment posé (admin → Bâtiments →
     * Éditer) : nom affiché, description (l'équivalent du « message du
     * jour » des joueurs — players.text, visible sur la carte et la
     * fiche), propriétaire et faction. Les mêmes validations que
     * place() ; le cache par-entité est purgé (get_data lit le .json).
     *
     * @throws \InvalidArgumentException id non-bâtiment, faction ou
     *                                   propriétaire inconnus
     */
    public function updateInfo(int $playerId, string $name, string $text, ?int $ownerId, string $faction): void
    {
        $details = $this->getDetails($playerId);
        if ($details === null) {
            throw new \InvalidArgumentException("#{$playerId} n'est pas un bâtiment.");
        }

        if ($faction !== '' && $this->factionService->getFactionByCode($faction) === null) {
            throw new \InvalidArgumentException("Faction inconnue : '{$faction}'.");
        }

        $conn = $this->entityManager->getConnection();

        if ($ownerId !== null
            && $conn->fetchOne('SELECT id FROM players WHERE id = ?', [$ownerId]) === false) {
            throw new \InvalidArgumentException("Propriétaire inconnu : joueur #{$ownerId}.");
        }

        if ($name === '') {
            $race = $this->raceService->getRaceByName(
                (string) $conn->fetchOne('SELECT race FROM players WHERE id = ?', [$playerId])
            );
            $name = $race !== null ? $race->getLabel() : "Bâtiment #{$playerId}";
        }

        $conn->executeStatement('UPDATE players SET name = ?, text = ? WHERE id = ?', [$name, $text, $playerId]);

        // Le propriétaire vit sur l'entité ; la faction reste au satellite tant
        // que players.faction et buildings.faction ne se sont pas accordées.
        $conn->executeStatement(
            'UPDATE players SET owner_id = ?, faction = ? WHERE id = ?',
            [$ownerId, $faction, $playerId]
        );
        $this->entityManager->flush();

        // Seul le cache de données (.json, lu par get_data) est concerné —
        // pas le .svg du damier, que rien ne re-générerait ici.
        @unlink(\Classes\Player::cachePath($playerId, '.json'));
        json()->forget('players', (string) $playerId);

        (new AuditService())->addAuditLog("BuildingService::updateInfo #{$playerId} '{$name}'");
    }

    /**
     * Fermeture/ouverture volontaire (admin — un jour le propriétaire).
     *
     * Written on the entity and guarded by the type alone: a chest has no
     * building satellite.
     *
     * @throws \InvalidArgumentException when the type has no door
     */
    public function setOpen(int $playerId, bool $open): void
    {
        // Refuse rather than set a flag nothing will read.
        if (!(new LockService())->isLockable($playerId)) {
            throw new \InvalidArgumentException("#{$playerId} n'est pas de ceux qui se ferment.");
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE players SET is_open = ? WHERE id = ?',
            [$open ? 1 : 0, $playerId]
        );
        $this->refreshWoundSprite($playerId);

        /* A DOOR's opening decides passage: the boards rendered around
         * it carry data-blocked, so they must be redrawn — otherwise a
         * door opened stays barred on screen until something else
         * refreshes the cache. Cheap for chests and édifices too. */
        \App\Service\Map\BoardChanges::viewer($playerId);
        $this->refreshBoardAt($this->coordsOf($playerId));

        (new AuditService())->addAuditLog('BuildingService::setOpen #' . $playerId . ' ' . ($open ? 'ouvert' : 'fermé'));
    }

    /**
     * Défaut de `players.text` : tant qu'il vaut ça, l'entité n'a rien
     * à dire. C'est la valeur posée par le schéma à la création, et les
     * 13 549 bâtiments de l'expérimental la portaient tous — la place
     * était donc libre pour y écrire les inscriptions.
     */
    public const DEFAULT_TEXT = 'Je suis nouveau, frappez-moi!';

    /**
     * Ce qu'on annonce quand il y a quelque chose à lire mais qu'on est
     * trop loin. Dire qu'il y a un texte ne suffit pas : il faut dire
     * quoi faire, sinon le joueur reste devant une phrase qui constate
     * sans indiquer. Une seule formulation, partagée par la carte de la
     * case et la fiche — deux endroits qui doivent dire la même chose.
     */
    public const OUT_OF_REACH_NOTICE = 'Quelque chose est inscrit ici. Vous devez vous approcher pour lire.';

    /**
     * L'inscription de cet objet se lit-elle d'où l'on est ?
     *
     * La portée tient de la NATURE (races.readable_from_afar) ; un
     * exemplaire peut y déroger, et c'est ce que porte le drapeau
     * nullable du bâtiment. NULL veut dire « comme sa nature », pas
     * « non » — sans quoi changer le défaut d'un type ne rattraperait
     * jamais ce qui est déjà posé.
     */
    public static function readsFromAfar(\Classes\Player $entity, ?BuildingDetails $details): bool
    {
        $exception = $details?->isReadableFromAfar();
        if ($exception !== null) {
            return $exception;
        }

        $race = (new RaceService())->getRaceByName((string) ($entity->data->race ?? ''));

        /* Seule une chose posée porte une inscription : un peuple n'en a pas,
         * et la question ne se pose plus pour lui. */
        return $race instanceof \App\Entity\StructureType && $race->isReadableFromAfar();
    }

    /**
     * Ce qui est écrit sur l'objet, ou '' s'il n'a rien à dire.
     *
     * C'est le MDJ (`players.text`), pas un champ de plus : un
     * personnage y met son message du jour, une pancarte ce qui est
     * gravé dessus. Même colonne, même emplacement dans la fiche.
     */
    public static function inscriptionOf(\Classes\Player $entity): string
    {
        $text = trim((string) ($entity->data->text ?? ''));

        return ($text === '' || $text === self::DEFAULT_TEXT) ? '' : $text;
    }

    /**
     * Exception d'un exemplaire sur la portée de sa nature. null =
     * aucune exception, il suit son type.
     */
    public function setReadableFromAfar(int $playerId, ?bool $readable): void
    {
        $details = $this->getDetails($playerId);
        if ($details === null) {
            throw new \InvalidArgumentException("#{$playerId} n'est pas un bâtiment.");
        }

        $details->setReadableFromAfar($readable);
        $this->entityManager->flush();

        (new AuditService())->addAuditLog('BuildingService::setReadableFromAfar #' . $playerId . ' '
            . ($readable === null ? 'comme sa nature' : ($readable ? 'oui' : 'non')));
    }

    /**
     * Attache un dialogue au bâtiment ('' pour le détacher). Le code doit
     * exister dans le catalogue `dialogs` — le lien vit sur l'entité et la
     * suit (ruine = muet, suppression = lien disparu), contrairement aux
     * déclencheurs map_dialogs qui restent collés à la case.
     *
     * @throws \InvalidArgumentException id non-bâtiment ou dialogue inconnu
     */
    public function setDialog(int $playerId, string $dialogName): void
    {
        $details = $this->getDetails($playerId);
        if ($details === null) {
            throw new \InvalidArgumentException("#{$playerId} n'est pas un bâtiment.");
        }

        if ($dialogName !== '' && !$this->dialogService->gameDialogExists($dialogName)) {
            throw new \InvalidArgumentException("Dialogue inconnu : « {$dialogName} ».");
        }

        $details->setDialog($dialogName);
        $this->entityManager->flush();

        (new AuditService())->addAuditLog("BuildingService::setDialog #{$playerId} '{$dialogName}'");
    }

    /**
     * @return array<int, string> god id => name: players of the `dieu` race
     *         carrying the `prayable` option — the race also holds test copies
     *         and scenery-like NPCs nobody should pray to
     */
    public function gods(): array
    {
        $gods = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT p.id, p.name FROM players p
              WHERE p.race = 'dieu'
                AND EXISTS (SELECT 1 FROM players_options o WHERE o.player_id = p.id AND o.name = 'prayable')
              ORDER BY p.name, p.id"
        ) as $row) {
            $gods[(int) $row['id']] = (string) $row['name'];
        }

        return $gods;
    }

    /**
     * Consecrates a building to a god (0 = none) and names it the way
     * `consacrer` does: "Autel de Zeus", or the bare type label without a god.
     */
    public function setGod(int $playerId, int $godId): void
    {
        $conn = $this->entityManager->getConnection();
        $type = $conn->fetchOne(
            'SELECT p.race FROM players p JOIN buildings b ON b.player_id = p.id WHERE p.id = ?',
            [$playerId]
        );
        if ($type === false) {
            throw new \InvalidArgumentException("#{$playerId} n'est pas un bâtiment.");
        }

        $godName = $godId === 0
            ? null
            : ($this->gods()[$godId] ?? throw new \InvalidArgumentException("Dieu inconnu : #{$godId}."));
        $label = $this->raceService->getRaceByName((string) $type)?->getLabel() ?: (string) $type;

        $conn->executeStatement(
            'UPDATE players SET godId = ?, name = ? WHERE id = ?',
            [$godId, $godName === null ? $label : $label . ' de ' . $godName, $playerId]
        );
        \App\Service\Map\BoardChanges::viewer($playerId);

        (new AuditService())->addAuditLog("BuildingService::setGod #{$playerId} god {$godId}");
    }

    /**
     * Every building with its position, state, owner and PV, for the admin
     * dashboard. Current PV = pseudo-race max + the players_bonus 'pv'
     * ledger (buildings have no upgrades/items, so the race base IS max).
     *
     * @return array<int, array{id:int, name:string, type:string, build_state:string,
     *                          dialog:string, is_open:bool, faction:string, owner_id:?int,
     *                          owner_name:?string, x:int, y:int, z:int, plan:string,
     *                          max_pv:int, current_pv:int, site_done:?int, site_total:?int}>
     */
    public function listBuildings(array $filters = [], ?int $limit = null, int $offset = 0): array
    {
        [$where, $params] = $this->buildingFilterSql($filters);

        // races is joined in PHP via the cached RaceService: the table was
        // created under a newer default collation than players and a SQL
        // join on r.name = p.race trips "illegal mix of collations".
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT p.id, p.name, p.race, b.build_state, p.faction, p.owner_id, b.dialog, p.is_open,
                    b.readable_from_afar,
                    o.name AS owner_name, c.x, c.y, c.z, c.plan,
                    COALESCE(pb.n, 0) AS pv_bonus,
                    cs.work_done AS site_done, cs.work_total AS site_total
             FROM buildings b
             JOIN players p ON p.id = b.player_id
             JOIN coords c ON c.id = p.coords_id
             LEFT JOIN players o ON o.id = p.owner_id
             LEFT JOIN players_bonus pb ON pb.player_id = p.id AND pb.name = 'pv'
             LEFT JOIN construction_sites cs ON cs.player_id = p.id
             {$where}
             ORDER BY c.plan, p.id"
            . ($limit !== null ? ' LIMIT ' . (int) $limit . ' OFFSET ' . max(0, $offset) : ''),
            $params
        );

        $raceService = $this->raceService;

        return array_map(static function (array $row) use ($raceService): array {
            $race = $raceService->getRaceByName((string) $row['race']);
            $maxPv = $race !== null ? $race->getCarac('pv') : 0;

            return [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'type' => (string) $row['race'],
                'build_state' => (string) $row['build_state'],
                'dialog' => (string) $row['dialog'],
                'is_open' => (bool) $row['is_open'],
                /* null = suit son type ; le rendu doit pouvoir faire la
                 * différence avec un « non » explicite. */
                'readable_from_afar' => $row['readable_from_afar'] !== null
                    ? (bool) $row['readable_from_afar']
                    : null,
                'faction' => (string) $row['faction'],
                'owner_id' => $row['owner_id'] !== null ? (int) $row['owner_id'] : null,
                'owner_name' => $row['owner_name'] !== null ? (string) $row['owner_name'] : null,
                'x' => (int) $row['x'],
                'y' => (int) $row['y'],
                'z' => (int) $row['z'],
                'plan' => (string) $row['plan'],
                'max_pv' => $maxPv,
                'current_pv' => $maxPv + (int) $row['pv_bonus'],
                'site_done' => $row['site_done'] !== null ? (int) $row['site_done'] : null,
                'site_total' => $row['site_total'] !== null ? (int) $row['site_total'] : null,
            ];
        }, $rows);
    }

    /**
     * @param array{id?: int, plan?: string, type?: string, state?: string, q?: string} $filters
     */
    public function countBuildings(array $filters = []): int
    {
        [$where, $params] = $this->buildingFilterSql($filters);

        return (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM buildings b
             JOIN players p ON p.id = b.player_id
             JOIN coords c ON c.id = p.coords_id
             LEFT JOIN players o ON o.id = p.owner_id
             {$where}",
            $params
        );
    }

    /**
     * WHERE clause shared by listBuildings() and countBuildings(). `q`
     * matches the building name, its owner's name, or its exact id.
     *
     * @param array{id?: int, plan?: string, type?: string, state?: string, q?: string} $filters
     * @return array{string, list<int|string>}
     */
    private function buildingFilterSql(array $filters): array
    {
        $clauses = [];
        $params = [];

        if (isset($filters['id'])) {
            $clauses[] = 'p.id = ?';
            $params[] = (int) $filters['id'];
        }
        foreach (['plan' => 'c.plan', 'type' => 'p.race', 'state' => 'b.build_state'] as $key => $column) {
            if (($filters[$key] ?? '') !== '') {
                $clauses[] = "{$column} = ?";
                $params[] = (string) $filters[$key];
            }
        }
        if (($filters['q'] ?? '') !== '') {
            $like = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
            $clauses[] = '(p.name LIKE ? OR o.name LIKE ? OR p.id = ?)';
            array_push($params, $like, $like, (int) $filters['q']);
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }

    /**
     * Admin full-restore of any STRUCTURE (building or unique object):
     * clear the PV wound ledger and, for buildings, flip build_state back
     * to 'built'.
     *
     * NOT the future in-game repair: PV restoration is the HEAL mechanic
     * (putBonus(['pv' => +x]) works on structures like on characters), so
     * the player-facing action will be a heal-type action gated by
     * TargetType ['structure'] — no parallel pipeline.
     */
    public function restore(int $playerId): bool
    {
        $conn = $this->entityManager->getConnection();

        $isStructure = $conn->fetchOne(
            "SELECT id FROM players WHERE id = ? AND player_type = 'building'",
            [$playerId]
        );
        if ($isStructure === false) {
            return false;
        }

        $conn->executeStatement(
            "DELETE FROM players_bonus WHERE player_id = ? AND name = 'pv'",
            [$playerId]
        );
        // No-op for unique objects: only buildings carry a lifecycle state.
        $conn->executeStatement(
            'UPDATE buildings SET build_state = ? WHERE player_id = ?',
            [BuildingDetails::STATE_BUILT, $playerId]
        );
        /* Remise à neuf FINISHES a construction site: leaving the satellite
         * row would keep the place "under construction" for every reader
         * (travailler, closure, line of fire) while the state says built. */
        $conn->executeStatement('DELETE FROM construction_sites WHERE player_id = ?', [$playerId]);
        $this->swapAvatar($playerId, broken: false);

        (new AuditService())->addAuditLog("BuildingService::restore #{$playerId}");

        return true;
    }

    /**
     * Flip the building to its destroyed state (build_state = 'ruin').
     * The players row STAYS: logs keep their FK targets and the ruin
     * still occupies the tile. Death-path callers only — admin removal
     * is remove().
     */
    public function markDestroyed(int $playerId): bool
    {
        $conn = $this->entityManager->getConnection();

        $affected = $conn->executeStatement(
            'UPDATE buildings SET build_state = ? WHERE player_id = ?',
            [BuildingDetails::STATE_RUIN, $playerId]
        );

        /* A ruin is not a site: without this, a later travailler gesture
         * would flip the ruin back to built through the completion path. */
        $conn->executeStatement('DELETE FROM construction_sites WHERE player_id = ?', [$playerId]);

        if ($affected > 0) {
            // Bascule visuelle : la ruine prend le sprite _broken de son type
            // quand il existe (même mécanisme que les murs de carte).
            $this->swapAvatar($playerId, broken: true);
            (new AuditService())->addAuditLog("BuildingService::markDestroyed #{$playerId}");
        }

        return $affected > 0;
    }

    /**
     * Aligne le sprite d'un bâtiment sur son état : _broken sous la
     * moitié des PV, _open pour une porte ouverte, sprite de base sinon
     * — la bascule visuelle des murs de carte (destroy.php), portée aux
     * entités. Appelée à chaque putBonus pv d'un bâtiment et à chaque
     * ouverture : no-op tant que le sprite affiché est déjà le bon.
     *
     * @return bool whether the sprite changed
     */
    public function refreshWoundSprite(int $playerId): bool
    {
        $conn = $this->entityManager->getConnection();

        // Pas de jointure races en SQL : les deux tables n'ont pas la même
        // collation (utf8mb4_general_ci × uca1400) — le catalogue se lit
        // par RaceService, comme partout.
        $row = $conn->fetchAssociative(
            "SELECT p.race, p.player_type, p.avatar, p.portrait, p.is_open, COALESCE(b.n, 0) AS wound, d.build_state
             FROM players p
             LEFT JOIN players_bonus b ON b.player_id = p.id AND b.name = 'pv'
             LEFT JOIN buildings d ON d.player_id = p.id
             WHERE p.id = ? AND p.player_type IN ('building', 'scenery', 'item')",
            [$playerId]
        );
        if ($row === false) {
            return false;
        }

        // A placed object follows its state only when it is a storage (a chest).
        $type = (new LockService($conn))->typeOf($playerId);
        if ($row['player_type'] === 'item' && ($type === null || !LockService::hasOpenSprite($type))) {
            return false;
        }

        /* A ruin keeps the broken sprite markDestroyed gave it; a type
         * without PV is never wounded, it only follows its type's image. */
        $maxPv = $type instanceof \App\Interface\OwnsCaracsInterface ? (int) $type->ownCaracs()['pv'] : 0;
        $broken = $row['build_state'] === BuildingDetails::STATE_RUIN
            || ($maxPv > 0 && $maxPv + (int) $row['wound'] <= $maxPv / 2);

        $open = $this->showsOpen($type, (int) $row['is_open']);
        [$avatar, $base] = self::spriteOf((string) $row['race'], (string) $row['portrait'], $broken, $open);
        if ($avatar === (string) $row['avatar'] && $base === (string) $row['portrait']) {
            return false;
        }

        $this->swapAvatar($playerId, $broken, [$avatar, $base]);

        return true;
    }

    /**
     * Give one instance another image of its type's stock (admin).
     *
     * @throws \InvalidArgumentException when the image is not in the type's stock
     */
    public function setImage(int $playerId, string $image): void
    {
        $conn = $this->entityManager->getConnection();
        $type = (string) $conn->fetchOne('SELECT race FROM players WHERE id = ?', [$playerId]);

        if (!self::isStockImage($type, $image)) {
            throw new \InvalidArgumentException("Image inconnue pour le type {$type} : {$image}.");
        }

        $conn->executeStatement('UPDATE players SET portrait = ? WHERE id = ?', [$image, $playerId]);
        $this->refreshWoundSprite($playerId);
    }

    /**
     * Realign the standing instances of a type after its images changed.
     * Each instance keeps its own stock image (players.portrait); one whose
     * image left the stock takes the type's first image, unless $moved says
     * where its image went (a replaced file).
     *
     * @param array<string, string> $moved old stock path => new stock path
     * @return int instances whose image changed
     */
    public function refreshTypeSprites(string $type, array $moved = []): int
    {
        foreach ($moved as $from => $to) {
            $this->entityManager->getConnection()->executeStatement(
                "UPDATE players SET portrait = ? WHERE race = ? AND portrait = ? AND player_type IN ('building', 'scenery')",
                [$to, $type, $from]
            );
        }

        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM players WHERE race = ? AND player_type IN ('building', 'scenery', 'item')",
            [$type]
        );

        // ponytail: one swap (and board refresh) per instance; batch it if a type ever counts thousands.
        return count(array_filter($ids, fn ($id): bool => $this->refreshWoundSprite((int) $id)));
    }

    /**
     * Point the entity's avatar at its type sprite (broken variant, open
     * door variant or base) and refresh the neighbourhood render.
     *
     * @param array{0: string, 1: string}|null $sprite [avatar, base] when the caller already computed it
     */
    private function swapAvatar(int $playerId, bool $broken, ?array $sprite = null): void
    {
        $conn = $this->entityManager->getConnection();

        if ($sprite === null) {
            $row = $conn->fetchAssociative('SELECT race, portrait, is_open FROM players WHERE id = ?', [$playerId]);
            if ($row === false) {
                return;
            }
            $open = $this->showsOpen((new LockService($conn))->typeOf($playerId), (int) $row['is_open']);
            $sprite = self::spriteOf((string) $row['race'], (string) $row['portrait'], $broken, $open);
        }

        $conn->executeStatement(
            'UPDATE players SET avatar = ?, portrait = ? WHERE id = ?',
            [...$sprite, $playerId]
        );
        @unlink(\Classes\Player::cachePath($playerId, '.json'));
        json()->forget('players', (string) $playerId);

        $this->refreshBoardAt($this->coordsOf($playerId));
        \App\Service\Map\BoardChanges::viewer($playerId);
    }

    /**
     * Board coordinates of a player row, for the refresh-then-repaint
     * sequence every mutation below needs. Fetched through the injected
     * EntityManager's connection, not $conn, so callers already holding
     * their own connection reference stay consistent.
     */
    private function coordsOf(int $playerId): array|false
    {
        return $this->entityManager->getConnection()->fetchAssociative(
            'SELECT c.x, c.y, c.z, c.plan FROM coords c JOIN players p ON p.coords_id = c.id WHERE p.id = ?',
            [$playerId]
        );
    }

    private function refreshBoardAt(array|false $goCoords): void
    {
        if ($goCoords !== false) {
            \App\Service\Map\BoardChanges::cell((object) $goCoords);
        }
    }

    /**
     * Death of a structure: it leaves the board and is shelved nowhere. The
     * enfers are the character path; the full administrative removal is
     * remove().
     *
     * The players row survives so events naming it stay true (players_logs
     * foreign keys) and its id is never recycled (getNextEntityId reads
     * MAX(id)).
     */
    public function vanish(int $playerId): bool
    {
        $conn = $this->entityManager->getConnection();

        $playerType = $conn->fetchOne('SELECT player_type FROM players WHERE id = ?', [$playerId]);

        /* Every structure takes this path, scenery included: the `players`
         * row is SHELVED, not deleted, so the events naming it stay true. */
        if ($playerType === false
            || \App\Enum\EntityCategory::fromPlayerType((string) $playerType) !== \App\Enum\EntityCategory::Structure) {
            return false;
        }

        $goCoords = $this->coordsOf($playerId);

        // Spill before the transaction below, which deletes what is left.
        $spilled = (new \App\Service\LootSpillService())->spill(\App\Factory\PlayerFactory::legacy($playerId), holderSurvives: false);

        $conn->transactional(function ($conn) use ($playerId): void {
            $conn->executeStatement('DELETE FROM buildings WHERE player_id = ?', [$playerId]);
            $conn->executeStatement('DELETE FROM construction_sites WHERE player_id = ?', [$playerId]);
            foreach (['players_bonus', 'players_effects', 'players_items'] as $table) {
                $conn->executeStatement("DELETE FROM {$table} WHERE player_id = ?", [$playerId]);
            }

            /* Its pieces go with it: a shelved decor must not stay on
             * screen. Its own only: another figure may stand on the same
             * cells. Read through the cells, so this runs BEFORE they are
             * dropped. */
            $pieces = $conn->fetchAllAssociative(
                'SELECT m.id, m.name, p.race FROM map_foregrounds m
                   JOIN entity_cells ec ON ec.coords_id = m.coords_id
                   JOIN players p ON p.id = ec.player_id
                  WHERE ec.player_id = ?',
                [$playerId]
            );
            $own = array_filter($pieces, static fn (array $piece): bool => SceneryFootprintDeriver::splitPiece((string) $piece['name'])[0] === $piece['race']);
            $conn->executeStatement('DELETE FROM map_foregrounds WHERE id IN (?)', [array_column($own, 'id')], [ArrayParameterType::INTEGER]);

            /* Shelving drops the cells with the location: what is nowhere
             * occupies nothing. Le faire ici, dans la transaction, plutôt que
             * de laisser le service rouvrir sa propre connexion. */
            (new \App\Service\Map\EntityLocationService($conn))->shelve((int) $playerId);
        });

        $this->refreshBoardAt($goCoords);

        // The entity's own board (a building may draw one) goes too.
        \App\Service\Map\BoardChanges::viewer($playerId);

        (new AuditService())->addAuditLog(
            "BuildingService::vanish #{$playerId}"
            . ($spilled === [] ? '' : ' — répand : ' . implode(', ', $spilled))
        );

        return true;
    }

    /**
     * Remove a POSED structure: satellite row + players row. Wounds and other
     * component rows are deleted first so no FK is left dangling. The
     * destruction GAME flow (drop materials, ruin state…) is the death-path
     * branch of roadmap step 6 — this is only the bare removal primitive
     * it will build on.
     *
     * It accepted buildings alone, which read as prudence and behaved as a
     * hole: decay brought a road to zero and this refused it, so the road
     * stayed on the map at zero life for ever, when a road at zero is
     * supposed to vanish. The guard is there to protect CHARACTERS, and
     * naming the branch says so. `DELETE FROM buildings` is a no-op for a
     * family that has no satellite row.
     */
    public function remove(int $playerId, bool $force = false): bool
    {
        $conn = $this->entityManager->getConnection();

        $playerType = $conn->fetchOne(
            'SELECT player_type FROM players WHERE id = ?',
            [$playerId]
        );

        if ($playerType === false
            || !\App\Enum\EntityCategory::fromPlayerType((string) $playerType)->isStructure()) {
            return false;
        }

        $goCoords = $this->coordsOf($playerId);

        // A placed chest keeps its instance (catalogued object, FK RESTRICT):
        // it is retired like a vanished wreck, and only while empty — what it
        // holds is never lost to an editor removal.
        $instanceId = PlacedExemplarService::instanceIdOf($conn, $playerId);
        if ($instanceId !== null) {
            $holds = $conn->fetchOne(
                'SELECT 1 FROM players_items WHERE player_id = ? UNION SELECT 1 FROM players WHERE holder_id = ?',
                [$playerId, $playerId]
            );
            if ($holds !== false) {
                if (!$force) {
                    return false;
                }
                // Forced (editor): the contents fall on the cell like a broken chest's.
                (new \App\Service\LootSpillService())->spill(\App\Factory\PlayerFactory::legacy($playerId), holderSurvives: false);
            }
            $conn->transactional(function ($conn) use ($playerId, $instanceId): void {
                $conn->executeStatement('DELETE FROM players_items WHERE player_id = ?', [$playerId]);
                $conn->executeStatement('UPDATE item_instances SET destroyed = 1 WHERE id = ?', [$instanceId]);
                (new \App\Service\Map\EntityLocationService($conn))->shelve($playerId);
            });
        } else {
            // Même hygiène transactionnelle que takeInstance() : la séquence de
            // DELETE est tout-ou-rien, pas de démontage à moitié fait.
            $conn->transactional(function ($conn) use ($playerId): void {
                $conn->executeStatement('DELETE FROM buildings WHERE player_id = ?', [$playerId]);
                self::deleteEntityRows($conn, $playerId);
            });
        }

        $this->refreshBoardAt($goCoords);

        // The removed entity's own board too, or a recycled id serves it.
        \App\Service\Map\BoardChanges::viewer($playerId);

        (new AuditService())->addAuditLog("BuildingService::remove #{$playerId}");

        return true;
    }
}
