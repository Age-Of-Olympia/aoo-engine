<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An element that glows (lava, fire) keeps its colours seen from the levels
 * above: the mist that fades a level below passes it by.
 */
final class Version20261219190000_ElementGlow extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'element_types.glows : la lave et le feu brillent à travers la brume des niveaux du dessous';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE element_types ADD COLUMN IF NOT EXISTS glows TINYINT(1) NOT NULL DEFAULT 0
            COMMENT 'Brille : vu d''un niveau au-dessus, garde ses couleurs au lieu de passer sous la brume'");
        $this->addSql("UPDATE element_types SET glows = 1 WHERE name IN ('lave', 'feu')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE element_types DROP COLUMN IF EXISTS glows');
    }
}
