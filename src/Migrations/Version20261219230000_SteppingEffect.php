<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An entity type may give a status to whoever steps onto one of its
 * exemplars (`step_effect`, for `step_effect_duration` turns at
 * `step_effect_value`), as an element does. The bramble is the first: a
 * walkable plant, copied from the adonis, that yields nothing and gives the
 * « ronce » status. Its image comes with the data repository.
 *
 * Every `ronce` element on the maps becomes a bramble plant on its cell, as
 * EntityPlacementService poses one: an id after the last plant's, its
 * display id after theirs, and its cell. A cell that already has a plant
 * keeps its element: never two plants on one cell.
 */
final class Version20261219230000_SteppingEffect extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'statut au passage sur un type d\'entité, et la plante « ronce »';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE races ADD COLUMN IF NOT EXISTS step_effect VARCHAR(64) NULL');
        $this->addSql('ALTER TABLE races ADD COLUMN IF NOT EXISTS step_effect_duration INT NOT NULL DEFAULT 1');
        $this->addSql('ALTER TABLE races ADD COLUMN IF NOT EXISTS step_effect_value INT NOT NULL DEFAULT 1');

        $this->addSql("CREATE TEMPORARY TABLE bramble_race AS SELECT * FROM races WHERE name = 'adonis' LIMIT 1");
        $this->addSql('ALTER TABLE bramble_race MODIFY id INT NULL');
        $this->addSql("UPDATE bramble_race SET id = NULL, code = 'RONCE', name = 'ronce', label = 'Ronces', bgColor = '#4f6b3a',
            description = 'Un fourré de ronces : on le traverse, mais on en ressort écorché.', harvest_item = NULL,
            step_effect = 'ronce', step_effect_duration = 1, step_effect_value = 1");
        $this->addSql("INSERT INTO races SELECT * FROM bramble_race WHERE NOT EXISTS (SELECT 1 FROM races WHERE name = 'ronce')");
        $this->addSql('DROP TEMPORARY TABLE bramble_race');

        $this->addSql("CREATE TEMPORARY TABLE bramble_cells AS
            SELECT coords_id, ROW_NUMBER() OVER (ORDER BY coords_id) - 1 AS n
              FROM (SELECT DISTINCT e.coords_id FROM map_elements e
                     WHERE e.name = 'ronce'
                       AND NOT EXISTS (SELECT 1 FROM players p WHERE p.coords_id = e.coords_id AND p.player_type = 'plant')) cells");
        $this->addSql('SET @bramble_id = (SELECT COALESCE(MAX(id) + 1, 60000000) FROM players WHERE id BETWEEN 60000000 AND 69999999)');
        $this->addSql("SET @bramble_display = (SELECT COALESCE(MAX(display_id), 0) + 1 FROM players WHERE player_type = 'plant')");
        $this->addSql("INSERT INTO players (id, player_type, display_id, name, race, avatar, portrait, coords_id, slot, registerTime, text)
            SELECT @bramble_id + b.n, 'plant', @bramble_display + b.n, 'Ronces', 'ronce', 'img/plants/ronce.png', 'img/plants/ronce.png',
                   b.coords_id, 'installed', UNIX_TIMESTAMP(), ''
              FROM bramble_cells b");
        $this->addSql("INSERT INTO entity_cells (player_id, coords_id, plan, z, x, y, piece, role)
            SELECT @bramble_id + b.n, c.id, c.plan, c.z, c.x, c.y, 0, 'part'
              FROM bramble_cells b JOIN coords c ON c.id = b.coords_id");
        $this->addSql("DELETE e FROM map_elements e JOIN bramble_cells b ON b.coords_id = e.coords_id WHERE e.name = 'ronce'");
        $this->addSql('DROP TEMPORARY TABLE bramble_cells');
    }

    public function down(Schema $schema): void
    {
        // The plants go back to elements on their cells
        $this->addSql("INSERT INTO map_elements (name, coords_id) SELECT 'ronce', coords_id FROM players WHERE race = 'ronce' AND player_type = 'plant'");
        $this->addSql("DELETE FROM players WHERE race = 'ronce' AND player_type = 'plant'");
        $this->addSql("DELETE FROM races WHERE name = 'ronce'");
        $this->addSql('ALTER TABLE races DROP COLUMN IF EXISTS step_effect_value');
        $this->addSql('ALTER TABLE races DROP COLUMN IF EXISTS step_effect_duration');
        $this->addSql('ALTER TABLE races DROP COLUMN IF EXISTS step_effect');
    }
}
