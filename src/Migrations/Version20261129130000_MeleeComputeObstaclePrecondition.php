<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Add line-of-fire penalties to melee rolls and enable them for saut_attaque. */
final class Version20261129130000_MeleeComputeObstaclePrecondition extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les jets de mêlée prennent en compte les obstacles; saut_attaque passe-muraille par défaut';
    }

    public function up(Schema $schema): void
    {
        foreach (['MeleeCompute', 'MeleePureCompute'] as $parentType) {
            $this->addSql(
                "INSERT INTO action_condition_preconditions (parent_condition_type, precondition_type, parameters, order_index, blocking)
                 SELECT ?, 'Obstacle', NULL, 2, 1
                  WHERE NOT EXISTS (
                      SELECT 1 FROM action_condition_preconditions
                       WHERE parent_condition_type = ? AND precondition_type = 'Obstacle'
                  )",
                [$parentType, $parentType]
            );
        }

        $this->addSql(
            "UPDATE action_conditions c
               JOIN actions a ON a.id = c.action_id
                SET c.pass_wall = 1
              WHERE a.name = 'saut_attaque' AND c.conditionType = 'MeleeCompute'"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "UPDATE action_conditions c
               JOIN actions a ON a.id = c.action_id
                SET c.pass_wall = 0
              WHERE a.name = 'saut_attaque' AND c.conditionType = 'MeleeCompute'"
        );
        $this->addSql(
            "DELETE FROM action_condition_preconditions
              WHERE parent_condition_type IN ('MeleeCompute', 'MeleePureCompute')
                AND precondition_type = 'Obstacle'"
        );
    }
}
