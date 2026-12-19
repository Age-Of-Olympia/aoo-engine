<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Salt, gathered in the Tartarus: the item "sel", a raw material like
 * saltpetre, and the plant "fleur_de_sel" that yields it when picked, like
 * the adonis yields its flower. Copied from those rows so every other
 * column keeps a sane value; the images come with the data repository.
 */
final class Version20261219170000_Salt extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'sel : l\'objet et la fleur de sel qui le donne, cueillie au Tartare';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TEMPORARY TABLE salt_item AS SELECT * FROM items WHERE name = 'salpetre' LIMIT 1");
        $this->addSql('ALTER TABLE salt_item MODIFY id INT NULL');
        $this->addSql("UPDATE salt_item SET id = NULL, name = 'sel', label = 'Sel', price = 30");
        $this->addSql("INSERT INTO items SELECT * FROM salt_item WHERE NOT EXISTS (SELECT 1 FROM items WHERE name = 'sel')");
        $this->addSql('DROP TEMPORARY TABLE salt_item');

        $this->addSql("CREATE TEMPORARY TABLE salt_race AS SELECT * FROM races WHERE name = 'adonis' LIMIT 1");
        $this->addSql('ALTER TABLE salt_race MODIFY id INT NULL');
        $this->addSql("UPDATE salt_race SET id = NULL, code = 'FLEUR_DE_SEL', name = 'fleur_de_sel', label = 'Fleur de sel', bgColor = '#e8e4da',
            description = 'Une croûte de sel fleurie sur la pierre du Tartare ; cueillie, elle donne du sel.', harvest_item = 'sel'");
        $this->addSql("INSERT INTO races SELECT * FROM salt_race WHERE NOT EXISTS (SELECT 1 FROM races WHERE name = 'fleur_de_sel')");
        $this->addSql('DROP TEMPORARY TABLE salt_race');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM races WHERE name = 'fleur_de_sel'");
        $this->addSql("DELETE FROM items WHERE name = 'sel'");
    }
}
