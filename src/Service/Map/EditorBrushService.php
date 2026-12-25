<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Service\BuildingService;
use App\Service\CellShadeService;
use App\Service\PlantsService;
use App\Service\ResourcePaletteService;
use Classes\Element;
use Doctrine\DBAL\Connection;

/**
 * The map editor's tools on cells. A cell that cannot take the tool says
 * why and the others still get it.
 */
final class EditorBrushService
{
    /** Layers laid as plain rows of their `map_*` table */
    private const ROWS = ['tiles', 'marks', 'triggers', 'foregrounds'];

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
     * @param list<int> $coordsIds
     * @return array{notes: list<string>, refusals: list<string>, changed: int} what the tool has to say, why cells were refused, each reason once, and how many took it
     */
    public function apply(BrushStroke $stroke, array $coordsIds, int $playerId): array
    {
        $notes = [];
        $refused = [];
        $changed = 0;
        $this->biomePainted = [];
        foreach ($coordsIds as $coordsId) {
            try {
                array_push($notes, ...$this->applyTo($stroke, $coordsId, $playerId));
                BoardChanges::cellId($coordsId);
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
            $stroke->type === 'eraser' => $this->erase($coordsId),
            $stroke->type === 'biome_brush' => $this->paintBiome($coordsId),
            $stroke->type === 'harvest_mode' => $this->cycleResource($coordsId),
            $stroke->type === 'buildings' => $this->placeBuilding($stroke, $coordsId),
            $stroke->type === 'resources' => $this->placeResource($stroke, $coordsId),
            $stroke->type === 'plants' => $this->plant($stroke, $coordsId),
            $stroke->type === 'routes' => $this->layRoad($stroke, $coordsId, $playerId),
            $stroke->type === 'elements' => $this->putElement($stroke, $coordsId),
            $stroke->type === 'materials' => $this->paintMaterial($stroke, $coordsId),
            $stroke->isShade() => $this->darken($coordsId),
            in_array($stroke->type, self::ROWS, true) => $this->layRow($stroke, $coordsId),
            default => throw new \InvalidArgumentException('Cet outil ne se pose pas sur une case.'),
        };
    }

    /** @return list<string> what was left on purpose: a protected building does not refuse the rest */
    private function erase(int $coordsId): array
    {
        return (new TileEraserService($this->db))->eraseAll($coordsId);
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

        // -2, from the palette's checkbox: exhausted, it grows back in its time
        (new ResourceObjectService($this->db))->placeAt($stroke->src, $coordsId, (int) $stroke->params === -2);

        return [];
    }

    /** @return list<string> */
    private function plant(BrushStroke $stroke, int $coordsId): array
    {
        PlantsService::plantAt($stroke->src, $coordsId);

        return [];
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

    /** @return list<string> */
    private function paintMaterial(BrushStroke $stroke, int $coordsId): array
    {
        (new MaterialService($this->db))->paint($stroke->src, $coordsId);

        return [];
    }

    /**
     * One level darker, up to the plan's darkest.
     *
     * @return list<string>
     */
    private function darken(int $coordsId): array
    {
        $darkest = (new CellShadeService())->forPlan((string) $this->cell($coordsId)->plan)['max'];
        $this->db->executeStatement('UPDATE coords SET shade = LEAST(shade + 1, ?) WHERE id = ?', [$darkest, $coordsId]);

        return [];
    }

    /**
     * A picked piece of scenery places its whole figure, that piece on the
     * cell; a figure of unknown cut-out goes piece by piece. Tiles stack (a
     * ladder over a cave floor), but the same tile, mark or trigger twice on a
     * cell replaces itself.
     *
     * @return list<string>
     */
    private function layRow(BrushStroke $stroke, int $coordsId): array
    {
        if ($stroke->type === 'foregrounds') {
            $cell = $this->cell($coordsId);
            if ((new SceneryObjectService())->placeObject($stroke->src, (int) $cell->x, (int) $cell->y, (int) $cell->z, (string) $cell->plan) > 0) {
                return [];
            }
        }
        $table = 'map_' . $stroke->type;
        $same = ['name' => $stroke->src, 'coords_id' => $coordsId];
        if ($stroke->type === 'triggers') {
            (new TriggerParams($this->db))->check($stroke->src, $stroke->params);
            $same['params'] = $stroke->params;
        }
        if ($stroke->type !== 'foregrounds') {
            $this->db->delete($table, $same);
        }
        $this->db->insert($table, $same + ($stroke->type === 'tiles' ? ['rotation' => $stroke->rotation] : []));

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
