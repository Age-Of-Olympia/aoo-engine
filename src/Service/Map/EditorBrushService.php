<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Service\BuildingService;
use App\Service\CellShadeService;
use App\Service\PlantsService;
use App\Service\ResourcePaletteService;
use Classes\Element;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The map editor's tools on cells. A cell that cannot take the tool says
 * why and the others still get it.
 */
final class EditorBrushService
{
    /** Tools no cell refuses: the whole zone in a few statements, as the shade */
    private const AT_ONCE = ['eraser', 'materials', 'tiles', 'marks', 'triggers'];
    /** Rows per statement */
    private const BATCH = 1000;

    private Connection $db;

    /** @var array<int, true> cells the biome brush already painted in this stroke */
    private array $biomePainted = [];

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The cells the tool will change: the biome brush paints whole biomes.
     *
     * @param list<int> $coordsIds
     * @return list<int>
     */
    public function reach(BrushStroke $stroke, array $coordsIds): array
    {
        if ($stroke->type !== 'biome_brush') {
            return $coordsIds;
        }
        $biomes = new BiomeBrushService($this->db);
        $reached = [];
        foreach ($coordsIds as $coordsId) {
            if (!isset($reached[$coordsId])) {
                $reached += array_flip($biomes->extent($coordsId)['coords'] ?? []);
            }
        }

        return array_keys($reached);
    }

    /**
     * The whole stroke or nothing: a failure half way leaves the map as it was.
     *
     * @param list<int> $coordsIds
     * @return array{notes: list<string>, refusals: list<string>, changed: int} what the tool has to say, why cells were refused, each reason once, and how many took it
     */
    public function apply(BrushStroke $stroke, array $coordsIds, int $playerId): array
    {
        if ($coordsIds === []) {
            return ['notes' => [], 'refusals' => [], 'changed' => 0];
        }
        $answer = $this->db->transactional(fn (): array => $stroke->isShade() || in_array($stroke->type, self::AT_ONCE, true)
            ? ['notes' => $this->applyToAll($stroke, $coordsIds), 'refusals' => [], 'changed' => count($coordsIds)]
            : $this->cellByCell($stroke, $coordsIds, $playerId));
        foreach (array_chunk($coordsIds, self::BATCH) as $chunk) {
            BoardChanges::cellId(...$chunk);
        }

        return $answer;
    }

    /**
     * @param non-empty-list<int> $coordsIds
     * @return list<string> notes
     */
    private function applyToAll(BrushStroke $stroke, array $coordsIds): array
    {
        if ($stroke->type === 'eraser') {
            return (new TileEraserService($this->db))->eraseAll($coordsIds);
        }
        if ($stroke->isShade()) {
            $this->darken($coordsIds);
        } elseif ($stroke->type === 'materials') {
            (new MaterialService($this->db))->paint($stroke->src, ...$coordsIds);
        } else {
            $this->layRows($stroke, $coordsIds);
        }

        return [];
    }

    /**
     * Tiles stack (a ladder over a cave floor), but the same tile, mark or
     * trigger twice on a cell replaces itself.
     *
     * @param list<int> $coordsIds
     */
    private function layRows(BrushStroke $stroke, array $coordsIds): void
    {
        if ($stroke->src === '') {
            throw new \InvalidArgumentException('Choisissez d\'abord une image.');
        }
        $table = 'map_' . $stroke->type;
        $row = ['name' => $stroke->src];
        if ($stroke->type === 'triggers') {
            (new TriggerParams($this->db))->check($stroke->src, $stroke->params);
            $row['params'] = $stroke->params;
        }
        $same = implode('', array_map(static fn (string $column): string => " AND {$column} = ?", array_keys($row)));
        $laid = $row + ($stroke->type === 'tiles' ? ['rotation' => $stroke->rotation] : []);
        $columns = 'coords_id, ' . implode(', ', array_keys($laid));
        $marks = '(?' . str_repeat(', ?', count($laid)) . ')';
        foreach (array_chunk($coordsIds, self::BATCH) as $chunk) {
            $this->db->executeStatement("DELETE FROM {$table} WHERE coords_id IN (?){$same}", [$chunk, ...array_values($row)], [ArrayParameterType::INTEGER]);
            $this->db->executeStatement(
                "INSERT INTO {$table} ({$columns}) VALUES " . implode(', ', array_fill(0, count($chunk), $marks)),
                array_merge(...array_map(static fn (int $coordsId): array => [$coordsId, ...array_values($laid)], $chunk))
            );
        }
    }

