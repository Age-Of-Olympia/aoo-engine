<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use GdImage;
use RuntimeException;

/**
 * Tuiles de transition entre biomes pour l'autotiling Tiled (pinceau
 * Terrain) : analyse d'un plan, génération des fondus PNG et déclaration des
 * wangId dans les tables terrain_colors / terrain_tiles.
 *
 * Principe : sur une grille de tuiles pleines, chaque point de coin
 * (intersection de 4 cases) où 2 à 4 biomes se rencontrent exige que toutes
 * les tuiles de transition de cet ensemble existent — sinon le pinceau pose
 * la tuile la plus proche par wangId, qui peut appartenir à une autre paire
 * (« morceaux d'autres terrains »). Une tuile de transition est le fondu
 * bilinéaire des images des biomes affectés à ses 4 coins (TL,TR,BR,BL) :
 * 14 affectations pour une paire, 36 pour un trio, 24 pour un quatuor.
 *
 * Deux consommateurs : l'outil CLI tools/tiled/generate_transitions.php
 * (cartes .tmj pullées) et le panneau admin des cartes locales (plan vivant
 * en base). Les PNG produits (img/<couche>/trans_*.png) sont rendus par le
 * jeu comme n'importe quelle tuile ; leur couleur carte est mélangée par
 * ColorService::colorFor à partir du nom.
 */
class TerrainTransitionService
{
    /** Couche sol : la seule où l'autotiling de biomes a un sens en jeu. */
    public const GROUND_LAYER = 'tiles';

    private const CORNER_COUNT = 4;

    /** Positions des coins TL,TR,BR,BL dans un wangId Tiled
     *  ([haut, TR, droite, BR, bas, BL, gauche, TL]). */
    public const WANG_POSITIONS = [7, 1, 3, 5];

    private string $root;

    /** @var array<string, array{name: string, type: string, colors: list<string>, tiles: array<string, mixed>}>|null
     *  terrain sets read once per instance (thousands of rows), dropped on save */
    private ?array $terrains = null;

    /** @var array<string, GdImage> cache des images de biome chargées */
    private array $tileImages = [];

