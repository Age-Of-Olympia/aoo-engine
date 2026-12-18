<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use App\Service\Map\StructureTypeService;

/**
 * Inventaire et gestion des images de tuiles (img/<couche>) pour le panneau
 * admin « Tuiles & images » : lister chaque image avec ses diagnostics
 * (PNG à palette — cause des fondus noirs —, taille hors palette d'éditeur,
 * nom invalide, formats multiples, image référencée en base mais absente,
 * image inutilisée), ajouter (en PNG vraies couleurs, WebP gardé), supprimer
 * et renommer avec garde-fous (une image encore posée sur une carte ne se
 * supprime pas ; un renommage met à jour les cartes et les terrains).
 *
 * Les fondus générés (trans_*) ne sont pas inventoriés un à un : ils se
 * gèrent depuis la page Transitions de terrain.
 */
class TileAssetService
{
    private ?EntityManagerInterface $entityManager;
    private string $root;

    public function __construct(?EntityManagerInterface $entityManager = null, ?string $root = null)
    {
        $this->entityManager = $entityManager;
        $this->root = $root ?? (($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__, 2));
    }

    /** Couches gérées : celles qui ont un dossier d'images et une table map_*. */
    public function layers(): array
    {
        return array_keys(TiledMapService::AUTHORABLE_LAYERS);
    }

    /**
     * Inventaire d'une couche : une entrée par nom (image présente OU nom
     * référencé en base sans image), avec diagnostics et nombre d'usages.
     *
     * @return array{
     *   entries: list<array{name: string, files: list<string>, width: int, height: int,
     *                       usage: int, isTerrain: bool, problems: list<string>, missing: bool, plans: list<string>,
     *                       hidden: bool}>,
     *   transitions: int
     * }
     */
    public function inventory(string $layer): array
    {
        $this->assertLayer($layer);
        $dir = $this->root . '/img/' . TiledMapService::layerImageDir($layer);

        // Fichiers présents, groupés par nom (toutes extensions)
        $files = [];
        foreach (is_dir($dir) ? scandir($dir) : [] as $fileName) {
            $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            if (!in_array($ext, TileCatalogService::IMAGE_EXTENSIONS, true)) {
                continue;
            }
            $files[pathinfo($fileName, PATHINFO_FILENAME)][] = $fileName;
        }
        ksort($files);

        $transitions = 0;
        $usage = $this->usageByName($layer);
        $terrainTiles = $layer === TerrainTransitionService::GROUND_LAYER
            ? $this->declaredTerrainTiles($layer) : [];

        $planGrounds = $layer === TerrainTransitionService::GROUND_LAYER ? $this->planGrounds() : [];
        $hidden = $this->palette()->hiddenNames($layer);

        $entries = [];
        foreach ($files as $name => $nameFiles) {
            if (str_starts_with((string) $name, 'trans_')) {
                $transitions++;
                continue;
            }
            $entry = $this->buildEntry($layer, (string) $name, $nameFiles, $usage, $terrainTiles);
            $entry['plans'] = $planGrounds[$name] ?? [];
            $entry['hidden'] = isset($hidden[$name]);
            if ($entry['plans'] !== []) {
                // A plan ground is drawn under every bare cell: in use
                $entry['problems'] = array_values(array_diff($entry['problems'], ['posée sur aucune carte']));
            }
            $entries[] = $entry;
        }

        // Noms posés sur les cartes dont l'image a disparu : tuiles cassées
        foreach ($usage as $name => $count) {
            if (!isset($files[$name]) && !str_starts_with((string) $name, 'trans_')) {
                $entries[] = [
                    'name' => (string) $name, 'files' => [], 'width' => 0, 'height' => 0,
                    'usage' => $count, 'isTerrain' => isset($terrainTiles[$name]),
                    'problems' => ["référencée sur les cartes ({$count} case(s)) mais image absente — tuile cassée en jeu"],
                    'missing' => true, 'plans' => [], 'hidden' => false,
                ];
            }
        }

        return ['entries' => $entries, 'transitions' => $transitions];
    }

