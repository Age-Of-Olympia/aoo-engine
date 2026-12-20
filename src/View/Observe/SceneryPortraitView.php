<?php

namespace App\View\Observe;

use App\Factory\EntityManagerFactory;
use App\View\SceneryFigure;
use Doctrine\DBAL\Connection;

/**
 * The portrait of a multi-cell scenery object: its whole figure.
 *
 * A nine-piece library was shown by its top-left ninth, because the entity's
 * `portrait` is one image and a figure of that kind has none.
 *
 * It now shows the same picture the board draws, from the same place, so the
 * card and the map can no longer disagree about what an object looks like.
 * Laying the pieces out here is the fallback, for a figure whose picture is
 * not composed yet.
 */
final class SceneryPortraitView
{
    private Connection $conn;

    public function __construct(?Connection $conn = null)
    {
        $this->conn = $conn ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The figure as ONE picture, or null when there is nothing to show — a
     * single cell speaks for itself.
     */
    public function compose(int $entityId): ?string
    {
        $figure = $this->figure($entityId);
        if ($figure === null) {
            return null;
        }
        /* Percentages rather than pixels for the pieces: the figure then fits
         * whatever box the card gives it, and a sixteen-piece fort needs no
         * more room than a two-piece tower */
        $inner = $figure['image'] !== null
            ? '<img src="' . htmlspecialchars('/' . $figure['image'], ENT_QUOTES) . '" style="width:100%;height:100%;" alt="" loading="lazy" />'
            : implode('', array_map(static fn (array $piece): string => '<img src="' . htmlspecialchars($piece['url'], ENT_QUOTES) . '"'
                . ' style="position:absolute;'
                . 'left:' . round($piece['col'] * 100 / $figure['w'], 4) . '%;'
                . 'top:' . round($piece['row'] * 100 / $figure['h'], 4) . '%;'
                . 'width:' . round(100 / $figure['w'], 4) . '%;'
                . 'height:' . round(100 / $figure['h'], 4) . '%;"'
                . ' alt="" loading="lazy" />', $figure['pieces']));

        /* Inline, so it wins over the stylesheet's `height: 100%` — a figure
         * keeps its proportions instead of being stretched to the box. */
        return '<span class="card-portrait card-portrait--figure"'
            . ' style="position:relative;display:block;width:100%;height:auto;'
            . 'aspect-ratio:' . $figure['w'] . ' / ' . $figure['h'] . ';">'
            . $inner . '</span>';
    }

    /**
     * The figure as data: its size in cells and its composed picture, or,
     * for a figure with no composed picture yet, its pieces read off the map
     * and laid out (the last thing here that reads `map_foregrounds`; fewer
     * than two pieces and there is no figure). Null for a single cell.
     *
     * @return ?array{w: int, h: int, image: ?string, pieces: list<array{url: string, col: int, row: int}>}
     */
    public function figure(int $entityId): ?array
    {
        $composed = (new \App\Service\Map\SceneryFiguresInSight($this->conn))->forEntity($entityId);
        if ($composed !== null) {
            return ['w' => (int) $composed['w'], 'h' => (int) $composed['h'], 'image' => (string) $composed['image'], 'pieces' => []];
        }

        $cells = $this->conn->fetchAllAssociative(
            'SELECT f.name, ec.x, ec.y
               FROM entity_cells ec
               JOIN map_foregrounds f ON f.coords_id = ec.coords_id
              WHERE ec.player_id = ?
              ORDER BY ec.piece',
            [$entityId]
        );
        if (count($cells) < 2) {
            return null;
        }
        $grid = SceneryFigure::grid(array_map(
            static fn(array $cell): array => ['url' => '/img/foregrounds/' . $cell['name'] . '.png', 'x' => (int) $cell['x'], 'y' => (int) $cell['y']],
            $cells
        ));

        return [
            'w' => (int) $grid['w'],
            'h' => (int) $grid['h'],
            'image' => null,
            'pieces' => array_map(static fn (array $cell): array => ['url' => (string) $cell['url'], 'col' => (int) $cell['col'], 'row' => (int) $cell['row']], $grid['cells']),
        ];
    }
}
