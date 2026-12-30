<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The ground each blended cell had, to put it back and to read the map as it was drawn. */
final class Version20261230130000_GroundBlends extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'map_ground_blends : le sol d\'origine des cases où une transition fondue est posée';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS map_ground_blends (
            coords_id INT NOT NULL PRIMARY KEY,
            tile VARCHAR(255) NOT NULL COMMENT 'La transition posée ; si la case en montre une autre, la ligne ne vaut plus rien',
            ground VARCHAR(255) NOT NULL COMMENT 'Le sol d''avant ; vide : aucun, l''image de fond se voyait',
            CONSTRAINT fk_map_ground_blends_coords FOREIGN KEY (coords_id) REFERENCES coords (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS map_ground_blends');
    }
}
