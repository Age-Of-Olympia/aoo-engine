<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Digging limits: the cells players dug (dug_cells), the most dug cells
 * around a cell for each material (in a square of dig_square cells a side,
 * raised by dig_wall_bonus for each built wall in it), the most dug share of a biome on a level
 * for each biome type (NULL: no limit). A dug cell goes with its coords.
 * The dig_limits module has no row: off.
 */
final class Version20261218200000_DigLimits extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'limites de creusage : cases creusées par les joueurs, limite locale par matière (carré, bonus par mur), part maximum par type de biome';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('
            CREATE TABLE IF NOT EXISTS dug_cells (
                coords_id INT NOT NULL PRIMARY KEY,
                player_id INT NULL,
                dug_at DATETIME NOT NULL,
                CONSTRAINT fk_dug_cells_coords FOREIGN KEY (coords_id) REFERENCES coords (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
        $this->addSql('ALTER TABLE materials
            ADD COLUMN IF NOT EXISTS dig_local_max TINYINT UNSIGNED NULL,
            ADD COLUMN IF NOT EXISTS dig_square TINYINT UNSIGNED NOT NULL DEFAULT 5,
            ADD COLUMN IF NOT EXISTS dig_wall_bonus TINYINT UNSIGNED NOT NULL DEFAULT 2,
            ADD COLUMN IF NOT EXISTS dig_limit_refusal VARCHAR(255) NULL');
        $this->addSql('ALTER TABLE biome_types ADD COLUMN IF NOT EXISTS dig_share_max TINYINT UNSIGNED NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM modules WHERE name = 'dig_limits'");
        $this->addSql('ALTER TABLE biome_types DROP COLUMN IF EXISTS dig_share_max');
        $this->addSql('ALTER TABLE materials DROP COLUMN IF EXISTS dig_local_max, DROP COLUMN IF EXISTS dig_square,
            DROP COLUMN IF EXISTS dig_wall_bonus, DROP COLUMN IF EXISTS dig_limit_refusal');
        $this->addSql('DROP TABLE IF EXISTS dug_cells');
    }
}
