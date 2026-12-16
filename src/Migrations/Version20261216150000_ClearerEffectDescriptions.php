<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Three effect descriptions, shown on hover in the skill trees. A text edited in the admin since is left alone. */
final class Version20261216150000_ClearerEffectDescriptions extends AbstractMigration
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
        return 'Descriptions plus précises de Ralentissement, Encaisse et Imposture';
    }

    public function up(Schema $schema): void
    {
        foreach (self::DESCRIPTIONS as $name => [$old, $new]) {
            $this->replaceDescription($name, $old, $new);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::DESCRIPTIONS as $name => [$old, $new]) {
            $this->replaceDescription($name, $new, $old);
        }
    }

    private function replaceDescription(string $name, string $from, string $to): void
    {
        $this->addSql('UPDATE effects SET description = ? WHERE name = ? AND description = ?', [$to, $name, $from]);
    }
}