    /**
     * @param list<int> $coordsIds
     * @return array{notes: list<string>, refusals: list<string>, changed: int}
     */
    private function cellByCell(BrushStroke $stroke, array $coordsIds, int $playerId): array
    {
        $notes = [];
        $refused = [];
        $changed = 0;
        $this->biomePainted = [];
        foreach ($coordsIds as $coordsId) {
            try {
                array_push($notes, ...$this->applyTo($stroke, $coordsId, $playerId));
                $changed++;
            } catch (\InvalidArgumentException $refusal) {
                $refused[$refusal->getMessage()] = ($refused[$refusal->getMessage()] ?? 0) + 1;
            }
        }

        return [
            'notes' => $notes,
            'refusals' => array_map(
                static fn (string $reason, int $cells): string => $cells > 1 ? $reason . ' (' . $cells . ' cases)' : $reason,
                array_map('strval', array_keys($refused)),
                $refused
            ),
            'changed' => $changed,
        ];
    }

    /**
     * @return list<string> notes
     * @throws \InvalidArgumentException when the cell cannot take the tool
     */
    private function applyTo(BrushStroke $stroke, int $coordsId, int $playerId): array
    {
        return match (true) {
            $stroke->type === 'biome_brush' => $this->paintBiome($coordsId),
            $stroke->type === 'harvest_mode' => $this->cycleResource($coordsId),
            $stroke->type === 'buildings' => $this->placeBuilding($stroke, $coordsId),
            $stroke->type === 'resources' => $this->placeResource($stroke, $coordsId),
            $stroke->type === 'plants' => $this->plant($stroke, $coordsId),
            $stroke->type === 'routes' => $this->layRoad($stroke, $coordsId, $playerId),
            $stroke->type === 'elements' => $this->putElement($stroke, $coordsId),
            $stroke->type === 'foregrounds' => $this->putScenery($stroke, $coordsId),
            default => throw new \InvalidArgumentException('Cet outil ne se pose pas sur une case.'),
        };
    }

    /** @return list<string> */
    private function paintBiome(int $coordsId): array
    {
        if (isset($this->biomePainted[$coordsId])) {
            return [];
        }
        $painted = (new BiomeBrushService($this->db))->paintBiome($coordsId);
        $this->biomePainted += array_fill_keys($painted['coords'], true);
        if ($painted['biome'] === null) {
            throw new \InvalidArgumentException('Aucun biome sur cette case.');
        }
        $notes = [$painted['biome'] . ' : ' . self::count(count($painted['coords']), 'case peinte', 'cases peintes') . '.'];
        if ($painted['generated'] > 0) {
            $notes[] = self::count($painted['generated'], 'transition générée', 'transitions générées') . ' vers les sols voisins.';
        }
        foreach ($painted['missing'] as $corners) {
            $notes[] = 'Transition manquante : ' . $corners . '.';
        }
        foreach ($painted['errors'] as $error) {
            $notes[] = 'Génération impossible : ' . $error . '.';
        }
        if ($painted['unreadable'] !== []) {
            $notes[] = 'Bord non raccordé avec : ' . implode(', ', $painted['unreadable']) . '. À classer dans Transitions de terrain.';
        }

        return $notes;
    }

    /** @return list<string> */
    private function cycleResource(int $coordsId): array
    {
        $exhausted = (new ResourceObjectService($this->db))->cycleState($coordsId);
        if ($exhausted === null) {
            throw new \InvalidArgumentException('Aucune ressource sur cette case.');
        }

        return [$exhausted ? 'Ressource épuisée.' : 'La ressource a repoussé.'];
    }

    /**
     * An entity with its type's life. Placed over scenery on purpose: hiding
     * something behind a statue is a mapper's gesture, not a player's.
     *
     * @return list<string>
     */
    private function placeBuilding(BrushStroke $stroke, int $coordsId): array
    {
        // "type@file": a brush carrying one of the type's stock images
        [$type, $file] = array_pad(explode('@', $stroke->src, 2), 2, null);
        $buildings = new BuildingService();
        $id = $buildings->place(
            (string) $type,
            $this->cell($coordsId),
            overScenery: true,
            image: $file === null ? null : 'img/avatars/' . $type . '/' . basename($file)
        );
        if ((int) $stroke->params !== 0) {
            $buildings->setGod($id, (int) $stroke->params);
        }

        return [];
    }

