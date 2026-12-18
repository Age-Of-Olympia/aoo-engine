<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * action_passives.rule names the combat rule a passive switches on
 * (App\Enum\PassiveRule); the six passives that have one get it here.
 */
final class Version20261218235000_PassiveRule extends AbstractMigration
{
    private const RULES = [
        'reflexes_fulgurants' => 'esquive_tir_agilite',
        'couverture' => 'esquive_tir_bouclier',
        'inepuisable' => 'malus_subi_reduit',
        'maitre_bretteur' => 'malus_inflige_augmente',
        'escarmoucheur' => 'malus_inflige_augmente',
        'dur_cuire' => 'encaisse_sous_seuil',
    ];

    public function getDescription(): string
    {
        return 'passifs : règle de combat choisie dans l\'admin';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE action_passives ADD COLUMN IF NOT EXISTS rule VARCHAR(50) NULL');
        foreach (self::RULES as $name => $rule) {
            $this->addSql('UPDATE action_passives SET rule = ? WHERE name = ? AND rule IS NULL', [$rule, $name]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE action_passives DROP COLUMN IF EXISTS rule');
    }
}
