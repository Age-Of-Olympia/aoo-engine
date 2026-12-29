<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The new shots lose damage with the distance, like the ordinary one. */
final class Version20261229100000_NewShotsDistanceDamage extends AbstractMigration
{
    private const SHOTS = "'tir_cloche', 'tir_enflamme', 'tir_engourdissant'";

    public function getDescription(): string
    {
        return 'Applique le malus de dégâts de distance à Tir en cloche, Tir enflammé et Tir engourdissant';
    }

    public function up(Schema $schema): void
    {
        $this->updateParameters("JSON_SET(i.parameters, '$.distance', JSON_COMPACT('true'))");
    }

    public function down(Schema $schema): void
    {
        $this->updateParameters("JSON_REMOVE(i.parameters, '$.distance')");
    }

    private function updateParameters(string $expression): void
    {
        $this->addSql(
            "UPDATE outcome_instructions i
               JOIN action_outcomes o ON o.id = i.outcome_id
               JOIN actions a ON a.id = o.action_id
                SET i.parameters = $expression
              WHERE i.type = 'lifeloss' AND a.name IN (" . self::SHOTS . ')'
        );
    }
}
