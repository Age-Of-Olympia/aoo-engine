<?php

namespace App\Cooking;

use App\Factory\EntityManagerFactory;
use App\Service\AdminSettingsService;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/** Writes what {@see CookingCatalog} reads: whole lists, checked together, from the admin page or a bundle. */
final class CookingEditor
{
    /** The lists an admin edits: table => its columns, the first one naming the line */
    private const LISTS = [
        'cooking_flavours' => ['code', 'hint'],
        'cooking_ingredient_kinds' => ['code', 'label', 'hint', 'strong_hint', 'position'],
        'cooking_bases' => ['code', 'label', 'position'],
        'cooking_ingredients' => ['item_id', 'kind', 'food', 'flavour', 'strength', 'base'],
        'cooking_dish_kinds' => ['code', 'label', 'position'],
        'cooking_dishes' => ['item_id', 'kind', 'flavour', 'strength', 'food_needed', 'base'],
        'cooking_rules' => ['name', 'position', 'needs', 'refuses', 'flavours', 'at_least', 'dish_kind', 'strength_from', 'strength', 'perfect_chance', 'note'],
        'cooking_places' => ['race_id', 'reach', 'any_biome'],
    ];

    private Connection $db;
    private AdminSettingsService $settings;

    public function __construct(?Connection $db = null, ?AdminSettingsService $settings = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->settings = $settings ?? new AdminSettingsService();
    }

    /** @return list<string> */
    public static function listNames(): array
    {
        return array_keys(self::LISTS);
    }

    public function saveSettings(int $maxIngredients, int $mixesKept, string $intro): void
    {
        if ($maxIngredients < 1 || $mixesKept < 1) {
            throw new InvalidArgumentException('Ces nombres doivent être supérieurs ou égaux à 1.');
        }
        $this->settings->set(CookingCatalog::MAX_INGREDIENTS, (string) $maxIngredients);
        $this->settings->set(CookingCatalog::MIXES_KEPT, (string) $mixesKept);
        $this->settings->set(CookingCatalog::INTRO, $intro);
    }

    /**
     * Replace a whole list by what the form sent; a line without its name is
     * removed. Nothing changes if a line elsewhere would lose what it names.
     *
     * @param list<array<string, string>> $lines
     */
    public function saveList(string $list, array $lines): void
    {
        $this->saveLists([$list => $lines]);
    }

    /**
     * The same for several lists at once: they are checked together.
     *
     * @param array<string, list<array<string, string>>> $lists
     */
    public function saveLists(array $lists): void
    {
        $rows = [];
        foreach ($lists as $list => $lines) {
            $rows[$list] = $this->rows($list, $lines);
        }
        $this->db->transactional(function (Connection $db) use ($rows): void {
            foreach ($rows as $list => $listRows) {
                $db->executeStatement("DELETE FROM {$list}");
                foreach ($listRows as $row) {
                    $db->insert($list, $row);
                }
            }
            $this->refuseUnknownNames();
        });
    }

    /**
     * @param list<array<string, string>> $lines
     * @return list<array<string, int|string|null>>
     */
    private function rows(string $list, array $lines): array
    {
        $columns = self::LISTS[$list] ?? throw new InvalidArgumentException('Liste inconnue.');
        $rows = [];
        foreach ($lines as $line) {
            if (($line['name'] ?? $line['code'] ?? '') !== '') {
                $rows[] = $this->row($columns, $line);
            }
        }
        if (count(array_unique(array_map(static fn (array $row): string => (string) reset($row), $rows))) !== count($rows)) {
            throw new InvalidArgumentException('Deux lignes ont le même nom.');
        }

        return $rows;
    }

    /**
     * @param list<string> $columns
     * @param array<string, string> $line
     * @return array<string, int|string|null>
     */
    private function row(array $columns, array $line): array
    {
        $row = [];
        foreach ($columns as $column) {
            $value = $line[$column] ?? '';
            $row[$column] = match ($column) {
                'item_id' => $this->idNamed('items', $line['name']),
                'race_id' => $this->idNamed('races', $line['name']),
                'food', 'food_needed', 'strength', 'position', 'any_biome' => max(0, (int) $value),
                'at_least', 'reach' => max(1, (int) $value),
                'perfect_chance' => min(100, max(0, (int) $value)),
                'code' => preg_match('/^[a-z0-9_]+$/', $value) === 1 ? $value
                    : throw new InvalidArgumentException("« {$value} » : un code contient seulement des minuscules sans accent, des chiffres et des _."),
                'dish_kind' => $value === '' ? null : $value,
                'flavours' => FlavourCount::tryFrom($value)?->value,
                'strength_from' => (StrengthSource::tryFrom($value) ?? StrengthSource::Fixed)->value,
                // A dish without flavour is a plain dish, one without base goes with any; an ingredient without them has none
                'flavour', 'base' => $value === '' && !in_array('food', $columns, true) ? '' : ($value ?: null),
                default => $value,
            };
        }

        return $row;
    }

    private function idNamed(string $table, string $name): int
    {
        return (int) ($this->db->fetchOne("SELECT MIN(id) FROM {$table} WHERE name = ?", [$name])
            ?: throw new InvalidArgumentException("« {$name} » n'existe pas."));
    }

    /** Kinds, bases and flavours are named across the lists: none may be left dangling. */
    private function refuseUnknownNames(): void
    {
        $kinds = $this->db->fetchFirstColumn('SELECT code FROM cooking_ingredient_kinds');
        $dishKinds = $this->db->fetchFirstColumn('SELECT code FROM cooking_dish_kinds');
        $flavours = $this->db->fetchFirstColumn('SELECT code FROM cooking_flavours');
        $ruleKinds = [];
        $ruleDishKinds = [];
        foreach ($this->db->fetchAllAssociative('SELECT needs, refuses, dish_kind FROM cooking_rules') as $rule) {
            array_push($ruleKinds, ...CookingCatalog::split($rule['needs']), ...CookingCatalog::split($rule['refuses']));
            $ruleDishKinds[] = $rule['dish_kind'];
        }

        $unknown = [
            ...array_diff([...$this->db->fetchFirstColumn('SELECT DISTINCT kind FROM cooking_ingredients'), ...$ruleKinds], $kinds),
            ...array_diff([...$this->db->fetchFirstColumn('SELECT DISTINCT kind FROM cooking_dishes'), ...array_filter($ruleDishKinds)], $dishKinds),
            ...array_diff($this->db->fetchFirstColumn(
                "SELECT flavour FROM cooking_ingredients WHERE flavour IS NOT NULL UNION SELECT flavour FROM cooking_dishes WHERE flavour <> ''"
            ), $flavours),
            ...array_diff($this->db->fetchFirstColumn(
                "SELECT base FROM cooking_ingredients WHERE base IS NOT NULL UNION SELECT base FROM cooking_dishes WHERE base <> ''"
            ), $this->db->fetchFirstColumn('SELECT code FROM cooking_bases')),
        ];
        if ($unknown !== []) {
            throw new InvalidArgumentException('Une liste utilise des codes qui n\'existent pas : ' . implode(', ', array_unique($unknown)) . '. Aucune modification enregistrée.');
        }
    }
}
