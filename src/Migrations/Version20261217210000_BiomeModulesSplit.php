<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The biomes module splits: its display, its entries and exits and its
 * growth each get a switch. They start as the biomes module stands on this
 * server, so nothing changes; the other new modules have no row: off.
 */
final class Version20261217210000_BiomeModulesSplit extends AbstractMigration
{
    private const PARTS = ['biomes_display', 'biomes_crossing', 'biomes_growth'];

    public function getDescription(): string
    {
        return 'modules : affichage, entrée et sortie, pousse des biomes';
    }

    public function up(Schema $schema): void
    {
        foreach (self::PARTS as $part) {
            $this->addSql(
                "INSERT IGNORE INTO modules (name, enabled, players) SELECT ?, enabled, '[]' FROM modules WHERE name = 'biomes'",
                [$part]
            );
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::PARTS as $part) {
            $this->addSql('DELETE FROM modules WHERE name = ?', [$part]);
        }
    }
}
