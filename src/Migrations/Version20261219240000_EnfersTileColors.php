<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Map colours for the Enfers' floor tiles that had none, drawn grey on the
 * generated maps: the Tartarus' red ground, the same picture as the plan's
 * own background (`enfers`), and the old Enfers' tiles, at their image's
 * average colour. A colour already set is kept.
 */
final class Version20261219240000_EnfersTileColors extends AbstractMigration
{
    private const COLORS = [
        'sol_rouge_enfer' => [197, 127, 127],
        'herbe' => [108, 124, 86],
        'herbe_sombre' => [79, 93, 81],
        'roche_sombre_1' => [87, 87, 87],
        'lit' => [134, 43, 41],
        'pit' => [45, 45, 45],
    ];

    public function getDescription(): string
    {
        return 'couleurs de carte des sols des Enfers';
    }

    public function up(Schema $schema): void
    {
        foreach (self::COLORS as $name => [$r, $g, $b]) {
            $this->addSql('INSERT IGNORE INTO tile_colors (name, r, g, b) VALUES (?, ?, ?, ?)', [$name, $r, $g, $b]);
        }
    }

    public function down(Schema $schema): void
    {
        // Colours may have been retouched since in the admin: they stay
    }
}
