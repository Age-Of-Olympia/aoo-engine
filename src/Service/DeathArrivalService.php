<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/**
 * Where the dead land on the death plan, as game data (admin_settings): a
 * level, a point, and a band of distance around it. The dead land anywhere
 * in that band, on a cell clear of every element and of them all around:
 * no one lands in lava nor right against it. With no band set, the death
 * keeps its built-in arrival.
 */
final class DeathArrivalService
{
    public const LEVEL = 'death_arrival_z';
    public const CENTER_X = 'death_arrival_x';
    public const CENTER_Y = 'death_arrival_y';
    public const MIN = 'death_arrival_min';
    public const MAX = 'death_arrival_max';

    public function __construct(
        private ?Connection $db = null,
        private AdminSettingsService $settings = new AdminSettingsService(),
    ) {
    }

    /** @return object{x: int, y: int, z: int, plan: string}|null null: no band set */
    public function arrival(): ?object
    {
        $max = (int) $this->settings->get(self::MAX, '0');
        if ($max <= 0) {
            return null;
        }
        $min = max(0, (int) $this->settings->get(self::MIN, '0'));
        [$cx, $cy, $z] = [(int) $this->settings->get(self::CENTER_X, '0'), (int) $this->settings->get(self::CENTER_Y, '0'), (int) $this->settings->get(self::LEVEL, '0')];
        $plan = plans()->deathPlan();

        $burning = [];
        foreach ($this->db()->fetchAllNumeric(
            'SELECT c.x, c.y FROM map_elements e INNER JOIN coords c ON c.id = e.coords_id WHERE c.plan = ? AND c.z = ?',
            [$plan, $z]
        ) as [$ex, $ey]) {
            for ($dx = -1; $dx <= 1; $dx++) {
                for ($dy = -1; $dy <= 1; $dy++) {
                    $burning[($ex + $dx) . ',' . ($ey + $dy)] = true;
                }
            }
        }
        $clear = [];
        for ($x = $cx - $max; $x <= $cx + $max; $x++) {
            for ($y = $cy - $max; $y <= $cy + $max; $y++) {
                if (max(abs($x - $cx), abs($y - $cy)) >= $min && !isset($burning["$x,$y"])) {
                    $clear[] = [$x, $y];
                }
            }
        }
        // ponytail: a band drawn wall to wall with elements leaves nothing clear; land on its edge then
        [$x, $y] = $clear === [] ? [$cx + $max, $cy] : $clear[array_rand($clear)];

        return (object) ['x' => $x, 'y' => $y, 'z' => $z, 'plan' => $plan];
    }

    /** @param array<string, string|int> $values by key */
    public function save(array $values): void
    {
        foreach ([self::LEVEL, self::CENTER_X, self::CENTER_Y, self::MIN, self::MAX] as $key) {
            if (array_key_exists($key, $values)) {
                $this->settings->set($key, (string) (int) $values[$key]);
            }
        }
    }

    private function db(): Connection
    {
        return $this->db ??= EntityManagerFactory::getEntityManager()->getConnection();
    }
}
