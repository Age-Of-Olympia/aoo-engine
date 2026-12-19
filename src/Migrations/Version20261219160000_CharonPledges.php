<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The objects each player entrusted to Charon, three at most: they survive
 * their death. The underworld module has no row: off.
 */
final class Version20261219160000_CharonPledges extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'enfers : les objets confiés à Charon, trois par joueur au plus';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS charon_pledges (
            player_id INT NOT NULL,
            exemplar_id INT NOT NULL,
            pledged_at DATETIME NOT NULL,
            PRIMARY KEY (player_id, exemplar_id),
            KEY idx_charon_pledges_exemplar (exemplar_id),
            CONSTRAINT fk_charon_pledges_player FOREIGN KEY (player_id) REFERENCES players (id) ON DELETE CASCADE,
            CONSTRAINT fk_charon_pledges_exemplar FOREIGN KEY (exemplar_id) REFERENCES players (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS charon_pledges');
    }
}
