<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Texts of the skill trees: three effect descriptions, shown on hover, and one
 * action that spelt "Dommages mentaux" its own way. A text edited in the admin
 * since is left alone.
 */
final class Version20261216150000_ClearerRulesTexts extends AbstractMigration
{
    /** effect name => [old text, new text] */
    private const DESCRIPTIONS = [
        'ralentissement' => [
            'Réduit vos Mouvements.',
            'Au début de votre tour, vous perdez autant de Mvt que la valeur de l\'effet.',
        ],
        'encaisse' => [
            'Absorbe une partie des dégâts subis.',
            'Réduit d\'un quart les dégâts subis.',
        ],
        'imposture' => [
            'Vous n\'apparaissez plus sur la carte générale jusqu\'à votre prochain tour.',
            'Vous n\'apparaissez plus sur la carte générale. Plus sa valeur est haute, plus vos compétences de Furtivité coûtent cher.',
        ],
    ];

    public function getDescription(): string
    {
        return 'Descriptions plus précises de Ralentissement, Encaisse et Imposture, texte de Frappe à la tempe';
    }

    public function up(Schema $schema): void
    {
        foreach (self::DESCRIPTIONS as $name => [$old, $new]) {
            $this->replaceDescription($name, $old, $new);
        }
        $this->replaceActionText('frappe_tempe', 'Dommages Mentaux(6)', 'Dommages mentaux(6)');
    }

    public function down(Schema $schema): void
    {
        foreach (self::DESCRIPTIONS as $name => [$old, $new]) {
            $this->replaceDescription($name, $new, $old);
        }
        $this->replaceActionText('frappe_tempe', 'Dommages mentaux(6)', 'Dommages Mentaux(6)');
    }

    private function replaceDescription(string $name, string $from, string $to): void
    {
        $this->addSql('UPDATE effects SET description = ? WHERE name = ? AND description = ?', [$to, $name, $from]);
    }

    private function replaceActionText(string $name, string $from, string $to): void
    {
        $this->addSql('UPDATE actions SET text = ? WHERE name = ? AND text = ?', [$to, $name, $from]);
    }
}
