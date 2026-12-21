<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds active and passive War School skills and the requested spells.
 *
 * Active skills are linked by their natural name because database IDs differ
 * between environments. Their conditions, outcomes and instructions are
 * declared separately below.
 */
final class Version20261218100000_AddWarSchoolSkills extends AbstractMigration
{
    /** @var list<array<string, mixed>> */
    private array $actionsData = [
        [
            'name' => 'tir_cloche',
            'icon' => 'gi-lorc-arrow-flights',
            'type' => 'technique',
            'display_name' => 'Tir en cloche',
            'text' => 'Une attaque à -6 pour toucher et -4Dmg avec une arme à munitions. Passe-muraille.',
            'level' => 1,
            'category' => 'distance-off',
        ],
        [
            'name' => 'tir_enflamme',
            'icon' => 'gi-lorc-flaming-arrow',
            'type' => 'technique',
            'display_name' => 'Tir enflammé',
            'text' => 'Brûlure (+3) avec une arme à munitions.',
            'level' => 3,
            'category' => 'distance-off',
        ],
        [
            'name' => 'tir_engourdissant',
            'icon' => 'gi-lorc-frozen-arrow',
            'type' => 'technique',
            'display_name' => 'Tir engourdissant',
            'text' => 'La cible touchée subit 3 Malus supplémentaires. Nécessite une arme à munitions.',
            'level' => 3,
            'category' => 'distance-off',
        ],
        [
            'name' => 'tir_harcelant',
            'icon' => 'ra-chemical-arrow',
            'type' => 'technique',
            'display_name' => 'Tir harcelant',
            'text' => 'N’inflige pas de dégâts. La cible touchée subit 8 Malus supplémentaires. Nécessite une arme à munitions.',
            'level' => 3,
            'category' => 'distance-curse',
        ],
        [
            'name' => 'position_allongee',
            'icon' => 'ra-targeted',
            'type' => 'buff',
            'display_name' => 'Position allongée',
            'text' => 'Position allongée(1).',
            'level' => 4,
            'category' => 'distance-buff',
        ],
        [
            'name' => 'brulure',
            'icon' => 'ra-small-fire',
            'type' => 'spell',
            'display_name' => 'Brûlure',
            'text' => '+1 Dmg. Brûlure (+3)',
            'level' => 2,
            'category' => 'spell-off',
        ],
        [
            'name' => 'incendie',
            'icon' => 'gi-lorc-fire-wave',
            'type' => 'spell',
            'display_name' => 'Incendie',
            'text' => 'Brûlure (+8)',
            'level' => 4,
            'category' => 'spell-curse',
        ],
        [
            'name' => 'soin',
            'icon' => 'ra-heal',
            'type' => 'heal',
            'display_name' => 'Soin',
            'text' => 'Soin(Rés/2)',
            'level' => 3,
            'category' => 'spell-support',
        ],
        [
            'name' => 'soin_majeur',
            'icon' => 'ra-heal',
            'type' => 'heal',
            'display_name' => 'Soin majeur',
            'text' => 'Soin(Rés)',
            'level' => 4,
            'category' => 'spell-support',
        ],
        [
            'name' => 'bourrasque',
            'icon' => 'tbi-outline-wind',
            'type' => 'spell',
            'display_name' => 'Bourrasque',
            'text' => 'Poussée sur la case opposée avec Pui+5.',
            'level' => 2,
            'category' => 'spell-curse',
        ],
        [
            'name' => 'purification',
            'icon' => 'gi-lorc-aura',
            'type' => 'buff',
            'display_name' => 'Purification',
            'text' => 'Purge(3)',
            'level' => 3,
            'category' => 'spell-support',
        ],
        [
            'name' => 'purge',
            'icon' => 'ra-aura',
            'type' => 'buff',
            'display_name' => 'Purge',
            'text' => 'Purge(3)',
            'level' => 3,
            'category' => 'survival-buff',
        ],
    ];