    /** @var list<list<list<float>>>|null poids bilinéaires des 4 coins */
    private ?array $cornerWeights = null;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? (($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__, 2));
    }

    /* ------------------------------------------------------------------ */
    /* Stockage (terrain_colors, terrain_tiles)                            */
    /* ------------------------------------------------------------------ */

    /** Old per-server file, read once by importTerrainsFile(). */
    public function terrainsFilePath(): ?string
    {
        foreach (['/tools/tiled/terrains.json', '/tools/tiled/aoo/terrains.json'] as $relative) {
            if (is_file($this->root . $relative)) {
                return $this->root . $relative;
            }
        }
        return null;
    }

    /**
     * Terrain sets per layer, in the shape Tiled's extension reads:
     * colours by 1-based position, tiles mapped to a colour (full tile) or
     * to a wangId (transition).
     *
     * @return array<string, array{name: string, type: string, colors: list<string>, tiles: array<string, mixed>}>
     */
    public function loadTerrains(): array
    {
        if ($this->terrains !== null) {
            return $this->terrains;
        }
        $connection = $this->connection();
        $terrains = [];
        foreach ($connection->fetchAllAssociative('SELECT layer, name FROM terrain_colors ORDER BY layer, position') as $row) {
            $cfg = &$this->layerConfig($terrains, $row['layer']);
            $cfg['colors'][] = $row['name'];
            unset($cfg);
        }
        foreach ($connection->fetchAllAssociative('SELECT layer, name, color, wang_id FROM terrain_tiles ORDER BY layer, name') as $row) {
            $cfg = &$this->layerConfig($terrains, $row['layer']);
            $cfg['tiles'][$row['name']] = $row['wang_id'] !== null
                ? array_map('intval', explode(',', $row['wang_id']))
                : $row['color'];
            unset($cfg);
        }
        return $this->terrains = $terrains;
    }

    /**
     * Rewrites the layers present in $terrains, in one transaction.
     *
     * @param array<string, mixed> $terrains
     */
    public function saveTerrains(array $terrains): void
    {
        $this->terrains = null;
        $connection = $this->connection();
        $connection->transactional(function (Connection $connection) use ($terrains): void {
            foreach ($terrains as $layer => $cfg) {
                if (!is_array($cfg) || !isset($cfg['colors'], $cfg['tiles'])) {
                    continue; // the old file carried a "_doc" entry
                }
                $connection->executeStatement('DELETE FROM terrain_colors WHERE layer = ?', [$layer]);
                $connection->executeStatement('DELETE FROM terrain_tiles WHERE layer = ?', [$layer]);

                $colors = [];
                foreach (array_values($cfg['colors']) as $index => $name) {
                    $colors[] = [$layer, $index + 1, $name];
                }
                $tiles = [];
                foreach ($cfg['tiles'] as $name => $spec) {
                    $tiles[] = is_array($spec)
                        ? [$layer, (string) $name, null, implode(',', $spec)]
                        : [$layer, (string) $name, $spec, null];
                }
                $this->insertRows($connection, 'terrain_colors (layer, position, name)', $colors);
                $this->insertRows($connection, 'terrain_tiles (layer, name, color, wang_id)', $tiles);
            }
        });
    }

    /**
     * One-off import of the old terrains.json, refused once the database
     * holds terrain sets (the file would overwrite newer work).
     *
     * @return int tiles imported
     */
    public function importTerrainsFile(): int
    {
        if ($this->loadTerrains() !== []) {
            throw new RuntimeException('Les terrains sont déjà en base : import refusé.');
        }
        $path = $this->terrainsFilePath();
        if ($path === null) {
            throw new RuntimeException('Aucun terrains.json sur ce serveur.');
        }
        $terrains = json_decode((string) file_get_contents($path), true);
        if (!is_array($terrains)) {
            throw new RuntimeException('terrains.json illisible : ' . $path);
        }
        $this->saveTerrains($terrains);

        return array_sum(array_map(
            fn($cfg) => is_array($cfg) && is_array($cfg['tiles'] ?? null) ? count($cfg['tiles']) : 0,
            $terrains
        ));
    }

    /** @param list<list<mixed>> $rows */
    private function insertRows(Connection $connection, string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $placeholders = '(' . implode(', ', array_fill(0, count($chunk[0]), '?')) . ')';
            $connection->executeStatement(
                'INSERT INTO ' . $table . ' VALUES ' . implode(', ', array_fill(0, count($chunk), $placeholders)),
                array_merge(...$chunk)
            );
        }
    }

    private function connection(): Connection
    {
        return EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * Garantit la section de couche (set de terrain « corner ») et la
     * retourne par référence.
     *
     * @param array<string, mixed> $terrains
     * @return array{name: string, type: string, colors: list<string>, tiles: array<string, mixed>}
     */
    public function &layerConfig(array &$terrains, string $layer): array
    {
        if (!isset($terrains[$layer])) {
            $terrains[$layer] = ['name' => 'Terrains', 'type' => 'corner', 'colors' => [], 'tiles' => []];
        }
        return $terrains[$layer];
    }

    /* ------------------------------------------------------------------ */
    /* Analyse                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Grilles du sol d'un plan en base, une par niveau z. Les constructions
     * des joueurs comptent aussi : leurs frontières se peignent pareil.
     *
     * @return array<int, array<string, string>> z => ["x,y" => nom de tuile]
     */
    public function gridsForPlan(string $plan, string $layer = self::GROUND_LAYER): array
    {
        if (!preg_match(TiledMapService::PLAN_NAME_PATTERN, $plan)) {
            throw new RuntimeException('Nom de plan invalide : ' . $plan);
        }
        if (!isset(TiledMapService::rowLayers()[$layer])) {
            throw new RuntimeException('Couche inconnue : ' . $layer);
        }

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.x, c.y, c.z, m.name
             FROM map_' . $layer . ' m
             JOIN coords c ON c.id = m.coords_id
             WHERE c.plan = ?',
            [$plan]
        );

        $grids = [];
        foreach ($rows as $row) {
            $grids[(int) $row['z']][$row['x'] . ',' . $row['y']] = $row['name'];
        }
        ksort($grids);

        return $grids;
    }

    /**
     * Ensembles de biomes qui se rencontrent aux points de coin d'une
     * grille : chaque intersection de 4 cases dont 2 à 4 tuiles pleines de
     * terrain diffèrent produit un ensemble (trié). Les tuiles hors terrain
     * (runes, escaliers, décor posé au sol) sont ignorées et remontées à
     * part.
     *
     * @param array<string, string> $grid ["x,y" => nom de tuile]
     * @param array{colors: list<string>, tiles: array<string, mixed>} $cfg
     * @return array{sets: array<string, list<string>>, ignored: list<string>}
     */
    public function cornerSets(array $grid, array $cfg): array
    {
        $sets = [];
        $ignored = [];

        $terrainAt = function (int $x, int $y) use ($grid, $cfg, &$ignored): ?string {
            $name = $grid["$x,$y"] ?? null;
            if ($name === null) {
                return null;
            }
            $spec = $cfg['tiles'][$name] ?? null;
            if (!is_string($spec)) {
                // Un fondu déjà posé (déclaré par wangId) n'est pas « hors
                // terrain » : sa frontière est déjà fondue, rien à signaler
                if (!is_array($spec)) {
                    $ignored[$name] = true;
                }
                return null;
            }
            return $name;
        };

        foreach ($grid as $key => $name) {
            [$x, $y] = array_map('intval', explode(',', $key));
            // les 4 points de coin de la case ; chaque point regarde ses 4 cases
            for ($cornerX = $x; $cornerX <= $x + 1; $cornerX++) {
                for ($cornerY = $y; $cornerY <= $y + 1; $cornerY++) {
                    $meeting = [];
                    for ($dx = -1; $dx <= 0; $dx++) {
                        for ($dy = -1; $dy <= 0; $dy++) {
                            $terrain = $terrainAt($cornerX + $dx, $cornerY + $dy);
                            if ($terrain !== null) {
                                $meeting[$terrain] = true;
                            }
                        }
                    }
                    if (count($meeting) >= 2) {
                        $set = array_keys($meeting);
                        sort($set);
                        $sets[implode('|', $set)] = $set;
                    }
                }
            }
        }

        $ignoredNames = array_keys($ignored);
        sort($ignoredNames);

        return ['sets' => $sets, 'ignored' => $ignoredNames];
    }

    /**
     * État des transitions d'un plan, sans rien écrire : ce que chaque
     * niveau z requiert, les ensembles incomplets et le volume à générer.
     *
     * @return array{
     *   plan: string, layer: string,
     *   zLevels: array<int, array{cells: int, pairs: int, trios: int, quads: int}>,
     *   sets: list<array{tiles: list<string>, missing: int, total: int, conflict: bool}>,
     *   ignored: list<string>,
     *   incompleteSets: int, missingTiles: int
     * }
     */
    public function auditPlan(string $plan, string $layer = self::GROUND_LAYER): array
    {
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);

        $zLevels = [];
        $needed = [];
        $ignored = [];

        foreach ($this->gridsForPlan($plan, $layer) as $z => $grid) {
            ['sets' => $sets, 'ignored' => $zIgnored] = $this->cornerSets($grid, $cfg);
            $sizes = array_count_values(array_map('count', array_values($sets)));
            $zLevels[$z] = [
                'cells' => count($grid),
                'pairs' => $sizes[2] ?? 0,
                'trios' => $sizes[3] ?? 0,
                'quads' => $sizes[4] ?? 0,
            ];
            $needed += $sets;
            $ignored += array_fill_keys($zIgnored, true);
        }
        ksort($needed);

        $existing = $this->existingWangKeys($cfg);
        $setReports = [];
        $incomplete = 0;
        $missingTiles = 0;

        foreach ($needed as $set) {
            $conflict = $this->sameColorConflict($cfg, $set);
            $missing = $conflict ? 0 : count($this->missingTuples($cfg, $set, $existing));
            $setReports[] = [
                'tiles'    => $set,
                'missing'  => $missing,
                'total'    => count($this->surjectiveTuples(count($set))),
                'conflict' => $conflict,
            ];
            if ($missing > 0) {
                $incomplete++;
                $missingTiles += $missing;
            }
        }

        $ignoredNames = array_keys($ignored);
        sort($ignoredNames);

        return [
            'plan'           => $plan,
            'layer'          => $layer,
            'zLevels'        => $zLevels,
            'sets'           => $setReports,
            'ignored'        => $ignoredNames,
            'incompleteSets' => $incomplete,
            'missingTiles'   => $missingTiles,
        ];
    }

    /**
     * Génère toutes les transitions manquantes d'un plan et sauvegarde
     * les terrains. Idempotent (comparaison par wangId, quel que soit
     * l'ordre historique des noms des fichiers existants).
     *
     * @return array{
     *   audit: array,
     *   generated: array<string, list<string>>,
     *   generatedCount: int,
     *   skipped: list<array{tiles: list<string>, reason: string}>
     * }
     */
    public function generateForPlan(string $plan, string $layer = self::GROUND_LAYER): array
    {
        $audit = $this->auditPlan($plan, $layer);

        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);
        $skipKeys = $this->existingWangKeys($cfg);

        $generated = [];
        $generatedCount = 0;
        $skipped = [];

        foreach ($audit['sets'] as $set) {
            if ($set['conflict']) {
                $skipped[] = [
                    'tiles'  => $set['tiles'],
                    'reason' => 'biomes de même couleur, transitions impossibles',
                ];
                continue;
            }
            if ($set['missing'] === 0) {
                continue;
            }
            $names = $this->generateSet($cfg, $layer, $set['tiles'], $skipKeys);
            if ($names !== []) {
                $generated[implode(' / ', $set['tiles'])] = $names;
                $generatedCount += count($names);
            }
        }

        if ($generatedCount > 0) {
            $this->saveTerrains($terrains);
        }

        return [
            'audit'          => $audit,
            'generated'      => $generated,
            'generatedCount' => $generatedCount,
            'skipped'        => $skipped,
        ];
    }

    /**
     * The transitions a biome palette needs, generated where missing: every
     * set of two to four of its terrains, four being the corners of a cell.
     * Each terrain blends from its plain tile (the first one classified with
     * its colour).
     *
     * @param list<string> $terrainNames terrain_colors names
     * @return list<string> names of the tiles generated
     */
    public function generateForTerrains(array $terrainNames, string $layer = self::GROUND_LAYER): array
    {
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);
        $skipKeys = $this->existingWangKeys($cfg);

        $plain = [];
        foreach ($cfg['tiles'] as $name => $spec) {
            if (is_string($spec) && in_array($spec, $terrainNames, true)) {
                $plain[$spec] ??= (string) $name;
            }
        }
        $names = array_values($plain);
        sort($names);

        // Subsets of at most four names, built in sorted order; a single name needs no transition
        $sets = [[]];
        foreach ($names as $name) {
            foreach ($sets as $set) {
                if (count($set) < self::CORNER_COUNT) {
                    $sets[] = [...$set, $name];
                }
            }
        }
        $sets = array_filter($sets, static fn (array $set): bool => count($set) >= 2);

        $generated = [];
        foreach ($sets as $set) {
            $generated = [...$generated, ...$this->generateSet($cfg, $layer, $set, $skipKeys)];
        }
        if ($generated !== []) {
            $this->saveTerrains($terrains);
        }

        return $generated;
    }

    /**
     * Classification des tuiles du sol d'un plan : chaque nom distinct posé
     * (tous niveaux z), avec son statut terrain (tuile pleine déclarée dans
     * en base) et son nombre d'occurrences. Les fondus générés
     * (déclarés par wangId) sont signalés à part : ils ne se classent pas.
     *
     * @return list<array{name: string, isTerrain: bool, isTransition: bool, count: int}>
     */
    public function planTileClassification(string $plan, string $layer = self::GROUND_LAYER): array
    {
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);

        $counts = [];
        foreach ($this->gridsForPlan($plan, $layer) as $grid) {
            foreach ($grid as $name) {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        ksort($counts);

        $classification = [];
        foreach ($counts as $name => $count) {
            $classification[] = [
                'name'         => $name,
                'isTerrain'    => is_string($cfg['tiles'][$name] ?? null),
                'isTransition' => is_array($cfg['tiles'][$name] ?? null),
                'count'        => $count,
            ];
        }

        return $classification;
    }

    /**
     * Classe des tuiles comme terrain / hors terrain et sauvegarde
     * les terrains. Déclarer = tuile pleine de sa propre couleur (ajoutée
     * en FIN de liste : les wangId des fondus existants référencent les
     * couleurs par index, l'ordre ne doit jamais bouger). Déclasser =
     * retirer le mapping de tuile pleine SANS toucher à la liste des
     * couleurs ni aux fondus (une couleur orpheline est inoffensive, un
     * index décalé corromprait tous les wangId).
     *
     * Les entrées de fondus (trans_*, wangId) ne sont jamais modifiées.
     *
     * @param list<string> $terrainNames    tuiles à déclarer comme terrain
     * @param list<string> $nonTerrainNames tuiles à déclasser
     * @return array{declared: list<string>, undeclared: list<string>}
     */
    public function classifyTiles(string $layer, array $terrainNames, array $nonTerrainNames): array
    {
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);

        $declared = [];
        foreach ($terrainNames as $name) {
            if (!preg_match(TileCatalogService::ASSET_NAME_PATTERN, $name)
                || is_array($cfg['tiles'][$name] ?? null)   // fondu : intouchable
                || is_string($cfg['tiles'][$name] ?? null)  // déjà terrain
            ) {
                continue;
            }
            if (!in_array($name, $cfg['colors'], true)) {
                $cfg['colors'][] = $name;
            }
            $cfg['tiles'][$name] = $name;
            $declared[] = $name;
        }

        $undeclared = [];
        foreach ($nonTerrainNames as $name) {
            if (is_string($cfg['tiles'][$name] ?? null)) {
                unset($cfg['tiles'][$name]);
                $undeclared[] = $name;
            }
        }

        if ($declared !== [] || $undeclared !== []) {
            $this->saveTerrains($terrains);
        }

        return ['declared' => $declared, 'undeclared' => $undeclared];
    }

    /**
     * Visibilité des tuiles de transition pour un plan : vraie pour celles
     * dont tous les biomes sont présents sur le sol du plan — restreint au
     * seul niveau $z s'il est fourni (un fondu ne traverse jamais deux
     * niveaux). Sert à l'éditeur web (scripts/tiled) pour ne pas noyer la
     * palette sous les milliers de fondus générés : poser un nouveau biome
     * puis générer ses transitions (admin/terrain-transitions.php) les fait
     * apparaître au rechargement de l'éditeur.
     *
     * @return array<string, bool> tuile trans_* déclarée => pertinente pour ce plan
     */
    public function transitionVisibilityForPlan(string $plan, ?int $z = null, string $layer = self::GROUND_LAYER): array
    {
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);

        $names = [];
        foreach ($this->gridsForPlan($plan, $layer) as $gridZ => $grid) {
            if ($z === null || $gridZ === $z) {
                $names += array_flip($grid);
            }
        }

        $presentColors = [];
        foreach (array_keys($names) as $name) {
            $color = $cfg['tiles'][$name] ?? null;
            if (is_string($color)) {
                $index = array_search($color, $cfg['colors'], true);
                if ($index !== false) {
                    $presentColors[$index + 1] = true;
                }
            }
        }

        $visibility = [];
        foreach ($cfg['tiles'] as $name => $spec) {
            if (!is_array($spec)) {
                continue;
            }
            $visible = true;
            foreach ($spec as $colorIndex) {
                if ($colorIndex !== 0 && !isset($presentColors[$colorIndex])) {
                    $visible = false;
                    break;
                }
            }
            $visibility[$name] = $visible;
        }

        return $visibility;
    }

    /**
     * Fondus déclarés pertinents pour un plan (tous ses biomes présents,
     * tous niveaux z), groupés par ensemble de biomes — la vue « voir et
     * choisir quoi régénérer » de la page admin.
     *
     * @return array<string, list<string>> "couleurA / couleurB[ / …]" => noms de fondus
     */
    public function planTransitionsBySet(string $plan, string $layer = self::GROUND_LAYER): array
    {
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);
        $visibility = $this->transitionVisibilityForPlan($plan, null, $layer);

        $bySet = [];
        foreach ($cfg['tiles'] as $name => $spec) {
            if (!is_array($spec) || empty($visibility[$name])) {
                continue;
            }
            $colorIndexes = array_values(array_unique(array_filter($spec)));
            sort($colorIndexes);
            $label = implode(' / ', array_map(
                fn(int $index) => $cfg['colors'][$index - 1] ?? ('#' . $index),
                $colorIndexes
            ));
            $bySet[$label][] = (string) $name;
        }
        ksort($bySet);
        foreach ($bySet as &$names) {
            sort($names);
        }

        return $bySet;
    }

    /**
     * Réécrit les PNG de fondus déclarés depuis les images de base
     * ACTUELLES, sans toucher aux wangId. À utiliser après un changement
     * d'art d'un biome, ou pour réparer des fondus corrompus — cas vécu :
     * blends tirant vers le noir, générés depuis des PNG à palette avant le
     * correctif imagepalettetotruecolor de loadTile.
     *
     * $names restreint aux fondus voulus (la page admin passe la sélection
     * de l'utilisateur, jamais tout le catalogue : des milliers de fichiers) ;
     * null = tous les fondus déclarés de la couche.
     *
     * Chaque nom est re-décomposé en tuiles composantes + code de coins,
     * et la décomposition est validée contre le wangId stocké (les noms de
     * tuiles peuvent contenir des underscores : seule la coupure dont les
     * couleurs correspondent est la bonne).
     *
     * @param list<string>|null $names
     * @return array{regenerated: int, unparsed: list<string>}
     */
    public function regenerateTransitionImages(string $layer = self::GROUND_LAYER, ?array $names = null): array
    {
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);
        $imgDir = $this->root . '/img/' . $layer;

        $fullNames = array_keys(array_filter($cfg['tiles'], 'is_string'));
        $wanted = $names === null ? null : array_fill_keys($names, true);

        $regenerated = 0;
        $unparsed = [];

        foreach ($cfg['tiles'] as $name => $spec) {
            if (!is_array($spec) || ($wanted !== null && !isset($wanted[$name]))) {
                continue;
            }

            $parsed = $this->parseTransitionName((string) $name, $fullNames, $spec, $cfg);
            if ($parsed === null) {
                $unparsed[] = (string) $name;
                continue;
            }
            [$tileNames, $code] = $parsed;

            $images = array_map(fn(string $tile) => $this->loadTile($imgDir, $tile), $tileNames);
            $tuple = array_map(fn(string $letter) => ord($letter) - ord('a'), str_split($code));
            $blend = $this->blendCorners(array_map(fn(int $i) => $images[$i], $tuple));

            if (!imagepng($blend, $imgDir . '/' . $name . '.png')) {
                throw new RuntimeException('Écriture impossible : ' . $imgDir . '/' . $name . '.png');
            }
            $regenerated++;
        }

        return ['regenerated' => $regenerated, 'unparsed' => $unparsed];
    }

    /**
     * Deletes a plan's transitions, even those laid on the map: the ones
     * declared for its biome sets plus any trans_* on its ground. Files and
     * wangId entries go; every cell carrying one, on any plan, falls back
     * to the biome of its top-left corner (or is emptied when the name
     * cannot be decomposed), ready for a fresh generation.
     *
     * @return array{deleted: int, cellsReplaced: int, cellsEmptied: int}
     */
    public function deletePlanTransitions(string $plan, string $layer = self::GROUND_LAYER): array
    {
        $names = array_merge([], ...array_values($this->planTransitionsBySet($plan, $layer)));
        foreach ($this->gridsForPlan($plan, $layer) as $grid) {
            $names = array_merge($names, array_filter($grid, fn(string $name) => str_starts_with($name, 'trans_')));
        }
        $names = array_unique($names);

        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);
        $fullNames = array_keys(array_filter($cfg['tiles'], 'is_string'));
        $imgDir = $this->root . '/img/' . $layer;
        $connection = $this->connection();

        $replaced = 0;
        $emptied = 0;
        foreach ($names as $name) {
            $spec = $cfg['tiles'][$name] ?? null;
            $parsed = is_array($spec) ? $this->parseTransitionName($name, $fullNames, $spec, $cfg) : null;
            if ($parsed !== null) {
                [$tileNames, $code] = $parsed;
                $replaced += (int) $connection->executeStatement('UPDATE map_' . $layer . ' SET name = ? WHERE name = ?',
                    [$tileNames[ord($code[0]) - ord('a')], $name]);
            } else {
                $emptied += (int) $connection->executeStatement('DELETE FROM map_' . $layer . ' WHERE name = ?', [$name]);
            }

            unset($cfg['tiles'][$name]);
            foreach (TileCatalogService::IMAGE_EXTENSIONS as $ext) {
                $path = $imgDir . '/' . $name . '.' . $ext;
                if (is_file($path) && !unlink($path)) {
                    throw new RuntimeException('Suppression impossible : ' . $path);
                }
            }
        }

        if ($names !== []) {
            $this->saveTerrains($terrains);
            \App\Service\Map\BoardChanges::world();
        }

        return ['deleted' => count($names), 'cellsReplaced' => $replaced, 'cellsEmptied' => $emptied];
    }

    /**
     * New names of the transitions built on tile $old once it becomes $new:
     * the name is decomposed against its wangId, so only the matching part
     * is replaced. Names that cannot be decomposed are left as they are —
     * their wangId points to a colour index, they keep working.
     *
     * @param array{colors: list<string>, tiles: array<string, mixed>} $cfg
     * @return array{renamed: array<string, string>, unparsed: list<string>}
     */
    public function transitionRenames(array $cfg, string $old, string $new): array
    {
        $fullNames = array_keys(array_filter($cfg['tiles'], 'is_string'));
        $renamed = [];
        $unparsed = [];

        foreach ($cfg['tiles'] as $name => $spec) {
            $name = (string) $name;
            if (!is_array($spec) || !str_contains($name, '_' . $old . '_')) {
                continue;
            }
            $parsed = $this->parseTransitionName($name, $fullNames, $spec, $cfg);
            if ($parsed === null) {
                $unparsed[] = $name;
                continue;
            }
            [$tileNames, $code] = $parsed;
            if (in_array($old, $tileNames, true)) {
                $tileNames = array_map(fn(string $tile) => $tile === $old ? $new : $tile, $tileNames);
                $renamed[$name] = ColorService::transitionTileName($tileNames, $code);
            }
        }

        return ['renamed' => $renamed, 'unparsed' => $unparsed];
    }

    /**
     * Orphan cleanup over the whole layer, laid transitions never touched:
     * declarations whose image is gone, and trans_* images nobody declares.
     *
     * @return array{declarations: list<string>, files: list<string>, laidWithoutImage: list<string>}
     */
    public function cleanupOrphanTransitions(string $layer = self::GROUND_LAYER): array
    {
        if (!isset(TiledMapService::rowLayers()[$layer])) {
            throw new RuntimeException('Couche inconnue : ' . $layer);
        }
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, $layer);
        $imgDir = $this->root . '/img/' . $layer;

        $laid = array_fill_keys($this->connection()->fetchFirstColumn(
            "SELECT DISTINCT name FROM map_{$layer} WHERE name LIKE 'trans\\_%'"
        ), true);

        $images = [];
        foreach (glob($imgDir . '/trans_*') ?: [] as $path) {
            $images[pathinfo($path, PATHINFO_FILENAME)][] = $path;
        }

        $declarations = [];
        foreach ($cfg['tiles'] as $name => $spec) {
            $name = (string) $name;
            if (is_array($spec) && !isset($images[$name]) && !isset($laid[$name])) {
                unset($cfg['tiles'][$name]);
                $declarations[] = $name;
            }
        }

        $files = [];
        foreach ($images as $name => $paths) {
            if (is_array($cfg['tiles'][$name] ?? null) || isset($laid[$name])) {
                continue;
            }
            foreach ($paths as $path) {
                if (!unlink($path)) {
                    throw new RuntimeException('Suppression impossible : ' . $path);
                }
                $files[] = basename($path);
            }
        }

        $laidWithoutImage = array_values(array_filter(
            array_map('strval', array_keys($laid)),
            fn(string $name) => !isset($images[$name])
        ));

        if ($declarations !== []) {
            $this->saveTerrains($terrains);
        }
        if ($files !== []) {
            \App\Service\Map\BoardChanges::world();
        }

        return ['declarations' => $declarations, 'files' => $files, 'laidWithoutImage' => $laidWithoutImage];
    }

    /**
     * Décompose un nom de fondu (trans_<A>_<B>[_<C>[_<D>]]_<code>) en tuiles
     * composantes, dans l'ordre des lettres du code. Toutes les coupures
     * possibles en noms de tuiles pleines connus sont essayées ; celle dont
     * les couleurs reproduisent le wangId stocké gagne.
     *
     * @param list<string> $fullNames tuiles pleines déclarées
     * @param list<int> $wangId wangId stocké, la référence
     * @param array{colors: list<string>, tiles: array<string, mixed>} $cfg
     * @return array{list<string>, string}|null [tuiles, code] ou null
     */
    private function parseTransitionName(string $name, array $fullNames, array $wangId, array $cfg): ?array
    {
        if (!preg_match('/^trans_(.+)_([a-d]{4})$/', $name, $matches)) {
            return null;
        }
        $code = $matches[2];

        $letters = array_unique(str_split($code));
        sort($letters);
        $count = count($letters);
        if ($letters !== array_slice(['a', 'b', 'c', 'd'], 0, $count)) {
            return null;
        }

        $tuple = array_map(fn(string $letter) => ord($letter) - ord('a'), str_split($code));

        foreach ($this->tileNameSplits(explode('_', $matches[1]), $count, array_flip($fullNames)) as $tileNames) {
            $probe = $cfg;
            $indexes = array_map(fn(string $tile) => $this->colorIndexOf($probe, $tile), $tileNames);
            if ($this->tupleWangId($tuple, $indexes) === $wangId) {
                return [$tileNames, $code];
            }
        }

        return null;
    }

    /**
     * Toutes les coupures de morceaux d'un nom composé en $count noms de
     * tuiles connus (backtracking).
     *
     * @param list<string> $parts
     * @param array<string, int> $known noms de tuiles pleines (clés)
     * @return list<list<string>>
     */
    private function tileNameSplits(array $parts, int $count, array $known): array
    {
        if ($count === 1) {
            $name = implode('_', $parts);
            return isset($known[$name]) ? [[$name]] : [];
        }

        $splits = [];
        for ($i = 1; $i <= count($parts) - ($count - 1); $i++) {
            $head = implode('_', array_slice($parts, 0, $i));
            if (!isset($known[$head])) {
                continue;
            }
            foreach ($this->tileNameSplits(array_slice($parts, $i), $count - 1, $known) as $tail) {
                $splits[] = [$head, ...$tail];
            }
        }

        return $splits;
    }

    /* ------------------------------------------------------------------ */
    /* Génération                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Génère les tuiles de transition d'un ensemble de 2 à 4 biomes et
     * déclare leurs wangId dans $cfg (non sauvegardé : au appelant de
     * persister via saveTerrains). $skipKeys (clés wangKey) restreint aux
     * affectations encore absentes ; vide = tout (ré)générer.
     *
     * @param array{colors: list<string>, tiles: array<string, mixed>} $cfg modifié en place
     * @param list<string> $tileNames dans l'ordre des lettres du code
     * @param array<string, true> $skipKeys
     * @return list<string> noms des tuiles générées
     */
    public function generateSet(array &$cfg, string $layer, array $tileNames, array $skipKeys = []): array
    {
        $imgDir = $this->root . '/img/' . $layer;

        foreach ($tileNames as $name) {
            if (!preg_match(TileCatalogService::ASSET_NAME_PATTERN, $name)) {
                throw new RuntimeException('Nom de tuile invalide : ' . $name);
            }
        }
        if ($this->sameColorConflict($cfg, $tileNames)) {
            throw new RuntimeException('Biomes de même couleur, transitions impossibles : '
                . implode(', ', $tileNames));
        }
        if (!is_dir($imgDir) || !is_writable($imgDir)) {
            throw new RuntimeException('Dossier non inscriptible : ' . $imgDir);
        }

        $images = array_map(fn(string $name) => $this->loadTile($imgDir, $name), $tileNames);
        $indexes = $this->colorIndexesOf($cfg, $tileNames);

        $generated = [];
        foreach ($this->surjectiveTuples(count($tileNames)) as $tuple) {
            $wangId = $this->tupleWangId($tuple, $indexes);
            if (isset($skipKeys[$this->wangKey($wangId)])) {
                continue;
            }

            $name = $this->writeTransition($imgDir, $tileNames, $tuple, $images);
            $cfg['tiles'][$name] = $wangId;
            $generated[] = $name;
        }

        return $generated;
    }

    /**
     * @param list<string> $tileNames
     * @param array{int, int, int, int} $tuple index in $tileNames per corner
     * @param list<GdImage> $images those of $tileNames
     * @return string the tile's name
     */
    private function writeTransition(string $imgDir, array $tileNames, array $tuple, array $images): string
    {
        $code = implode('', array_map(fn(int $i) => chr(ord('a') + $i), $tuple));
        $name = ColorService::transitionTileName($tileNames, $code);
        if (!imagepng($this->blendCorners(array_map(fn(int $i) => $images[$i], $tuple)), $imgDir . '/' . $name . '.png')) {
            throw new RuntimeException('Écriture impossible : ' . $imgDir . '/' . $name . '.png');
        }

        return $name;
    }

    /**
     * The ground tile of each group of four corners, generated where
     * missing: only those asked for, where generateSet() makes every one of
     * a set. Four equal corners take the plain tile.
     *
     * @param list<array{string, string, string, string}> $corners plain tiles, top left, top right, bottom right, bottom left
     * @return array{tiles: array<string, string>, generated: int, missing: list<string>}
     *     tiles by "a|b|c|d"; missing: plain tiles without a readable image, their groups have no tile
     */
    public function tilesForCorners(array $corners): array
    {
        $terrains = $this->loadTerrains();
        $cfg = &$this->layerConfig($terrains, self::GROUND_LAYER);
        $imgDir = $this->root . '/img/' . self::GROUND_LAYER;
        $known = [];
        foreach ($cfg['tiles'] as $name => $spec) {
            if (is_array($spec)) {
                $known[$this->wangKey($spec)] = (string) $name;
            }
        }

        $tiles = $missing = [];
        $generated = 0;
        $isNew = false;
        foreach ($corners as $four) {
            $key = implode('|', $four);
            $names = array_values(array_unique($four));
            sort($names);
            if (isset($tiles[$key]) || array_intersect_key($missing, array_flip($names)) !== []) {
                continue;
            }
            if (count($names) === 1) {
                $tiles[$key] = $names[0];
                continue;
            }
            if ($this->sameColorConflict($cfg, $names)) {
                continue;
            }
            $tuple = array_map(static fn (string $name): int => (int) array_search($name, $names, true), $four);
            $images = [];
            foreach ($names as $name) {
                try {
                    $images[] = $this->loadTile($imgDir, $name);
                } catch (RuntimeException) {
                    $missing[$name] = true;
                }
            }
            if (count($images) < count($names)) {
                continue;
            }
            $wangId = $this->tupleWangId($tuple, $this->colorIndexesOf($cfg, $names));
            $tile = $known[$this->wangKey($wangId)] ?? null;
            if ($tile === null || !is_file($imgDir . '/' . $tile . '.png')) {
                $generated++;
                $tile = $this->writeTransition($imgDir, $names, $tuple, $images);
                $isNew = $isNew || !isset($cfg['tiles'][$tile]);
                $cfg['tiles'][$tile] = $wangId;
            }
            $tiles[$key] = $tile;
        }
        if ($isNew) {
            $this->saveTerrains($terrains);
        }

        return ['tiles' => $tiles, 'generated' => $generated, 'missing' => array_keys($missing)];
    }

    /**
     * Deux biomes de l'ensemble partagent-ils la même couleur de terrain ?
     * (wangId incapable de les distinguer — transitions sans objet)
     *
     * @param array{colors: list<string>, tiles: array<string, mixed>} $cfg
     * @param list<string> $tileNames
     */
    public function sameColorConflict(array $cfg, array $tileNames): bool
    {
        $colors = [];
        foreach ($tileNames as $name) {
            $color = $cfg['tiles'][$name] ?? $name;
            $colors[] = is_string($color) ? $color : $name;
        }
        return count(array_unique($colors)) !== count($colors);
    }

    /**
     * Toutes les affectations de coins (TL,TR,BR,BL) sur $count biomes où
     * chaque biome apparaît au moins une fois : 14 pour 2, 36 pour 3, 24
     * pour 4.
     *
     * @return list<array{int, int, int, int}>
     */
    public function surjectiveTuples(int $count): array
    {
        $tuples = [];
        $total = $count ** self::CORNER_COUNT;

        for ($n = 0; $n < $total; $n++) {
            $tuple = [];
            $used = [];
            for ($c = self::CORNER_COUNT - 1, $rest = $n; $c >= 0; $c--) {
                $tuple[$c] = $rest % $count;
                $used[$tuple[$c]] = true;
                $rest = intdiv($rest, $count);
            }
            if (count($used) === $count) {
                ksort($tuple);
                $tuples[] = $tuple;
            }
        }

        return $tuples;
    }

    /** Clé d'identité d'un wangId de coins : couleurs TL,TR,BR,BL. */
    public function wangKey(array $wangId): string
    {
        return implode(',', array_map(fn(int $p) => $wangId[$p], self::WANG_POSITIONS));
    }

    /**
     * Clés des wangId déjà déclarés, pour ne pas regénérer un fondu
     * équivalent sous un autre nom.
     *
     * @param array{tiles: array<string, mixed>} $cfg
     * @return array<string, true>
     */
    public function existingWangKeys(array $cfg): array
    {
        $keys = [];
        foreach ($cfg['tiles'] as $spec) {
            if (is_array($spec)) {
                $keys[$this->wangKey($spec)] = true;
            }
        }
        return $keys;
    }

    /* ------------------------------------------------------------------ */
    /* Interne                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Affectations d'un ensemble encore absentes du set de terrain.
     *
     * @param array{colors: list<string>, tiles: array<string, mixed>} $cfg
     * @param list<string> $tileNames
     * @param array<string, true> $existingKeys
     * @return list<array{int, int, int, int}>
     */
    private function missingTuples(array $cfg, array $tileNames, array $existingKeys): array
    {
        // colorIndexOf déclare au besoin : travailler sur une copie pour
        // qu'un simple audit ne modifie pas la configuration
        $probe = $cfg;
        $indexes = $this->colorIndexesOf($probe, $tileNames);

        return array_values(array_filter(
            $this->surjectiveTuples(count($tileNames)),
            fn(array $tuple) => !isset($existingKeys[$this->wangKey($this->tupleWangId($tuple, $indexes))])
        ));
    }

    /**
     * @param array{int, int, int, int} $tuple index de biome par coin TL,TR,BR,BL
     * @param list<int> $indexes couleurs (1-based) des biomes
     * @return list<int> wangId Tiled (8 entrées)
     */
    private function tupleWangId(array $tuple, array $indexes): array
    {
        $wangId = [0, 0, 0, 0, 0, 0, 0, 0];
        foreach (self::WANG_POSITIONS as $corner => $position) {
            $wangId[$position] = $indexes[$tuple[$corner]];
        }
        return $wangId;
    }

    /**
     * A loop, not array_map: an arrow function works on a copy of $cfg and
     * would lose the colours it declares.
     *
     * @param array{colors: list<string>, tiles: array<string, mixed>} $cfg
     * @param list<string> $tiles
     * @return list<int>
     */
    private function colorIndexesOf(array &$cfg, array $tiles): array
    {
        $indexes = [];
        foreach ($tiles as $tile) {
            $indexes[] = $this->colorIndexOf($cfg, $tile);
        }

        return $indexes;
    }

    /**
     * Index (1-based) de la couleur d'une tuile pleine, déclarée au besoin.
     *
     * @param array{colors: list<string>, tiles: array<string, mixed>} $cfg
     */
    private function colorIndexOf(array &$cfg, string $tile): int
    {
        $color = $cfg['tiles'][$tile] ?? null;
        if (!is_string($color)) {
            $color = $tile;
            if (!in_array($color, $cfg['colors'], true)) {
                $cfg['colors'][] = $color;
            }
            $cfg['tiles'][$tile] = $color;
        }
        return (int) array_search($color, $cfg['colors'], true) + 1;
    }

    /** Charge une image de tuile (png/webp/gif) redimensionnée en 50x50, avec cache. */
    private function loadTile(string $dir, string $name): GdImage
    {
        if (isset($this->tileImages[$name])) {
            return $this->tileImages[$name];
        }

        $size = TiledMapService::TILE_SIZE;
        foreach (TileCatalogService::IMAGE_EXTENSIONS as $ext) {
            $path = $dir . '/' . $name . '.' . $ext;
            // GD cannot rasterize svg: an animated tile blends from its static sibling
            if ($ext === 'svg' || !file_exists($path)) {
                continue;
            }
            $image = match ($ext) {
                'png' => imagecreatefrompng($path),
                'webp' => imagecreatefromwebp($path),
                'gif' => imagecreatefromgif($path),
            };
            if (!$image) {
                break;
            }
            // PNG/GIF à palette : imagecolorat y renvoie l'INDEX de palette,
            // pas la couleur — le fondu tirait vers le noir sur les serveurs
            // dont le GD ne convertit pas en vraies couleurs au redimension-
            // nement (taille inchangée). Conversion explicite, partout.
            if (!imageistruecolor($image) && !imagepalettetotruecolor($image)) {
                break;
            }
            $scaled = imagescale($image, $size, $size);
            if ($scaled === false) {
                break;
            }
            imagealphablending($scaled, false);
            imagesavealpha($scaled, true);
            return $this->tileImages[$name] = $scaled;
        }

        throw new RuntimeException("Image introuvable ou illisible : $dir/$name.{png,webp,gif}");
    }

    /**
     * Poids bilinéaires des 4 coins (ordre TL,TR,BR,BL), calculés une seule
     * fois : en chaque pixel, la somme des 4 poids vaut 1.
     *
     * @return list<list<list<float>>>
     */
    private function weights(): array
    {
        if ($this->cornerWeights !== null) {
            return $this->cornerWeights;
        }

        $size = TiledMapService::TILE_SIZE;
        $weights = [[], [], [], []];
        for ($y = 0; $y < $size; $y++) {
            $v = $y / ($size - 1);
            for ($x = 0; $x < $size; $x++) {
                $u = $x / ($size - 1);
                $weights[0][$y][$x] = (1 - $u) * (1 - $v); // TL
                $weights[1][$y][$x] = $u * (1 - $v);       // TR
                $weights[2][$y][$x] = $u * $v;             // BR
                $weights[3][$y][$x] = (1 - $u) * $v;       // BL
            }
        }

        return $this->cornerWeights = $weights;
    }

    /**
     * Fondu des images de coins : chaque pixel est la somme des 4 images de
     * coin pondérée par les poids bilinéaires (le fondu A/B historique en
     * est le cas particulier à 2 images).
     *
     * @param array{GdImage, GdImage, GdImage, GdImage} $images par coin TL,TR,BR,BL
     */
    private function blendCorners(array $images): GdImage
    {
        $size = TiledMapService::TILE_SIZE;
        $weights = $this->weights();

        $out = imagecreatetruecolor($size, $size);
        imagealphablending($out, false);
        imagesavealpha($out, true);

        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $alpha = $red = $green = $blue = 0.0;
                for ($c = 0; $c < self::CORNER_COUNT; $c++) {
                    $w = $weights[$c][$y][$x];
                    if ($w == 0.0) {
                        continue;
                    }
                    $pixel = imagecolorat($images[$c], $x, $y);
                    $alpha += (($pixel >> 24) & 0x7F) * $w;
                    $red   += (($pixel >> 16) & 0xFF) * $w;
                    $green += (($pixel >> 8) & 0xFF) * $w;
                    $blue  += ($pixel & 0xFF) * $w;
                }
                imagesetpixel($out, $x, $y, ((int) round($alpha) << 24)
                    | ((int) round($red) << 16) | ((int) round($green) << 8) | (int) round($blue));
            }
        }

        return $out;
    }
}
