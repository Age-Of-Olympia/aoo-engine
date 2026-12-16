<?php

namespace Tests\Action\Schema;

use App\Service\Action\IconCatalog;
use PHPUnit\Framework\Attributes\Group;
use Tests\Tutorial\Mock\SuiteDbTransactionTestCase;

/** A game page only gets the rules of the saved icons: one left out shows as a blank. */
#[Group('action-schema')]
final class UsedIconsCssTest extends SuiteDbTransactionTestCase
{
    public function testAnIconSavedInAnyColumnGetsItsRule(): void
    {
        $catalog = new IconCatalog();
        foreach (IconCatalog::ICON_COLUMNS as $table => $column) {
            if ((int) $this->conn->fetchOne("SELECT COUNT(*) FROM {$table}") === 0) {
                self::assertSame('tutorial_catalog', $table, "{$table} is empty, nothing was checked");
                $this->conn->insert($table, ['version' => 'icon-test', 'name' => 'icon-test']);
            }
            self::assertStringNotContainsString('.tbi-outline-sword{', $catalog->usedIconsCss(), $table);

            $id = $this->conn->fetchOne("SELECT MIN(id) FROM {$table}");
            $before = $this->conn->fetchOne("SELECT {$column} FROM {$table} WHERE id = ?", [$id]);
            $this->conn->update($table, [$column => 'tbi-outline-sword'], ['id' => $id]);
            self::assertStringContainsString('.tbi-outline-sword{', $catalog->usedIconsCss(), $table);

            $this->conn->update($table, [$column => $before], ['id' => $id]);
        }
    }

    public function testADialogueButtonIconGetsItsRule(): void
    {
        $this->conn->insert('dialogs', [
            'name' => 'icon-test',
            'dialog_data' => json_encode([
                ['id' => 'bonjour', 'options' => [['url' => 'bank.php', 'icon' => 'gi-lorc-broadsword']]],
            ], JSON_PRETTY_PRINT),
        ]);

        self::assertStringContainsString('.gi-lorc-broadsword{', (new IconCatalog())->usedIconsCss());
    }

    public function testEveryIconColumnOfTheSchemaIsRead(): void
    {
        $columns = $this->conn->fetchFirstColumn(
            "SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND (COLUMN_NAME LIKE '%icon' OR COLUMN_NAME LIKE '%font')"
        );
        $read = [];
        foreach (IconCatalog::ICON_COLUMNS as $table => $column) {
            $read[] = $table . '.' . $column;
        }

        self::assertEqualsCanonicalizing(
            $read,
            $columns,
            'A new icon column must be added to IconCatalog::ICON_COLUMNS, or its icons show as blanks in game.'
        );
    }
}
