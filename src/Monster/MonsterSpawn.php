<?php

namespace App\Monster;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeGrowthService;
use Doctrine\DBAL\Connection;

/** The monsters that appear in the biomes at night (biome_populations), away from the players. */
final class MonsterSpawn
{
    private Connection $db;
    private BiomeGrowthService $growth;

    public function __construct(?Connection $db = null, ?callable $roll = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->growth = new BiomeGrowthService($this->db, $roll);
    }

    /** @return list<int> the monsters born tonight */
    public function spawnNight(): array
    {
        if (!Modules::used(Module::Monsters)) {
            return [];
        }
        $born = [];
        $life = new MonsterLife($this->db);
        $watched = [];
        $packs = $this->db->fetchAllKeyValue('SELECT r.name, t.pack_size FROM monster_types t JOIN races r ON r.id = t.race_id');
        foreach ($this->growth->populationsOf(monsters: true) as $population) {
            $plan = (string) $population['plan'];
            if (!Modules::on(Module::Monsters, null, $plan)) {
                continue;
            }
            $watched[$plan] ??= $this->watchedCells($plan);
            foreach ($this->growth->drawCells($population, $watched[$plan], (int) $packs[$population['race']]) as $coordsId) {
                $born[] = $life->appear((string) $population['race'], $coordsId, (int) $population['biome_id']);
            }
        }

        return $born;
    }

    /** @return list<int> coords ids too close to a player */
    private function watchedCells(string $plan): array
    {
        $hidden = (new MonsterRules())->get(MonsterRules::HIDDEN_FROM);

        return array_map('intval', $this->db->fetchFirstColumn(
            "SELECT DISTINCT near.id FROM coords c
             JOIN players p ON p.coords_id = c.id AND p.player_type = 'real'
             JOIN coords near ON near.plan = c.plan AND near.z = c.z
                AND near.x BETWEEN c.x - ? AND c.x + ? AND near.y BETWEEN c.y - ? AND c.y + ?
             WHERE c.plan = ?",
            [$hidden, $hidden, $hidden, $hidden, $plan]
        ));
    }
}