    /**
     * Ajoute une image : validée, PNG et GIF convertis en PNG vraies couleurs
     * (les PNG à palette ont produit des fondus noirs — on normalise à
     * l'entrée), WebP conservé tel quel. With $replace, the image of that
     * name changes: the cells that show it keep it, with its new look.
     */
    public function add(string $layer, string $name, string $tmpPath, bool $replace = false): void
    {
        $this->assertLayer($layer);
        $this->assertName($name);
        $existing = $this->existingFiles($layer, $name);
        if ($existing !== [] && !$replace) {
            throw new RuntimeException("L'image « {$name} » existe déjà dans cette couche.");
        }
        if (!is_file($tmpPath) || filesize($tmpPath) > TileCatalogService::IMAGE_MAX_BYTES) {
            throw new RuntimeException('Fichier absent ou trop volumineux (max 4 Mo).');
        }

        $dir = $this->writableDir(TiledMapService::layerImageDir($layer));

        $info = @getimagesize($tmpPath);
        // WebP: no palette mode, maybe animated, referenced by .webp path; store as is
        if (($info['mime'] ?? '') === 'image/webp') {
            $this->unlinkAll($dir, $existing);
            if (!copy($tmpPath, $dir . '/' . $name . '.webp')) {
                throw new RuntimeException('Écriture impossible : ' . $dir . '/' . $name . '.webp');
            }
            \App\Service\Map\BoardChanges::world();
            return;
        }

        $image = match ($info['mime'] ?? '') {
            'image/png'  => imagecreatefrompng($tmpPath),
            'image/gif'  => imagecreatefromgif($tmpPath),
            default      => false,
        };
        if (!$image) {
            throw new RuntimeException('Image illisible (png, webp ou gif attendu).');
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        $this->unlinkAll($dir, $existing);
        if (!imagepng($image, $dir . '/' . $name . '.png')) {
            throw new RuntimeException('Écriture impossible : ' . $dir . '/' . $name . '.png');
        }
        \App\Service\Map\BoardChanges::world();
    }

    /**
     * Writes an SVG tile (admin composer or hand-written). Kept as SVG: its
     * filters and animations are the point. The file must stand alone —
     * the board loads it through <image>, where scripts never run and
     * external resources never load — so anything but inline content is
     * refused. $png, a static snapshot of it, is stored beside it as
     * <name>.png for Tiled, which draws no SVG filter. With $replace, the
     * other formats of that name go.
     */
    public function putSvg(string $layer, string $name, string $svg, bool $replace = false, string $png = ''): void
    {
        $this->assertLayer($layer);
        $this->assertName($name);
        if (strlen($svg) > TileCatalogService::IMAGE_MAX_BYTES) {
            throw new RuntimeException('SVG trop volumineux (max 4 Mo).');
        }
        $existing = $this->existingFiles($layer, $name);
        if ($existing !== [] && !$replace) {
            throw new RuntimeException("L'image « {$name} » existe déjà dans cette couche.");
        }
        $this->assertStandaloneSvg($svg);
        // Re-encoded through GD, so only pixels reach the disk
        $snapshot = $png === '' ? null : $this->decodePng($png);

        $dir = $this->writableDir(TiledMapService::layerImageDir($layer));
        foreach ($existing as $file) {
            unlink($dir . '/' . $file);
        }
        if (file_put_contents($dir . '/' . $name . '.svg', $svg) === false) {
            throw new RuntimeException('Écriture impossible : ' . $dir . '/' . $name . '.svg');
        }
        if ($snapshot !== null && !imagepng($snapshot, $dir . '/' . $name . '.png')) {
            throw new RuntimeException('Écriture impossible : ' . $dir . '/' . $name . '.png');
        }
        \App\Service\Map\BoardChanges::world();
    }

    private function decodePng(string $png): \GdImage
    {
        $info = strlen($png) <= TileCatalogService::IMAGE_MAX_BYTES ? @getimagesizefromstring($png) : false;
        $image = ($info['mime'] ?? '') === 'image/png' ? @imagecreatefromstring($png) : false;
        if (!$image) {
            throw new RuntimeException('Aperçu PNG illisible.');
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /** Root <svg>, no script, no event handler, no href but #id or data:image. */
    private function assertStandaloneSvg(string $svg): void
    {
        $doc = @simplexml_load_string($svg);
        if (!$doc || $doc->getName() !== 'svg') {
            throw new RuntimeException('SVG illisible : la racine doit être <svg>.');
        }
        $nodes = $doc->xpath('//*') ?: [];
        foreach ($nodes as $node) {
            if (strtolower($node->getName()) === 'script') {
                throw new RuntimeException('SVG refusé : <script> interdit.');
            }
            foreach ([$node->attributes(), $node->attributes('http://www.w3.org/1999/xlink')] as $attributes) {
                foreach ($attributes ?? [] as $attr => $value) {
                    $value = trim((string) $value);
                    if (str_starts_with(strtolower((string) $attr), 'on')) {
                        throw new RuntimeException("SVG refusé : attribut {$attr} interdit.");
                    }
                    if ($attr === 'href' && !str_starts_with($value, '#') && !str_starts_with($value, 'data:image/')) {
                        throw new RuntimeException('SVG refusé : seuls les href #id ou data:image/ sont admis.');
                    }
                }
            }
        }
    }

    /**
     * Supprime une image inutilisée. Refus si elle est encore posée sur une
     * carte, ou déclarée terrain (la déclasser d'abord sur la page
     * Transitions de terrain).
     */
    public function delete(string $layer, string $name): void
    {
        $this->assertLayer($layer);
        $files = $this->existingFiles($layer, $name);
        if ($files === []) {
            throw new RuntimeException("Image inconnue : {$name}.");
        }

        $usage = $this->usageByName($layer)[$name] ?? 0;
        if ($usage > 0) {
            throw new RuntimeException("« {$name} » est encore posée sur les cartes ({$usage} case(s)) — remplacez-la d'abord.");
        }
        if (isset($this->declaredTerrainTiles($layer)[$name])) {
            throw new RuntimeException("« {$name} » est déclarée terrain — déclassez-la d'abord (page Transitions de terrain).");
        }
        $this->assertNoPlanGround($layer, $name);

        foreach ($files as $file) {
            if (!unlink($this->root . '/img/' . TiledMapService::layerImageDir($layer) . '/' . $file)) {
                throw new RuntimeException('Suppression impossible : ' . $file);
            }
        }
        $this->palette()->forget($layer, $name);
        \App\Service\Map\BoardChanges::world();
    }

    /**
     * Déplace une image vers une autre couche (transformer une tuile de sol
     * en décor de premier plan, un élément en mur…). Le fichier change de
     * dossier, rien d'autre : refusé tant que l'image est posée sur une
     * carte dans sa couche d'origine (les cases la référenceraient dans le
     * vide) ou déclarée terrain. Si la couche cible référence déjà ce nom
     * en base sans image, le déplacement RÉPARE ces cases.
     */
    public function move(string $fromLayer, string $name, string $toLayer): void
    {
        $this->assertLayer($fromLayer);
        $this->assertLayer($toLayer);
        if ($fromLayer === $toLayer) {
            throw new RuntimeException('Couche cible identique à la couche actuelle.');
        }

        $files = $this->existingFiles($fromLayer, $name);
        if ($files === []) {
            throw new RuntimeException("Image inconnue : {$name}.");
        }
        if ($this->existingFiles($toLayer, $name) !== []) {
            throw new RuntimeException("« {$name} » existe déjà dans la couche {$toLayer}.");
        }

        $usage = $this->usageByName($fromLayer)[$name] ?? 0;
        if ($usage > 0) {
            throw new RuntimeException("« {$name} » est encore posée sur les cartes en couche {$fromLayer} "
                . "({$usage} case(s)) — remplacez-la d'abord.");
        }
        if ($fromLayer === TerrainTransitionService::GROUND_LAYER
            && isset($this->declaredTerrainTiles($fromLayer)[$name])) {
            throw new RuntimeException("« {$name} » est déclarée terrain — déclassez-la d'abord (page Transitions de terrain).");
        }
        $this->assertNoPlanGround($fromLayer, $name);

        $targetDir = $this->writableDir($toLayer);

        foreach ($files as $file) {
            if (!rename($this->root . '/img/' . $fromLayer . '/' . $file, $targetDir . '/' . $file)) {
                throw new RuntimeException('Déplacement impossible : ' . $file);
            }
        }
        $this->palette()->move($fromLayer, $name, $toLayer);
        \App\Service\Map\BoardChanges::world();
    }

    /**
     * Renomme une image ET toutes ses références : cases posées sur les
     * cartes (tous plans), et pour la couche sol l'entrée de terrain de
     * terrains (mapping + libellé de couleur, au même index — les
     * wangId référencent les couleurs par index, jamais déplacées) ainsi que
     * les fondus qui embarquent le nom (déclaration, fichier, cases).
     *
     * @return array{rowsUpdated: int, warnings: list<string>,
     *               transitions: array{renamed: array<string, string>, unparsed: list<string>}}
     */
    public function rename(string $layer, string $old, string $new): array
    {
        $this->assertLayer($layer);
        $this->assertName($new);
        $files = $this->existingFiles($layer, $old);
        if ($files === []) {
            throw new RuntimeException("Image inconnue : {$old}.");
        }
        if ($this->existingFiles($layer, $new) !== []) {
            throw new RuntimeException("« {$new} » existe déjà.");
        }

        $terrains = null;
        $cfg = null;
        $transitions = ['renamed' => [], 'unparsed' => []];
        if ($layer === TerrainTransitionService::GROUND_LAYER) {
            $service = new TerrainTransitionService($this->root);
            $terrains = $service->loadTerrains();
            $cfg = &$service->layerConfig($terrains, $layer);
            $transitions = $service->transitionRenames($cfg, $old, $new);

            foreach ($transitions['renamed'] as $to) {
                if (isset($cfg['tiles'][$to]) || $this->existingFiles($layer, $to) !== []) {
                    throw new RuntimeException("Le fondu « {$to} » existe déjà — renommage impossible.");
                }
            }
        }

        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            // An entity layer has no rows to follow: its types are renamed by TypeRenameService
            $rowsUpdated = isset(TiledMapService::rowLayers()[$layer]) ? (int) $connection->executeStatement(
                'UPDATE map_' . $layer . ' SET name = ? WHERE name = ?',
                [$new, $old]
            ) : 0;

            foreach ($files as $file) {
                $ext = pathinfo($file, PATHINFO_EXTENSION);
                if (!rename($this->root . '/img/' . TiledMapService::layerImageDir($layer) . '/' . $file,
                    $this->root . '/img/' . TiledMapService::layerImageDir($layer) . '/' . $new . '.' . $ext)) {
                    throw new RuntimeException('Renommage du fichier impossible : ' . $file);
                }
            }
            $this->palette()->rename($layer, $old, $new);

            foreach ($transitions['renamed'] as $from => $to) {
                $connection->executeStatement('UPDATE map_' . $layer . ' SET name = ? WHERE name = ?', [$to, $from]);
                foreach ($this->existingFiles($layer, $from) as $file) {
                    $dir = $this->root . '/img/' . TiledMapService::layerImageDir($layer) . '/';
                    if (!rename($dir . $file, $dir . $to . '.' . pathinfo($file, PATHINFO_EXTENSION))) {
                        throw new RuntimeException('Renommage du fichier impossible : ' . $file);
                    }
                }
                $cfg['tiles'][$to] = $cfg['tiles'][$from];
                unset($cfg['tiles'][$from]);
            }

            if ($cfg !== null && is_string($cfg['tiles'][$old] ?? null)) {
                $color = $cfg['tiles'][$old];
                unset($cfg['tiles'][$old]);
                // même index de couleur : les wangId existants restent valides
                $index = array_search($color, $cfg['colors'], true);
                if ($index !== false && $color === $old) {
                    $cfg['colors'][$index] = $new;
                    $color = $new;
                }
                $cfg['tiles'][$new] = $color;
            }
            if ($terrains !== null) {
                (new TerrainTransitionService($this->root))->saveTerrains($terrains);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        \App\Service\Map\BoardChanges::world();

        return [
            'rowsUpdated' => $rowsUpdated,
            'warnings'    => $this->renameWarnings($layer, $old),
            'transitions' => $transitions,
        ];
    }

    /**
     * Puts $new on every cell of every plan that shows $old in this layer.
     * The files stay: $old becomes unused and can then be deleted.
     *
     * @return int cells updated
     */
    public function replace(string $layer, string $old, string $new): int
    {
        $this->assertLayer($layer);
        if (!isset(TiledMapService::rowLayers()[$layer])) {
            throw new RuntimeException('Remplacement impossible sur une couche d\'entités : ' . $layer);
        }
        if ($old === $new) {
            throw new RuntimeException('Image de remplacement identique.');
        }
        if ($this->existingFiles($layer, $new) === []) {
            throw new RuntimeException("Image inconnue : {$new}.");
        }

        $table = 'map_' . $layer;
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            // A cell already showing $new keeps that row: (name, coords_id) is unique on some layers
            $merged = 0;
            if (!TiledMapService::AUTHORABLE_LAYERS[$layer]['paramsInKey']) {
                $merged = (int) $connection->executeStatement(
                    "DELETE o FROM {$table} o JOIN {$table} n ON n.coords_id = o.coords_id AND n.name = ? WHERE o.name = ?",
                    [$new, $old]
                );
            }
            $updated = $merged + (int) $connection->executeStatement("UPDATE {$table} SET name = ? WHERE name = ?", [$new, $old]);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        \App\Service\Map\BoardChanges::world();

        return $updated;
    }

    /* ------------------------------------------------------------------ */

    /**
     * @param list<string> $nameFiles
     * @param array<string, int> $usage
     * @param array<string, true> $terrainTiles
     * @return array{name: string, files: list<string>, width: int, height: int,
     *               usage: int, isTerrain: bool, problems: list<string>, missing: bool}
     */
    private function buildEntry(string $layer, string $name, array $nameFiles, array $usage, array $terrainTiles): array
    {
        $dir = $this->root . '/img/' . TiledMapService::layerImageDir($layer);
        // Precedence order; the scan's own list covers upper-case extensions
        $nameFiles = $this->existingFiles($layer, $name) ?: $nameFiles;
        $primary = $dir . '/' . $nameFiles[0];
        $size = TileCatalogService::imageSize($primary);
        $problems = [];

        if (!preg_match(TileCatalogService::ASSET_NAME_PATTERN, $name)) {
            $problems[] = 'nom invalide — ignorée par les éditeurs et la palette';
        }
        // A png beside an svg is its snapshot for Tiled (see putSvg), not a dead format
        $dead = array_diff(array_slice($nameFiles, 1), str_ends_with($nameFiles[0], '.svg') ? [$name . '.png'] : []);
        if ($dead !== []) {
            $problems[] = 'plusieurs formats (' . implode(', ', $nameFiles) . ') — seul ' . $nameFiles[0]
                . ' est dessiné (' . implode(' > ', TileCatalogService::IMAGE_EXTENSIONS) . '), morts : ' . implode(', ', $dead);
        }
        if (!$size) {
            $problems[] = 'image illisible';
        } elseif ($this->isPaletteImage($primary)) {
            $problems[] = 'image à palette — source des fondus noirs historiques ; convertie à la volée depuis le correctif, mais un ré-enregistrement en vraies couleurs est plus sûr';
        }

        $count = $usage[$name] ?? 0;
        // Les morceaux de structures composites (base-NN) se posent via la
        // structure entière : « inutilisée » serait un faux positif
        if ($count === 0 && !isset($terrainTiles[$name]) && $size && !preg_match('/-\d{2}$/', $name)) {
            $problems[] = 'posée sur aucune carte';
        }

        return [
            'name'      => $name,
            'files'     => $nameFiles,
            'width'     => $size[0] ?? 0,
            'height'    => $size[1] ?? 0,
            'usage'     => $count,
            'isTerrain' => isset($terrainTiles[$name]),
            'problems'  => $problems,
            'missing'   => false,
        ];
    }

    /**
     * PNG couleur indexée (type 3 dans l'en-tête IHDR) ou GIF : imagecolorat
     * y renvoie l'index de palette, pas la couleur. Sniff d'en-tête, pas de
     * décodage complet (des centaines de fichiers par couche).
     */
    private function isPaletteImage(string $path): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'gif') {
            return true;
        }
        if ($ext !== 'png') {
            return false;
        }
        $header = (string) @file_get_contents($path, false, null, 0, 26);
        return strlen($header) === 26 && ord($header[25]) === 3;
    }

    /** @return array<string, int> nom => nombre de cases sur toutes les cartes */
    private function usageByName(string $layer): array
    {
        $rows = $this->connection()->fetchAllKeyValue(
            'SELECT name, COUNT(*) FROM map_' . $layer . ' GROUP BY name'
        );
        return array_map('intval', $rows);
    }

    /** @return array<string, true> tuiles pleines déclarées terrain */
    private function declaredTerrainTiles(string $layer): array
    {
        try {
            $service = new TerrainTransitionService($this->root);
            $terrains = $service->loadTerrains();
            $cfg = &$service->layerConfig($terrains, $layer);
            return array_fill_keys(array_keys(array_filter($cfg['tiles'], 'is_string')), true);
        } catch (\Throwable $exception) {
            return [];
        }
    }

    /**
     * Références de configuration qu'un renommage NE met PAS à jour : à
     * vérifier à la main : le catalogue des types nomme aussi les murs et
     * ressources.
     *
     * @return list<string>
     */
    private function renameWarnings(string $layer, string $old): array
    {
        $warnings = [];

        if (StructureTypeService::isKnown($old)) {
            $warnings[] = "« {$old} » figure au catalogue des types — à renommer à la main";
        }

        return $warnings;
    }

    /** @return list<string> fichiers existants (toutes extensions) pour ce nom */
    private function existingFiles(string $layer, string $name): array
    {
        $files = [];
        foreach (TileCatalogService::IMAGE_EXTENSIONS as $ext) {
            if (is_file($this->root . '/img/' . TiledMapService::layerImageDir($layer) . '/' . $name . '.' . $ext)) {
                $files[] = $name . '.' . $ext;
            }
        }
        return $files;
    }

    private function assertLayer(string $layer): void
    {
        if (!isset(TiledMapService::AUTHORABLE_LAYERS[$layer])) {
            throw new RuntimeException('Couche inconnue : ' . $layer);
        }
    }

    private function assertName(string $name): void
    {
        if (!preg_match(TileCatalogService::ASSET_NAME_PATTERN, $name) || str_starts_with($name, 'trans_')) {
            throw new RuntimeException('Nom invalide (lettres, chiffres, _ . - ; préfixe trans_ réservé).');
        }
    }

    /**
     * Positions d'une tuile sur les cartes — pour le popover « Positions »
     * de la page d'admin (le compte seul ne dit pas OÙ aller la remplacer).
     *
     * @return list<string> « x, y (z) plan », bornées à $limit
     */
    public function positionsOfTile(string $layer, string $name, int $limit = 200): array
    {
        $this->assertLayer($layer);
        if (!isset(TiledMapService::rowLayers()[$layer])) {
            return [];
        }

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.x, c.y, c.z, c.plan FROM map_' . $layer . ' m
             INNER JOIN coords c ON m.coords_id = c.id
             WHERE m.name = ? ORDER BY c.plan, c.z, c.x, c.y LIMIT ' . $limit,
            [$name]
        );

        return array_map(
            static fn(array $row): string => $row['x'] . ', ' . $row['y'] . ' (z' . $row['z'] . ') ' . $row['plan'],
            $rows
        );
    }

    /**
     * Ground images plans draw under their bare cells: the bg, or without
     * one the slug-named fallback the board reads.
     *
     * @return array<string, list<string>> image name => plan slugs
     */
    private function planGrounds(): array
    {
        $grounds = [];
        foreach ($this->connection()->fetchAllKeyValue('SELECT slug, bg FROM plans') as $slug => $bg) {
            $grounds[$bg ? pathinfo((string) $bg, PATHINFO_FILENAME) : (string) $slug][] = (string) $slug;
        }

        return $grounds;
    }

    private function assertNoPlanGround(string $layer, string $name): void
    {
        if ($layer !== TerrainTransitionService::GROUND_LAYER) {
            return;
        }
        $plans = $this->planGrounds()[$name] ?? [];
        if ($plans !== []) {
            throw new RuntimeException("« {$name} » est le fond de " . count($plans) . ' plan(s) ('
                . implode(', ', $plans) . ') — changez-le d\'abord (page Plans).');
        }
    }

    /** Same connection as the file operations: a rename keeps its mark inside the transaction. */
    private function palette(): TilePaletteVisibilityService
    {
        $this->connection();

        return new TilePaletteVisibilityService($this->entityManager);
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        $this->entityManager ??= EntityManagerFactory::getEntityManager();
        return $this->entityManager->getConnection();
    }

    /** A layer's image folder, created on first use: img/ is not deployed, so a new layer has none */
    private function writableDir(string $folder): string
    {
        $dir = $this->root . '/img/' . $folder;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new RuntimeException('Dossier non inscriptible : ' . $dir);
        }
        return $dir;
    }

    /** @param list<string> $files */
    private function unlinkAll(string $dir, array $files): void
    {
        foreach ($files as $file) {
            unlink($dir . '/' . $file);
        }
    }
}
