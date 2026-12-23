<?php

namespace App\Board;

use App\Service\BuildingService;
use App\Service\EffectService;
use App\Service\EntityVisibility;
use App\Service\Map\BiomeCellService;
use App\Service\Map\CompassService;
use App\Service\Map\SceneryFiguresInSight;
use App\Service\MapElementService;
use App\Service\Observe\CellContents;
use App\Service\Observe\EntityButtons;
use App\Entity\Action;
use App\Service\ActionService;
use App\Service\RaceService;
use App\View\Action\ActionIconView;
use App\View\Entity\EntityParts;
use App\View\Entity\EntityProfile;
use App\View\MatriculeView;
use App\View\EquipmentSlotsView;
use App\View\Observe\EntityCardView;
use App\View\Observe\SceneryPortraitView;
use App\View\AnimatedLayersView;
use Classes\Player;
use Classes\Ui;
use Doctrine\DBAL\Connection;

/**
 * What a character learns by looking at a cell, with the rules of the
 * current observation panel (observe.php). Not the cell's own dialogue
 * (map_dialogs): those moved onto what stands there
 * (TileDialogMigrationService), and a building's dialogue opens with its
 * sheet.
 */
final readonly class CellObserver
{
    private const CELL = 'c.x = ? AND c.y = ? AND c.z = ? AND c.plan = ?';

    public function __construct(private Connection $db)
    {
    }

    /** Null when the cell is out of the viewer's sight. $focus: the entity asked for, if it is there. */
    public function observe(Player $viewer, int $x, int $y, int $focus = 0): ?CellObservation
    {
        $here = $viewer->getCoords();
        $z = (int) $here->z;
        $plan = (string) $here->plan;
        if (!(new EntityVisibility($viewer))->seesCell($x, $y, $z, $plan)) {
            return null;
        }
        $cell = [$x, $y, $z, $plan];
        $at = (object) ['x' => $x, 'y' => $y, 'z' => $z, 'plan' => $plan];

        $fire = (new BuildingService())->lineOfFireReport($here, $at);
        $biomes = (new BiomeCellService())->namesAt($plan, $x, $y, $z, (int) $viewer->id);
        $entities = $this->entities($viewer, $cell);
        $ids = array_column($entities, 'id');
        $looked = in_array($focus, $ids, true) ? $focus : ($ids[0] ?? null);

        return new CellObservation(
            $x,
            $y,
            $z,
            $this->elements($cell),
            $entities,
            (bool) $this->db->fetchOne(
                "SELECT 1 FROM map_triggers t JOIN coords c ON c.id = t.coords_id WHERE " . self::CELL . " AND t.name = 'forbidden'",
                $cell
            ),
            $biomes,
            // The way up shows where a biome shows it
            $biomes === [] ? null : (new CompassService())->line($at),
            $fire['tiles'] !== [] ? $fire['blockerName'] : null,
            $looked === null ? null : self::card($viewer, $looked, $x, $y, $plan),
            CellContents::loot($viewer, $x, $y, $z, $plan),
            CellContents::passage($viewer, $x, $y, $z, $plan),
            CellContents::containers($viewer, $x, $y, $z, $plan),
        );
    }

    /**
     * The card of the entity looked at, as the current panel's
     * (EntityCardView): portrait, type, health when the viewer may see it,
     * the viewer's actions on it and the screens it leads to.
     *
     * Everything as data, the client drawing the HUD's card from it: the
     * effects, an altar's god, the figure of a multi-cell decor, the
     * faction crests, the text (rich, or a notice), the state badges, the
     * equipment worn, each action's icon.
     *
     * @return array<string, mixed>
     */
    private static function card(Player $viewer, int $entityId, int $x, int $y, string $plan): array
    {
        $profile = EntityProfile::of($viewer, $entityId);
        $target = $profile->target;
        $missive = EntityButtons::missive($viewer, $target);
        $races = new RaceService();
        $race = $races->getRaceData((string) $target->data->race);

        $at = $target->getCoords();
        $icons = new ActionIconView();
        $actionService = new ActionService();
        // Each action's icon as data; giving turns into receiving when a proposal waits for the viewer
        $actions = array_map(static function (array $button) use ($icons, $actionService): array {
            $action = $actionService->getActionByName($button['name']);
            $button['incoming'] = $button['name'] === 'donner' && $button['label'] === 'Recevoir';
            $button['icon'] = $action instanceof Action && !$button['incoming']
                ? $icons->of($action)
                : ['glyph' => $button['icon'], 'color' => null, 'plate' => null];
            $button['passWall'] = $action instanceof Action && $action->canPassWalls();

            return $button;
        }, EntityButtons::actions($viewer, $target));

        return [
            'id' => $entityId,
            // Where it stands (its anchor cell): what an action names as the target's cell
            'at' => ['x' => (int) $at->x, 'y' => (int) $at->y, 'z' => (int) $at->z],
            'name' => $profile->name(),
            'effects' => EntityParts::effectIcons($profile),
            // An altar shows whose it is
            'god' => $profile->god === null ? null : ['id' => (int) $profile->god->id, 'name' => (string) $profile->god->data->name],
            'portrait' => $profile->portraitUrl(),
            // A multi-cell decor shows whole, not by the corner its portrait names
            'figure' => (new SceneryPortraitView())->figure($entityId),
            'typeLabel' => $profile->typeLabel(),
            'factions' => EntityParts::factionCrests($profile),
            'text' => $profile->text(),
            'status' => EntityParts::status($profile),
            'familyStatus' => EntityCardView::familyStatus($viewer, $target, $plan, $x, $y),
            // What it wears, in the HUD's selection (not in old-school)
            'equipment' => Ui::theme() !== 'oldschool' && $profile->detailed ? EquipmentSlotsView::slots($entityId) : [],
            'race' => (string) $target->data->race,
            'raceColors' => $race !== null && !empty($race->bgColor) ? ['bg' => (string) $race->bgColor, 'fg' => (string) ($race->color ?: '#eee')] : null,
            'woundColor' => $races->getRaceWoundColor((string) $target->data->race),
            'pvPct' => $profile->pvPct,
            'actions' => $actions,
            // Before the actions, as on the current card
            'missive' => $missive,
            'links' => EntityButtons::links($viewer, $target, $profile->details, $profile->closure),
        ];
    }

    /**
     * @param array{int, int, int, string} $cell
     * @return list<array{name: string, label: string, image: string, rotation: int, effectIcon: ?string}>
     */
    private function elements(array $cell): array
    {
        $types = new MapElementService();
        $effects = new EffectService();
        $elements = [];
        foreach ($this->db->fetchAllAssociative('SELECT t.name, t.rotation FROM map_elements t JOIN coords c ON c.id = t.coords_id WHERE ' . self::CELL, $cell) as $row) {
            $name = (string) $row['name'];
            $effect = $types->effectOf($name);
            $elements[] = [
                'name' => $name,
                'label' => $types->labelOf($name),
                'image' => \App\Board\AnimatedImage::still($types->imagePath($name)),
                'rotation' => (int) $row['rotation'],
                'effectIcon' => $effect === null ? null : $effects->getIcon($effect),
            ];
        }

        return $elements;
    }

    /**
     * Who is on the cell, topmost first in the board's paint order: an
     * entity answers from every cell it holds; an invisible character shows
     * to themselves only; on a plan that hides characters, only the viewer
     * and what is not another player show.
     *
     * @param array{int, int, int, string} $cell
     * @return list<array{id: int, name: string, type: string, race: string, image: string, matricule: string}>
     */
    private function entities(Player $viewer, array $cell): array
    {
        $planJson = plans()->read($cell[3]);
        $othersHidden = !$planJson || (isset($planJson->player_visibility) && $planJson->player_visibility === false);
        $cellId = '(SELECT c.id FROM coords c WHERE ' . self::CELL . ')';
        $rows = $this->db->fetchAllAssociative(
            "SELECT p.id, p.name, p.player_type, p.race, p.avatar, p.display_id
               FROM (SELECT id FROM players WHERE coords_id = $cellId UNION SELECT player_id FROM entity_cells WHERE coords_id = $cellId) occ
               JOIN players p ON p.id = occ.id
               LEFT JOIN players_options po ON po.player_id = p.id AND po.name = 'invisibleMode'
              WHERE (p.id = ? OR po.player_id IS NULL)"
                . ($othersHidden ? " AND (p.id = ? OR p.player_type NOT IN ('real', 'tutorial'))" : '')
                . " ORDER BY CASE p.player_type WHEN 'scenery' THEN 0 WHEN 'building' THEN 2 WHEN 'item' THEN 3
                    WHEN 'resource' THEN 3 WHEN 'route' THEN 4 WHEN 'plant' THEN 5 ELSE 1 END, p.id",
            [...$cell, ...$cell, (int) $viewer->id, ...($othersHidden ? [(int) $viewer->id] : [])]
        );

        $figures = new SceneryFiguresInSight($this->db);

        return array_map(static function (array $row) use ($figures): array {
            $type = (string) $row['player_type'];
            // Scenery shows whole, as the board draws it, rather than its first piece
            $image = ($type === 'scenery' ? $figures->forEntity((int) $row['id'])['image'] ?? null : null)
                ?? EntityReader::entityImage($type, (string) $row['race'], (string) $row['name'], (string) $row['avatar']);

            return [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'type' => $type,
                'race' => (string) $row['race'],
                'image' => \App\Board\AnimatedImage::still($image),
                'matricule' => MatriculeView::forIds((int) $row['id'], (int) ($row['display_id'] ?: $row['id'])),
            ];
        }, $rows);
    }
}
