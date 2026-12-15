<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The stone door was created unlockable, and the type editor had no box to
 * change it: a faction could not open or shut the doors it built.
 */
final class Version20261215120000_StoneDoorLocks extends AbstractMigration
{
    public function getDescription(): string
    {
        return "la porte de pierre se ferme et s'ouvre, comme la porte de bois";
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE races SET lockable = 1 WHERE name = 'porte_pierre' AND lockable = 0");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE races SET lockable = 0 WHERE name = 'porte_pierre'");
    }
}
