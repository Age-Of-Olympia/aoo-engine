<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An action type owns outcomes, like an action does, so "who receives it" is
 * said in one place: action_outcomes.apply_to.
 *
 * - action_outcomes belongs to an action OR to a type (type_key);
 * - runs_on (success / failure / always) replaces the on_success boolean;
 * - action_type_instructions rows become outcome_instructions. An ApplyStatus
 *   used to reach the actor and the target: it takes one outcome for each, the
 *   actor's first.
 *
 * on_success and action_type_instructions are no longer read. They stay until
 * the code that reads them has left every server.
 */
final class Version20261215130000_ATypeOwnsItsOutcomes extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'action_outcomes: owned by an action or a type, runs_on success/failure/always; type instructions move in';
    }

    public function up(Schema $schema): void
    {
        $isNew = !$schema->getTable('action_outcomes')->hasColumn('runs_on');

        $this->addSql(
            "ALTER TABLE action_outcomes
                MODIFY action_id INT DEFAULT NULL,
                ADD COLUMN IF NOT EXISTS type_key VARCHAR(100) DEFAULT NULL,
                ADD COLUMN IF NOT EXISTS runs_on VARCHAR(10) NOT NULL DEFAULT 'success',
                ADD INDEX IF NOT EXISTS idx_action_outcomes_type_key (type_key),
                ADD CONSTRAINT IF NOT EXISTS chk_action_outcomes_one_owner
                    CHECK ((action_id IS NULL) <> (type_key IS NULL))"
        );

        // A replay must not overwrite what the workbench has saved since.
        if (!$isNew) {
            return;
        }

        $this->addSql("UPDATE action_outcomes SET runs_on = 'failure' WHERE on_success = 0");

        // The actor's outcomes first: the lowest id runs first.
        $this->addSql(
            "INSERT INTO action_outcomes (type_key, apply_to, runs_on)
             SELECT DISTINCT type_key, 'self', 'always'
               FROM action_type_instructions
              WHERE instruction_type = 'applystatus'"
        );
        $this->addSql(
            "INSERT INTO action_outcomes (type_key, apply_to, runs_on)
             SELECT DISTINCT type_key, 'target', 'always' FROM action_type_instructions"
        );
        // BINARY: the two tables may not share a collation on every server.
        $this->addSql(
            "INSERT INTO outcome_instructions (type, parameters, orderIndex, outcome_id)
             SELECT i.instruction_type, i.parameters, i.order_index, o.id
               FROM action_type_instructions i
               JOIN action_outcomes o ON BINARY o.type_key = BINARY i.type_key
              WHERE o.apply_to = 'target' OR i.instruction_type = 'applystatus'"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'DELETE i FROM outcome_instructions i JOIN action_outcomes o ON o.id = i.outcome_id WHERE o.type_key IS NOT NULL'
        );
        $this->addSql('DELETE FROM action_outcomes WHERE type_key IS NOT NULL');
        $this->addSql("UPDATE action_outcomes SET on_success = (runs_on <> 'failure')");
        $this->addSql(
            'ALTER TABLE action_outcomes
                DROP CONSTRAINT IF EXISTS chk_action_outcomes_one_owner,
                DROP INDEX IF EXISTS idx_action_outcomes_type_key,
                DROP COLUMN IF EXISTS type_key,
                DROP COLUMN IF EXISTS runs_on,
                MODIFY action_id INT NOT NULL'
        );
    }
}
