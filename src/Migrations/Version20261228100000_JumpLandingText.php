<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The jump's description tells about the landing roll; a text rewritten in the admin is left alone. */
final class Version20261228100000_JumpLandingText extends AbstractMigration
{
    private const OLD_TEXT = 'Saute sur la cible, puis l\'attaque au contact. Plus la distance augmente, moins l\'attaque touchera facilement, mais plus elle fera de dégâts.';
    /** 150 characters at most: the size of actions.text in production. */
    private const NEW_TEXT = 'Saute sur la cible et l\'attaque. De loin, l\'attaque touche moins facilement, mais fait plus de dégâts. Une mauvaise réception fait perdre des PV.';

    public function getDescription(): string
    {
        return 'Mentionne la réception dans la description de Saut d\'attaque';
    }

    public function up(Schema $schema): void
    {
        $this->replaceText(self::OLD_TEXT, self::NEW_TEXT);
    }

    public function down(Schema $schema): void
    {
        $this->replaceText(self::NEW_TEXT, self::OLD_TEXT);
    }

    private function replaceText(string $from, string $to): void
    {
        $this->addSql("UPDATE actions SET text = ? WHERE name = 'saut_attaque' AND text = ?", [$to, $from]);
    }
}