    /** @var list<array{action: string, conditionType: string, parameters: string, execution_order: int, blocking: int, pass_wall?: int}> */
    private array $actionConditions = [
        [
            'action' => 'tir_cloche',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character","structure"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_cloche',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"min":2}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_cloche',
            'conditionType' => 'RequiresWeaponType',
            'parameters' => '{"type":["tir"]}',
            'execution_order' => 2,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_cloche',
            'conditionType' => 'RequiresAmmo',
            'parameters' => '{}',
            'execution_order' => 4,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_cloche',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":4}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_cloche',
            'conditionType' => 'DistanceCompute',
            'parameters' => '{"actorRollType":"ct","targetRollType":"cc/agi","actorRollBonus":-6}',
            'execution_order' => 10,
            'blocking' => 0,
            'pass_wall' => 1,
        ],
        [
            'action' => 'tir_enflamme',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_enflamme',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"min":2}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_enflamme',
            'conditionType' => 'RequiresWeaponType',
            'parameters' => '{"type":["tir"]}',
            'execution_order' => 2,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_enflamme',
            'conditionType' => 'RequiresAmmo',
            'parameters' => '{}',
            'execution_order' => 4,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_enflamme',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":4}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_enflamme',
            'conditionType' => 'DistanceCompute',
            'parameters' => '{"actorRollType":"ct","targetRollType":"cc/agi"}',
            'execution_order' => 10,
            'blocking' => 0,
        ],
        [
            'action' => 'tir_engourdissant',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_engourdissant',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"min":2}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_engourdissant',
            'conditionType' => 'RequiresWeaponType',
            'parameters' => '{"type":["tir"]}',
            'execution_order' => 2,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_engourdissant',
            'conditionType' => 'RequiresAmmo',
            'parameters' => '{}',
            'execution_order' => 4,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_engourdissant',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":2}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_engourdissant',
            'conditionType' => 'DistanceCompute',
            'parameters' => '{"actorRollType":"ct","targetRollType":"cc/agi"}',
            'execution_order' => 10,
            'blocking' => 0,
        ],
        [
            'action' => 'tir_harcelant',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_harcelant',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"min":2}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_harcelant',
            'conditionType' => 'RequiresWeaponType',
            'parameters' => '{"type":["tir"]}',
            'execution_order' => 2,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_harcelant',
            'conditionType' => 'RequiresAmmo',
            'parameters' => '{}',
            'execution_order' => 4,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_harcelant',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":2}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'tir_harcelant',
            'conditionType' => 'DistanceCompute',
            'parameters' => '{"actorRollType":"ct","targetRollType":"cc/agi"}',
            'execution_order' => 10,
            'blocking' => 0,
        ],
        [
            'action' => 'position_allongee',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["self"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'position_allongee',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"max":0}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'position_allongee',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":0,"pm":8,"mvt":6}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'brulure',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'brulure',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"min":2}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'brulure',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":4}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'brulure',
            'conditionType' => 'SpellCompute',
            'parameters' => '{"actorRollType":"fm","targetRollType":"fm"}',
            'execution_order' => 10,
            'blocking' => 0,
        ],
        [
            'action' => 'incendie',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'incendie',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"min":2}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'incendie',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":8}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'incendie',
            'conditionType' => 'SpellCompute',
            'parameters' => '{"actorRollType":"fm","targetRollType":"fm"}',
            'execution_order' => 10,
            'blocking' => 0,
        ],
        [
            'action' => 'soin',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'soin',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"max":1}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'soin',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":6}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'soin_majeur',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'soin_majeur',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"max":1}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'soin_majeur',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":12}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'bourrasque',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["character"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'bourrasque',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"min":2}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'bourrasque',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":6}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'bourrasque',
            'conditionType' => 'SpellCompute',
            'parameters' => '{"actorRollType":"fm","targetRollType":"fm"}',
            'execution_order' => 10,
            'blocking' => 0,
        ],
        [
            'action' => 'purification',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["self"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'purification',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"max":0}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'purification',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":8}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
        [
            'action' => 'purge',
            'conditionType' => 'TargetType',
            'parameters' => '{"allowed":["self"]}',
            'execution_order' => 0,
            'blocking' => 1,
        ],
        [
            'action' => 'purge',
            'conditionType' => 'RequiresDistance',
            'parameters' => '{"max":0}',
            'execution_order' => 1,
            'blocking' => 1,
        ],
        [
            'action' => 'purge',
            'conditionType' => 'RequiresTraitValue',
            'parameters' => '{"a":1,"pm":8}',
            'execution_order' => 9,
            'blocking' => 1,
        ],
    ];

    /** @var list<array{action: string, name: string, apply_to: string, runs_on: string}> */
    private array $actionOutcomes = [
        [
            'action' => 'tir_cloche',
            'name' => 'dtechnique_tir_cloche',
            'apply_to' => 'target',
            'runs_on' => 'success',
        ],
        [
            'action' => 'tir_enflamme',
            'name' => 'dtechnique_tir_enflamme',
            'apply_to' => 'target',
            'runs_on' => 'success',
        ],
        [
            'action' => 'tir_engourdissant',
            'name' => 'dtechnique_tir_engourdissant',
            'apply_to' => 'target',
            'runs_on' => 'success',
        ],
        [
            'action' => 'tir_harcelant',
            'name' => 'dtechnique_tir_harcelant',
            'apply_to' => 'target',
            'runs_on' => 'success',
        ],
        [
            'action' => 'position_allongee',
            'name' => 'buff_position_allongee',
            'apply_to' => 'self',
            'runs_on' => 'success',
        ],
        [
            'action' => 'brulure',
             'name' => 'spell_brulure',
              'apply_to' => 'target',
               'runs_on' => 'success'
        ],
        [
            'action' => 'incendie',
             'name' => 'spell_incendie',
              'apply_to' => 'target',
               'runs_on' => 'success'
        ],
        [
            'action' => 'soin',
             'name' => 'heal_soin',
              'apply_to' => 'target',
               'runs_on' => 'success'
        ],
        [
            'action' => 'soin_majeur',
             'name' => 'heal_soin_majeur',
              'apply_to' => 'target',
               'runs_on' => 'success'
        ],
        [
            'action' => 'bourrasque',
            'name' => 'spell_bourrasque',
            'apply_to' => 'target',
            'runs_on' => 'success',
        ],
        [
            'action' => 'purification',
            'name' => 'buff_purification',
            'apply_to' => 'self',
            'runs_on' => 'success',
        ],
        [
            'action' => 'purge',
            'name' => 'buff_purge',
            'apply_to' => 'self',
            'runs_on' => 'success',
        ],
    ];

    /** @var list<array{action: string, outcome: string, type: string, parameters: string, orderIndex: int}> */
    private array $outcomeInstructions = [
        [
            'action' => 'tir_cloche',
            'outcome' => 'dtechnique_tir_cloche',
            'type' => 'lifeloss',
            'parameters' => '{"actorDamagesTrait":"f","targetDamagesTrait":"e","bonusDamagesTrait":-4}',
            'orderIndex' => 3,
        ],
        [
            'action' => 'tir_enflamme',
            'outcome' => 'dtechnique_tir_enflamme',
            'type' => 'lifeloss',
            'parameters' => '{"actorDamagesTrait":"f","targetDamagesTrait":"e"}',
            'orderIndex' => 3,
        ],
        [
            'action' => 'tir_enflamme',
            'outcome' => 'dtechnique_tir_enflamme',
            'type' => 'applystatus',
            'parameters' => '{"effect":"brulure","apply":true,"duration":0,"value":3,"stackable":true}',
            'orderIndex' => 10,
        ],
        [
            'action' => 'tir_engourdissant',
            'outcome' => 'dtechnique_tir_engourdissant',
            'type' => 'lifeloss',
            'parameters' => '{"actorDamagesTrait":"f","targetDamagesTrait":"e","bonusMalus":3}',
            'orderIndex' => 3,
        ],
        [
            'action' => 'tir_harcelant',
            'outcome' => 'dtechnique_tir_harcelant',
            'type' => 'malus',
            'parameters' => '{"bonusMalus":8}',
            'orderIndex' => 3,
        ],
        [
            'action' => 'position_allongee',
            'outcome' => 'buff_position_allongee',
            'type' => 'applystatus',
            'parameters' => '{"effect":"position_allongee","apply":true,"duration":0}',
            'orderIndex' => 0,
        ],
        [
            'action' => 'brulure',
            'outcome' => 'spell_brulure',
            'type' => 'lifeloss',
            'parameters' => '{"actorDamagesTrait":"pui","targetDamagesTrait":"res","bonusDamagesTrait":1}',
            'orderIndex' => 3,
        ],
        [
            'action' => 'brulure',
            'outcome' => 'spell_brulure',
            'type' => 'applystatus',
            'parameters' => '{"effect":"brulure","apply":true,"duration":0,"value":3,"stackable":true}',
            'orderIndex' => 10,
        ],
        [
            'action' => 'incendie',
            'outcome' => 'spell_incendie',
            'type' => 'applystatus',
            'parameters' => '{"effect":"brulure","apply":true,"duration":0,"value":8,"stackable":true}',
            'orderIndex' => 0,
        ],
        [
            'action' => 'soin',
            'outcome' => 'heal_soin',
            'type' => 'healing',
            'parameters' => '{"targetHealingTrait":"res","divisor":2}',
            'orderIndex' => 0,
        ],
        [
            'action' => 'soin_majeur',
            'outcome' => 'heal_soin_majeur',
            'type' => 'healing',
            'parameters' => '{"targetHealingTrait":"res"}',
            'orderIndex' => 0,
        ],
        [
            'action' => 'bourrasque',
            'outcome' => 'spell_bourrasque',
            'type' => 'teleport',
            'parameters' => '{"coords":"dist-opposite","pushActorTrait":"pui","pushActorBonus":5}',
            'orderIndex' => 2,
        ],
        [
            'action' => 'purification',
            'outcome' => 'buff_purification',
            'type' => 'purge',
            'parameters' => '{"intensity":3}',
            'orderIndex' => 0,
        ],
        [
            'action' => 'purge',
            'outcome' => 'buff_purge',
            'type' => 'purge',
            'parameters' => '{"intensity":3}',
            'orderIndex' => 0,
        ],
    ];

    /** @var list<array<string, mixed>> */
    private array $passivesData = [
        // Add one row per passive skill. JSON columns are supplied as JSON strings.
        // [
        //     'name' => 'passive_name',
        //     'traits' => '["f"]',
        //     'type' => 'att',
        //     'carac' => 'fixed',
        //     'value' => 1.00,
        //     'level' => 1,
        //     'category' => 'melee',
        //     'display_name' => 'Passive name',
        //     'text' => 'Description shown to players.',
        //     'prerequisites' => null,
        // ],
    ];

    public function getDescription(): string
    {
        return 'Adds War School skills and fire and healing spells';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            $this->actionsData === [] && $this->passivesData === [],
            'Add at least one active or passive skill before running this migration.'
        );

        foreach ($this->actionsData as $action) {
            $columns = implode(', ', array_keys($action));
            $placeholders = implode(', ', array_fill(0, count($action), '?'));
            $this->addSql(
                "INSERT INTO actions ($columns) VALUES ($placeholders)",
                array_values($action)
            );
        }

        foreach ($this->actionConditions as $condition) {
            $this->addSql(
                'INSERT INTO action_conditions (conditionType, parameters, execution_order, blocking, pass_wall, action_id)
                 SELECT ?, ?, ?, ?, ?, a.id FROM actions a WHERE a.name = ?',
                [
                    $condition['conditionType'],
                    $condition['parameters'],
                    $condition['execution_order'],
                    $condition['blocking'],
                    $condition['pass_wall'] ?? 0,
                    $condition['action'],
                ]
            );
        }

        foreach ($this->actionOutcomes as $outcome) {
            $this->addSql(
                'INSERT INTO action_outcomes (apply_to, name, runs_on, action_id)
                 SELECT ?, ?, ?, a.id FROM actions a WHERE a.name = ?',
                [
                    $outcome['apply_to'],
                    $outcome['name'],
                    $outcome['runs_on'],
                    $outcome['action'],
                ]
            );
        }

        foreach ($this->outcomeInstructions as $instruction) {
            $this->addSql(
                'INSERT INTO outcome_instructions (type, parameters, orderIndex, outcome_id)
                 SELECT ?, ?, ?, o.id
                   FROM actions a
                   JOIN action_outcomes o ON o.action_id = a.id AND o.name = ?
                  WHERE a.name = ?',
                [
                    $instruction['type'],
                    $instruction['parameters'],
                    $instruction['orderIndex'],
                    $instruction['outcome'],
                    $instruction['action'],
                ]
            );
        }

        foreach ($this->passivesData as $passive) {
            $columns = implode(', ', array_keys($passive));
            $placeholders = implode(', ', array_fill(0, count($passive), '?'));
            $this->addSql(
                "INSERT INTO action_passives ($columns) VALUES ($placeholders)",
                array_values($passive)
            );
        }
    }

    public function down(Schema $schema): void
    {
        $actionNames = array_column($this->actionsData, 'name');
        if ($actionNames !== []) {
            $placeholders = implode(', ', array_fill(0, count($actionNames), '?'));

            $this->addSql(
                "DELETE i FROM outcome_instructions i
                   JOIN action_outcomes o ON o.id = i.outcome_id
                   JOIN actions a ON a.id = o.action_id
                  WHERE a.name IN ($placeholders)",
                $actionNames
            );
            $this->addSql(
                "DELETE o FROM action_outcomes o
                   JOIN actions a ON a.id = o.action_id
                  WHERE a.name IN ($placeholders)",
                $actionNames
            );
            $this->addSql(
                "DELETE c FROM action_conditions c
                   JOIN actions a ON a.id = c.action_id
                  WHERE a.name IN ($placeholders)",
                $actionNames
            );
            $this->addSql("DELETE FROM actions WHERE name IN ($placeholders)", $actionNames);
        }

        $passiveNames = array_column($this->passivesData, 'name');
        if ($passiveNames !== []) {
            $placeholders = implode(', ', array_fill(0, count($passiveNames), '?'));
            $this->addSql("DELETE FROM action_passives WHERE name IN ($placeholders)", $passiveNames);
        }
    }
}
