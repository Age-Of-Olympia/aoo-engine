<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226110000_NewEffects extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Nouveaux effets et sorts de combat, Égide, Déflagration, Salut et Intervention';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE effects ADD COLUMN IF NOT EXISTS absorbs_damage TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql(
            "INSERT INTO effects (name, label, icon, description, absorbs_damage)
             SELECT 'egide', 'Égide', 'gi-delapouite-healing-shield',
                    'Absorbe 1 dégât par point d’intensité après le critique et les réductions, jusqu’à annuler les dégâts du coup.', 1
             WHERE NOT EXISTS (SELECT 1 FROM effects WHERE name = 'egide')"
        );
        $this->addSql('ALTER TABLE effects ADD COLUMN IF NOT EXISTS survives_lethal_hits TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql(
            "INSERT INTO effects (name, label, icon, description, survives_lethal_hits)
             SELECT 'salut', 'Salut', 'ra-angel-wings',
                    'Une attaque, une chute ou une case mortelle vous laisse à 1 PV et consomme 1 point d’intensité. Salut ne protège pas de Brûlure en début de tour.', 1
             WHERE NOT EXISTS (SELECT 1 FROM effects WHERE name = 'salut')"
        );
        $this->addDeflagration();
        $this->addIntervention();
    }

    private function addDeflagration(): void
    {
        $this->addSql(
            "INSERT INTO actions (name, display_name, icon, type, category, level, text)
             SELECT 'deflagration', 'Déflagration', 'gi-lorc-bright-explosion', 'spell', 'spell-off', 3,
                    'Inflige immédiatement la moitié des dégâts de Brûlure du prochain tour, arrondie à l’inférieur, et réduit son intensité d’autant avant absorption. Nécessite Brûlure (2) ou plus.'
             WHERE NOT EXISTS (SELECT 1 FROM actions WHERE name='deflagration')"
        );
        foreach ([
            ['TargetType', ['allowed'=>['character']], 0, 1],
            ['RequiresDistance', ['min'=>2], 1, 1],
            ['RequiresTargetEffect', ['effect'=>'brulure', 'minimum'=>2], 2, 1],
            ['RequiresTraitValue', ['a'=>1, 'pm'=>6], 9, 1],
            ['SpellCompute', ['actorRollType'=>'fm', 'targetRollType'=>'fm'], 10, 0],
        ] as [$type, $params, $order, $blocking]) {
            $this->addSql(
                "INSERT INTO action_conditions (action_id, conditionType, parameters, execution_order, blocking, pass_wall)
                 SELECT a.id, ?, ?, ?, ?, 0 FROM actions a WHERE a.name='deflagration'
                 AND NOT EXISTS (SELECT 1 FROM action_conditions c WHERE c.action_id=a.id AND c.conditionType=?)",
                [$type, json_encode($params, JSON_THROW_ON_ERROR), $order, $blocking, $type]
            );
        }
        $this->addSql(
            "INSERT INTO action_outcomes (action_id, apply_to, name, runs_on)
             SELECT a.id, 'target', 'spell_deflagration', 'success' FROM actions a WHERE a.name='deflagration'
             AND NOT EXISTS (SELECT 1 FROM action_outcomes o WHERE o.action_id=a.id AND o.name='spell_deflagration')"
        );
        $this->addSql(
            "INSERT INTO outcome_instructions (outcome_id, type, parameters, orderIndex)
             SELECT o.id, 'effectdamage', ?, 0 FROM action_outcomes o JOIN actions a ON a.id=o.action_id
             WHERE a.name='deflagration' AND o.name='spell_deflagration'
             AND NOT EXISTS (SELECT 1 FROM outcome_instructions i WHERE i.outcome_id=o.id AND i.type='effectdamage')",
            [json_encode(['effect'=>'brulure', 'divisor'=>2], JSON_THROW_ON_ERROR)]
        );
    }

    private function addIntervention(): void
    {
        $this->addSql('ALTER TABLE effects ADD COLUMN IF NOT EXISTS intercepts_attacks TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE players_effects ADD COLUMN IF NOT EXISTS source_player_id INT DEFAULT NULL,
            ADD INDEX IF NOT EXISTS idx_effect_source (source_player_id)');
        $this->addSql(
            "INSERT INTO effects (name, label, icon, description, intercepts_attacks)
             SELECT 'intervention', 'Intervention', 'gi-lorc-shield-reflect',
                    'Votre protecteur subit à votre place la prochaine attaque nécessitant un jet de défense.', 1
             WHERE NOT EXISTS (SELECT 1 FROM effects WHERE name='intervention')"
        );
        $this->addSql(
            "INSERT INTO actions (name, display_name, icon, type, category, level, text)
             SELECT 'intervention', 'Intervention', 'gi-lorc-shield-reflect', 'buff', 'survival-buff', 3,
                    'Protégez un personnage au contact jusqu’à son prochain tour. Vous subissez à sa place la prochaine attaque nécessitant un jet de défense, même si vous vous éloignez sur le même plan.'
             WHERE NOT EXISTS (SELECT 1 FROM actions WHERE name='intervention')"
        );
        foreach ([
            ['TargetType', ['allowed' => ['character']], 0],
            ['RequiresDistance', ['min' => 1, 'max' => 1], 1],
            ['RequiresTraitValue', ['a' => 1, 'pm' => 5], 9],
        ] as [$type, $params, $order]) {
            $this->addSql(
                "INSERT INTO action_conditions (action_id, conditionType, parameters, execution_order, blocking, pass_wall)
                 SELECT a.id, ?, ?, ?, 1, 0 FROM actions a WHERE a.name='intervention'
                 AND NOT EXISTS (SELECT 1 FROM action_conditions c WHERE c.action_id=a.id AND c.conditionType=?)",
                [$type, json_encode($params, JSON_THROW_ON_ERROR), $order, $type]
            );
        }
        $this->addSql(
            "INSERT INTO action_outcomes (action_id, apply_to, name, runs_on)
             SELECT a.id, 'target', 'buff_intervention', 'success' FROM actions a WHERE a.name='intervention'
             AND NOT EXISTS (SELECT 1 FROM action_outcomes o WHERE o.action_id=a.id AND o.name='buff_intervention')"
        );
        $this->addSql(
            "INSERT INTO outcome_instructions (outcome_id, type, parameters, orderIndex)
             SELECT o.id, 'applystatus', ?, 0 FROM action_outcomes o JOIN actions a ON a.id=o.action_id
             WHERE a.name='intervention' AND o.name='buff_intervention'
             AND NOT EXISTS (SELECT 1 FROM outcome_instructions i WHERE i.outcome_id=o.id AND i.type='applystatus')",
            [json_encode(['effect' => 'intervention', 'apply' => true, 'duration' => 0, 'value' => 1, 'stackable' => false], JSON_THROW_ON_ERROR)]
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les nouveaux effets peuvent déjà être portés ou associés à des actions.');
    }
}
