<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The actions a biome type allows: JSON {"actions": [names], "types": [type
 * keys]}, NULL for every action. A global precondition applies it to every
 * action. Free moves on a type: NULL, the biome below decides.
 */
final class Version20261219140000_BiomeAllowedActions extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'types de biome : actions permises (appliquées par une précondition globale) et déplacements gratuits';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE biome_types ADD COLUMN IF NOT EXISTS allowed_actions LONGTEXT NULL,
            ADD COLUMN IF NOT EXISTS free_moves TINYINT(1) NULL');
        $this->addSql("INSERT INTO action_type_preconditions (type_key, condition_type, parameters, order_index, blocking)
            SELECT '', 'Biome', NULL, 1, 1 FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM action_type_preconditions WHERE type_key = '' AND condition_type = 'Biome')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM action_type_preconditions WHERE type_key = '' AND condition_type = 'Biome'");
        $this->addSql('ALTER TABLE biome_types DROP COLUMN IF EXISTS allowed_actions, DROP COLUMN IF EXISTS free_moves');
    }
}
