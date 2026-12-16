<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Step settings no code acted on: the editor refuses their keys now, so the
 * rows that carry them go, or their step could no longer be saved.
 *
 * The columns unlimited_mvt, unlimited_pa and spawn_enemy of
 * tutorial_step_prerequisites stay until the code that selects them has left
 * every server.
 */
final class Version20261216200000_TutorialKnobsThatDroveNothing extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tutoriel : suppression des réglages d\'étape sans effet';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "DELETE FROM tutorial_step_context_changes
              WHERE context_key IN ('unlimited_mvt', 'unlimited_actions', 'set_action_limit')"
        );
        $this->addSql(
            "DELETE FROM tutorial_step_next_preparation
              WHERE preparation_key IN ('restore_actions', 'spawn_enemy', 'spawn_item', 'remove_enemy', 'remove_item')"
        );
    }

    public function down(Schema $schema): void
    {
        // The rows had no effect: nothing to bring back
    }
}