    /** @return list<string> */
    private function placeResource(BrushStroke $stroke, int $coordsId): array
    {
        if (!ResourcePaletteService::isAuthorable($stroke->src, (string) $this->cell($coordsId)->plan)) {
            throw new \InvalidArgumentException('« ' . $stroke->src . ' » est un obstacle : posez-le depuis les bâtiments.');
        }

        $this->checkAlone('resource', $stroke->src, $coordsId);
        // -2, from the palette's checkbox: exhausted, it grows back in its time
        (new ResourceObjectService($this->db))->placeAt($stroke->src, $coordsId, (int) $stroke->params === -2);

        return [];
    }

    /** @return list<string> */
    private function plant(BrushStroke $stroke, int $coordsId): array
    {
        if ($this->db->fetchOne("SELECT 1 FROM races WHERE name = ? AND type_kind = 'plant'", [$stroke->src]) === false) {
            throw new \InvalidArgumentException('« ' . $stroke->src . ' » n\'est pas une plante.');
        }
        $this->checkAlone('plant', $stroke->src, $coordsId);
        PlantsService::plantAt($stroke->src, $coordsId);

        return [];
    }

    /**
     * One of a kind per cell: two of them look like one, and the second stays unseen.
     *
     * @throws \InvalidArgumentException when the type already stands here
     */
    private function checkAlone(string $kind, string $type, int $coordsId): void
    {
        if ($this->db->fetchOne('SELECT 1 FROM players WHERE coords_id = ? AND player_type = ? AND race = ?', [$coordsId, $kind, $type]) !== false) {
            throw new \InvalidArgumentException('Il y en a déjà une sur cette case.');
        }
    }

    /** @return list<string> */
    private function layRoad(BrushStroke $stroke, int $coordsId, int $playerId): array
    {
        $laid = (new GroundLayerService())->lay('routes', $stroke->src, $this->cell($coordsId), $playerId);
        if (!$laid['ok']) {
            throw new \InvalidArgumentException((string) $laid['message']);
        }

        return [];
    }

    /** @return list<string> */
    private function putElement(BrushStroke $stroke, int $coordsId): array
    {
        if (!Element::put($stroke->src, $coordsId, Element::DURATION_INFINITE, $stroke->rotation)) {
            throw new \InvalidArgumentException('Un autre élément occupe la case, ou elle n\'a pas de sol.');
        }

        return [];
    }

    /**
     * One level darker, up to the plan's darkest; the cells of a stroke share their plan.
     *
     * @param list<int> $coordsIds
     */
    private function darken(array $coordsIds): void
    {
        $darkest = (new CellShadeService())->forPlan((string) $this->cell($coordsIds[0])->plan)['max'];
        foreach (array_chunk($coordsIds, self::BATCH) as $chunk) {
            $this->db->executeStatement('UPDATE coords SET shade = LEAST(shade + 1, ?) WHERE id IN (?)', [$darkest, $chunk], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
        }
    }

    /**
     * A picked piece places its whole figure, that piece on the cell; a
     * figure of unknown cut-out goes piece by piece.
     *
     * @return list<string>
     */
    private function putScenery(BrushStroke $stroke, int $coordsId): array
    {
        if ($stroke->src === '') {
            throw new \InvalidArgumentException('Choisissez d\'abord une image.');
        }
        $cell = $this->cell($coordsId);
        if ((new SceneryObjectService())->placeObject($stroke->src, (int) $cell->x, (int) $cell->y, (int) $cell->z, (string) $cell->plan) === 0) {
            $this->db->insert('map_foregrounds', ['name' => $stroke->src, 'coords_id' => $coordsId]);
        }

        return [];
    }

    private static function count(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n > 1 ? $many : $one);
    }

    private function cell(int $coordsId): object
    {
        return (object) $this->db->fetchAssociative('SELECT x, y, z, plan FROM coords WHERE id = ?', [$coordsId]);
    }
}
