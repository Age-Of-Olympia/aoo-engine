<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230110000_DishesNeedFood extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'un plat peut demander un minimum de nourriture';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE cooking_dishes ADD COLUMN IF NOT EXISTS food_needed INT NOT NULL DEFAULT 0
            COMMENT 'food points needed for this dish, when its strength comes from the ingredients'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cooking_dishes DROP COLUMN IF EXISTS food_needed');
    }
}
