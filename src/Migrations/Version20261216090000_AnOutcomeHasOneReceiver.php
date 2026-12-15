<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An outcome reaches the actor or the target: apply_to = 'both' goes away.
 *
 * - 'both' already reached whoever was aimed at, so it becomes 'target'. The
 *   game now lets a buff or a heal be aimed at its caster by itself;
 * - the buffs and heals that only aimed at others keep doing so, through a
 *   minimum distance of 1;
 * - malus and removemalus lose their own "to" parameter: the outcome decides.
 */
final class Version20261216090000_AnOutcomeHasOneReceiver extends AbstractMigration
{
    /** Buffs and heals that can aim at a character. */
    private const SUPPORT_ON_A_CHARACTER = "a.type IN ('buff', 'heal')
        AND NOT EXISTS (
            SELECT 1 FROM action_conditions t
             WHERE t.action_id = a.id AND t.conditionType = 'TargetType'
               AND JSON_LENGTH(t.parameters, '$.allowed') > 0
               AND NOT JSON_CONTAINS(t.parameters, '\"character\"', '$.allowed')
        )";

    public function getDescription(): string
    {
        return "action_outcomes.apply_to: 'self' or 'target' only; malus instructions follow it";
    }

    public function up(Schema $schema): void
    {
        $disagreeing = $this->connection->fetchFirstColumn(
            "SELECT i.id FROM outcome_instructions i JOIN action_outcomes o ON o.id = i.outcome_id
              WHERE i.type IN ('malus', 'removemalus')
                AND (o.apply_to = 'self') <> (COALESCE(JSON_VALUE(i.parameters, '$.to'), 'target') = 'actor')"
        );
        $this->warnIf($disagreeing !== [], 'Malus instructions whose receiver changes: ' . implode(', ', $disagreeing));

        // Once 'both' is gone, nothing tells the two kinds of buff apart: a replay must not.
        if ((int) $this->connection->fetchOne("SELECT COUNT(*) FROM action_outcomes WHERE apply_to = 'both'") > 0) {
            $this->keepOffTheCaster();
        }

        $this->addSql("UPDATE action_outcomes SET apply_to = 'target' WHERE apply_to = 'both'");
        $this->addSql(
            "UPDATE outcome_instructions SET parameters = JSON_REMOVE(parameters, '$.to')
              WHERE type IN ('malus', 'removemalus') AND JSON_EXISTS(parameters, '$.to')"
        );
    }

    private function keepOffTheCaster(): void
    {
        $othersOnly = $this->connection->fetchFirstColumn(
            'SELECT a.id FROM actions a JOIN action_outcomes o ON o.action_id = a.id AND o.runs_on <> \'failure\'
              WHERE ' . self::SUPPORT_ON_A_CHARACTER . "
              GROUP BY a.id HAVING SUM(o.apply_to <> 'target') = 0"
        );
        if ($othersOnly === []) {
            return;
        }

        $this->addSql(
            "UPDATE action_conditions SET parameters = JSON_SET(parameters, '$.min', 1)
              WHERE conditionType = 'RequiresDistance' AND action_id IN (?)
                AND CAST(COALESCE(JSON_VALUE(parameters, '$.min'), 0) AS INT) < 1",
            [$othersOnly],
            [ArrayParameterType::INTEGER]
        );
        $this->addSql(
            "INSERT INTO action_conditions (conditionType, parameters, action_id, blocking)
             SELECT 'RequiresDistance', '{\"min\":1}', a.id, 1 FROM actions a
              WHERE a.id IN (?)
                AND NOT EXISTS (SELECT 1 FROM action_conditions c WHERE c.action_id = a.id AND c.conditionType = 'RequiresDistance')",
            [$othersOnly],
            [ArrayParameterType::INTEGER]
        );
    }

    public function down(Schema $schema): void
    {
        // Without "to", the malus instructions default to the target, as before.
        $this->addSql(
            "UPDATE action_outcomes o JOIN actions a ON a.id = o.action_id SET o.apply_to = 'both'
              WHERE o.apply_to = 'target' AND o.runs_on <> 'failure' AND " . self::SUPPORT_ON_A_CHARACTER . "
                AND NOT EXISTS (
                    SELECT 1 FROM action_conditions d
                     WHERE d.action_id = a.id AND d.conditionType = 'RequiresDistance'
                       AND CAST(COALESCE(JSON_VALUE(d.parameters, '$.min'), 0) AS INT) > 0
                )"
        );
    }
}
