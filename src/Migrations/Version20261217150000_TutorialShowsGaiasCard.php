<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Leaves the player the time to read Gaïa's card: the step that asked to
 * click elsewhere at once now shows the card, with a "Suivant" button.
 *
 * Also drops the pauses that let a reloaded page settle: the tutorial no
 * longer reloads between steps.
 */
final class Version20261217150000_TutorialShowsGaiasCard extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE tutorial_steps SET step_type = 'info', title = ?, text = ?
              WHERE version = '1.0.0' AND step_id = 'close_card'",
            [
                'La fiche de Gaïa',
                'Voici la <strong>fiche</strong> de Gaïa. Quand vous cliquez sur une case du damier, vous voyez ici ce qu\'elle contient.',
            ]
        );
        $this->addSql(
            "UPDATE tutorial_steps SET text = ? WHERE version = '1.0.0' AND step_id = 'attack_result'",
            [
                "Le <strong>résultat</strong> de votre attaque s'affiche dans la fiche de l'âme. Regardez son portrait : la <strong>partie rouge</strong>, en bas, montre les PV qu'elle a perdus.",
            ]
        );
        $this->addSql(
            "UPDATE tutorial_step_ui u JOIN tutorial_steps s ON s.id = u.step_id
                SET u.target_selector = '#ajax-data .hud-sel', u.interaction_mode = 'blocking'
              WHERE s.version = '1.0.0' AND s.step_id = 'close_card'"
        );
        $this->addSql(
            "UPDATE tutorial_step_validation v JOIN tutorial_steps s ON s.id = v.step_id
                SET v.requires_validation = 0, v.validation_type = NULL, v.element_selector = NULL, v.validation_hint = NULL
              WHERE s.version = '1.0.0' AND s.step_id = 'close_card'"
        );
        $this->addSql(
            "DELETE i FROM tutorial_step_interactions i JOIN tutorial_steps s ON s.id = i.step_id
              WHERE s.version = '1.0.0' AND s.step_id = 'close_card'"
        );
        $this->addSql(
            "UPDATE tutorial_step_ui u JOIN tutorial_steps s ON s.id = u.step_id SET u.show_delay = 0
              WHERE s.version = '1.0.0' AND s.step_id IN (
                'your_character', 'close_card', 'movement_intro', 'show_characteristics', 'deplete_movements',
                'movements_depleted_info', 'actions_intro', 'close_card_for_tree', 'click_yourself_for_gather',
                'action_consumed', 'enemy_spawned')"
        );
    }

    public function down(Schema $schema): void
    {
        // Content: the former step is edited back in the admin if ever wanted
    }
}
