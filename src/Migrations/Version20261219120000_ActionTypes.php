<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * action_types: the action types as rows (key, parent, label, flags), so the
 * type tree no longer comes from the PHP classes. Rows are literal: the
 * classes they were taken from will be deleted.
 */
final class Version20261219120000_ActionTypes extends AbstractMigration
{
    /** type_key => [parent_key, label, is_abstract, anti_berserk, hide_on_success] */
    private const TYPES = [
        'attack' => [null, 'Attaque', 1, 1, 0],
        'buff' => [null, 'Sort de soutien', 0, 0, 0],
        'build' => [null, 'Construction', 0, 0, 0],
        'consume' => [null, 'Consommation', 0, 0, 0],
        'craft' => [null, 'Artisanat', 0, 0, 0],
        'equip' => [null, 'Équipement', 0, 0, 0],
        'gesture' => [null, 'Geste', 0, 0, 0],
        'give' => [null, 'Don', 0, 0, 0],
        'pray' => [null, 'Prière', 0, 0, 0],
        'repair' => [null, 'Réparation', 0, 0, 0],
        'rest' => [null, 'Repos', 0, 0, 0],
        'run' => [null, 'Course', 0, 0, 0],
        'search' => [null, 'Fouille', 0, 0, 0],
        'steal' => [null, 'Vol', 0, 1, 1],
        'train' => [null, 'Entraînement', 0, 0, 0],
        'work' => [null, 'Travail', 0, 0, 0],
        'dig' => ['search', 'Creusement', 0, 0, 0],
        'heal' => ['buff', 'Soin', 0, 0, 0],
        'distance' => ['attack', 'Attaque à distance', 0, 0, 0],
        'melee' => ['attack', 'Attaque de mêlée', 0, 0, 0],
        'technique' => ['attack', 'Technique', 0, 0, 0],
        'cursespell' => ['technique', 'Malédiction', 0, 0, 0],
        'distancetechnique' => ['technique', 'Technique à distance', 0, 0, 0],
        'meleetechnique' => ['technique', 'Technique de mêlée', 0, 0, 0],
        'spell' => ['technique', 'Sort', 0, 0, 0],
        'jettechnique' => ['distancetechnique', 'Technique de jet', 0, 0, 0],
        'munitiontechnique' => ['distancetechnique', 'Technique à munitions', 0, 0, 0],
    ];

    public function getDescription(): string
    {
        return 'types d\'action : une table au lieu des classes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS action_types (
            type_key VARCHAR(50) NOT NULL PRIMARY KEY,
            parent_key VARCHAR(50) NULL,
            label VARCHAR(100) NOT NULL,
            is_abstract TINYINT(1) NOT NULL DEFAULT 0,
            anti_berserk TINYINT(1) NOT NULL DEFAULT 0,
            hide_on_success TINYINT(1) NOT NULL DEFAULT 0,
            CONSTRAINT fk_action_types_parent FOREIGN KEY (parent_key) REFERENCES action_types (type_key)
        ) DEFAULT CHARACTER SET utf8mb4');
        // Parents come first in TYPES, so each insert finds its parent row.
        foreach (self::TYPES as $key => [$parent, $label, $abstract, $antiBerserk, $hide]) {
            $this->addSql(
                'INSERT IGNORE INTO action_types (type_key, parent_key, label, is_abstract, anti_berserk, hide_on_success) VALUES (?, ?, ?, ?, ?, ?)',
                [$key, $parent, $label, $abstract, $antiBerserk, $hide]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS action_types');
    }
}
