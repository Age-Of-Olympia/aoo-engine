<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * How far what stands on an element sinks into it: all the way by default,
 * as until now, and not at all in blood or footprints, marks on the ground.
 */
final class Version20261229100000_ElementSinking extends AbstractMigration
{
    private const MARKS_ON_THE_GROUND = [
        'sang', 'trace_pas', 'trace_pas_n', 'trace_pas_ne', 'trace_pas_e', 'trace_pas_se',
        'trace_pas_s', 'trace_pas_so', 'trace_pas_o', 'trace_pas_no',
    ];

    public function getDescription(): string
    {
        return 'element_types.sinks : de combien on s\'enfonce dans un élément, pas du tout dans le sang ni les traces de pas';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE element_types ADD COLUMN IF NOT EXISTS sinks TINYINT UNSIGNED NOT NULL DEFAULT 100
            COMMENT 'Enfoncement en % : 100, le bas de ce qui s''y tient disparaît ; 0, rien ne s''efface'");
        foreach (self::MARKS_ON_THE_GROUND as $name) {
            $this->addSql('INSERT INTO element_types (name, effect_name, sinks)
                SELECT ?, (SELECT name FROM effects WHERE name = ?), 0
                ON DUPLICATE KEY UPDATE sinks = VALUES(sinks)', [$name, $name]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE element_types DROP COLUMN IF EXISTS sinks');
    }
}
