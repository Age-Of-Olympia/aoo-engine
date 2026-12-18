<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The ranged dodge passives read their weight from their value: 6 counts
 * the main characteristic 6/7 and the other 1/7, as the code did until now.
 * Only a value still at 0 is set, so an admin's choice stays.
 */
final class Version20261219140000_PassiveRuleNumbers extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'passifs : le poids des esquives de tir dans la valeur';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE action_passives SET value = 6 WHERE rule IN ('esquive_tir_agilite', 'esquive_tir_bouclier') AND value = 0");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE action_passives SET value = 0 WHERE rule IN ('esquive_tir_agilite', 'esquive_tir_bouclier') AND value = 6");
    }
}
