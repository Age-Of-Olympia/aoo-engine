<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What the code stopped reading at least one release ago: corruption and
 * enchantment (4.3.47), items.craftedByN (4.3.50), then on_success and the
 * instructions of the action types, replaced by runs_on and the types' own
 * outcomes (4.3.58).
 */
final class Version20261216210000_DropUnreadColumns extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Suppression des colonnes et tables que le code ne lit plus';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS effect_corruption_materials');
        $this->addSql('DROP TABLE IF EXISTS action_type_instructions');
        $this->addSql('ALTER TABLE effects DROP COLUMN IF EXISTS corruption_break_chance');
        $this->addSql('ALTER TABLE items DROP COLUMN IF EXISTS enchanted, DROP COLUMN IF EXISTS craftedByN');
        $this->addSql('ALTER TABLE action_outcomes DROP COLUMN IF EXISTS on_success');
    }

    /** The structure comes back, not the rows. */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE action_outcomes ADD COLUMN IF NOT EXISTS on_success TINYINT(1) NOT NULL DEFAULT 1');
        $this->addSql(
            'ALTER TABLE items
                ADD COLUMN IF NOT EXISTS enchanted INT(1) NOT NULL DEFAULT 0,
                ADD COLUMN IF NOT EXISTS craftedByN INT NOT NULL DEFAULT 0'
        );
        $this->addSql('ALTER TABLE effects ADD COLUMN IF NOT EXISTS corruption_break_chance INT DEFAULT NULL');
        $this->addSql(
            'CREATE TABLE IF NOT EXISTS action_type_instructions (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                type_key VARCHAR(100) NOT NULL,
                instruction_type VARCHAR(50) NOT NULL,
                parameters LONGTEXT DEFAULT NULL,
                order_index INT NOT NULL DEFAULT 0,
                KEY idx_action_type_instructions_type_key (type_key)
            ) DEFAULT CHARSET=utf8mb4'
        );
        $this->addSql(
            'CREATE TABLE IF NOT EXISTS effect_corruption_materials (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                effect_id INT NOT NULL,
                name VARCHAR(100) NOT NULL,
                position INT NOT NULL DEFAULT 0,
                UNIQUE KEY UNIQ_effect_corruption_materials_effect_name (effect_id, name),
                CONSTRAINT FK_effect_corruption_materials_effect FOREIGN KEY (effect_id) REFERENCES effects (id) ON DELETE CASCADE
            ) DEFAULT CHARSET=utf8mb4'
        );
    }
}
