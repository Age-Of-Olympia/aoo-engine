<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Replaces inline colours stored as HTML in the database with CSS classes
 * (css/content-colors.css), so a dark theme can restyle them.
 */
final class Version20261201110000_InlineColoursToClasses extends AbstractMigration
{
    /** @var array<string, string> inline style attribute => class attribute */
    private const MAP = [
        'style="color: #8e44ad;"' => 'class="tx-pa"',
        'style="color: #2980b9;"' => 'class="tx-pm"',
        'style="color: #27ae60;"' => 'class="tx-mvt"',
        'style="color: #c0392b;"' => 'class="tx-pv"',
    ];

    /** @var array<string, string> */
    private const TUTORIAL_MAP = [
        'style="color:#dc1e1e"' => 'class="tx-forbidden"',
    ];

    /** @var array<string, list<string>> table => columns */
    private const TARGETS = [
        'actions' => ['cost', 'text'],
    ];

    public function getDescription(): string
    {
        return 'Replace inline colours in action costs and tutorial texts with CSS classes';
    }

    public function up(Schema $schema): void
    {
        $this->replaceAll(self::MAP, self::TARGETS, false);
        $this->replaceAll(self::TUTORIAL_MAP, ['tutorial_steps' => ['text']], false);
    }

    public function down(Schema $schema): void
    {
        $this->replaceAll(self::MAP, self::TARGETS, true);
        $this->replaceAll(self::TUTORIAL_MAP, ['tutorial_steps' => ['text']], true);
    }

    /**
     * @param array<string, string> $map
     * @param array<string, list<string>> $targets
     */
    private function replaceAll(array $map, array $targets, bool $reverse): void
    {
        foreach ($targets as $table => $columns) {
            foreach ($columns as $column) {
                foreach ($map as $inline => $class) {
                    [$from, $to] = $reverse ? [$class, $inline] : [$inline, $class];
                    $this->addSql(
                        "UPDATE {$table} SET {$column} = REPLACE({$column}, ?, ?) WHERE {$column} LIKE ?",
                        [$from, $to, '%' . $from . '%']
                    );
                }
            }
        }
    }
}
