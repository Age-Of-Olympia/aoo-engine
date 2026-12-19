<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A keeping counter may take equipment only (`equipment_only`), as Charon's
 * pavilion does; and each registration remembers the counter's type, so the
 * object can show that counter's label wherever it is seen.
 */
final class Version20261219220000_KeepingEquipmentOnly extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'consigne : équipement seulement, et le type du comptoir sur chaque enregistrement';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE keeping_rules ADD COLUMN IF NOT EXISTS equipment_only TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE kept_items ADD COLUMN IF NOT EXISTS building_type VARCHAR(255) NULL');
        $this->addSql("UPDATE keeping_rules SET equipment_only = 1 WHERE building_type = 'pavillon_charon'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kept_items DROP COLUMN IF EXISTS building_type');
        $this->addSql('ALTER TABLE keeping_rules DROP COLUMN IF EXISTS equipment_only');
    }
}
