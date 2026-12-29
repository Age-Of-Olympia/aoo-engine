<?php

namespace App\Discovery;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeCellService;
use Classes\Player;
use Classes\View;
use Doctrine\DBAL\Connection;

/** The biomes a player has entered, by plan and name. How many there are stays a secret. */
final class PlaceBook implements Chapter
{
    private const SEPARATOR = '/';

    private Connection $db;
    private Discoveries $discoveries;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->discoveries = new Discoveries($this->db);
    }

    /** @param list<string> $names of the biomes just entered, on that cell */
    public function enter(int $characterId, int $coordsId, array $names): void
    {
        if ($characterId < 1 || !Modules::on(Module::Notebook, $characterId)) {
            return;
        }
        $plan = $this->db->fetchOne('SELECT plan FROM coords WHERE id = ?', [$coordsId]);
        foreach ($names as $name) {
            $this->discoveries->record($characterId, Book::Places, $plan . self::SEPARATOR . $name, static fn (array $notes): array => $notes);
        }
    }

    public function pages(Player $player): array
    {
        // Where one stands counts too: who starts in a place, or comes by a teleport, did not walk into it
        $here = $player->getCoords();
        if ($here !== null) {
            $this->enter((int) $player->id, (int) View::get_coords_id($here), (new BiomeCellService())->namesAt((string) $here->plan, (int) $here->x, (int) $here->y, (int) $here->z, (int) $player->id));
        }
        $places = $this->known();
        $pages = [];
        foreach ($this->discoveries->in((int) $player->id, Book::Places) as $subject => $discovery) {
            // One erased or renamed since has nothing left to show
            if (isset($places[$subject])) {
                ['name' => $name, 'plan' => $plan, 'text' => $text, 'color' => $colour] = $places[$subject];
                $pages[] = new Page($name, self::swatch($colour), $text, [$plan . ', le ' . $discovery->day()]);
            }
        }

        return $pages;
    }

    public function size(Player $player): ?int
    {
        return null;
    }

    /** @return array<string, array<string, string>> by subject; under a biome, its levels are places of their own */
    private function known(): array
    {
        $places = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT p.slug, p.name AS plan, b.name, COALESCE(NULLIF(b.enter_message, ''), t.enter_message, '') AS text, t.color
               FROM biomes b JOIN plans p ON p.id = b.plan_id JOIN biome_types t ON t.id = b.biome_type_id
             UNION
             SELECT p.slug, p.name, t.label, COALESCE(t.enter_message, ''), t.color
               FROM biomes b JOIN plans p ON p.id = b.plan_id JOIN biome_levels l ON l.biome_type_id = b.biome_type_id
               JOIN biome_types t ON t.id = l.level_type_id"
        ) as $place) {
            $places[$place['slug'] . self::SEPARATOR . $place['name']] ??= array_map(strval(...), $place);
        }

        return $places;
    }

    /** Its colour on the maps */
    private static function swatch(string $colour): string
    {
        return 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect width="1" height="1" fill="' . $colour . '"/></svg>');
    }
}
