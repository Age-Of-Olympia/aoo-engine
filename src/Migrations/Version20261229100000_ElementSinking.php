<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * How far what stands on an element sinks into it: all the way by default,
 * as until now, and not at all in blood, a stain on the ground.
 */
final class Version20261229100000_ElementSinking extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'element_types.sinks : de combien on s\'enfonce dans un élément, pas du tout dans le sang';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE element_types ADD COLUMN IF NOT EXISTS sinks TINYINT UNSIGNED NOT NULL DEFAULT 100
            COMMENT 'Enfoncement en % : 100, le bas de ce qui s''y tient disparaît ; 0, rien ne s''efface'");
        $this->addSql("INSERT INTO element_types (name, effect_name, sinks)
            SELECT 'sang', (SELECT name FROM effects WHERE name = 'sang'), 0
            ON DUPLICATE KEY UPDATE sinks = VALUES(sinks)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE element_types DROP COLUMN IF EXISTS sinks');
    }
}
