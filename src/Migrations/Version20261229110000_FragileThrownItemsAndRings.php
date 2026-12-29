<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Thrown items and rings are lost for good; in return the weapon recipes make six times more. */
final class Version20261229110000_FragileThrownItemsAndRings extends AbstractMigration
{
    private const LOT_FACTOR = 6;

    /** Weapon => units its recipe made so far. A lot already changed by hand is left alone. */
    private const FORMER_LOTS = [
        'lance' => 5,
        'hache_jet' => 5,
        'javelot_lourd' => 3,
        'lance_barbelee' => 3,
        'pilum' => 3,
        'trident' => 1,
    ];

    public function getDescription(): string
    {
        return 'Rend fragiles les armes de jet et les anneaux, et multiplie par 6 les lots des armes de jet fabriquées';
    }

    public function up(Schema $schema): void
    {
        $this->setFragile(1);
        foreach (self::FORMER_LOTS as $weapon => $lot) {
            $this->changeLot($weapon, $lot, $lot * self::LOT_FACTOR);
        }
    }

    public function down(Schema $schema): void
    {
        $this->setFragile(0);
        foreach (self::FORMER_LOTS as $weapon => $lot) {
            $this->changeLot($weapon, $lot * self::LOT_FACTOR, $lot);
        }
    }

    private function setFragile(int $fragile): void
    {
        $this->addSql("UPDATE items SET fragile = ? WHERE subtype = 'jet' OR emplacement = 'doigt'", [$fragile]);
    }

    private function changeLot(string $weapon, int $from, int $to): void
    {
        $this->addSql(
            'UPDATE craft_recipes_results r JOIN items i ON i.id = r.item_id
                SET r.count = ? WHERE i.name = ? AND r.count = ?',
            [$to, $weapon, $from]
        );
    }
}
