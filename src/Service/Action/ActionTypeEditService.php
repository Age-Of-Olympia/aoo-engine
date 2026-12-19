<?php

namespace App\Service\Action;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * Creates and edits the action_types rows from the admin. The key never
 * changes once created: actions and the per-type defaults point at it, and
 * the code tests some keys by name (attack, buff, spell...).
 */
final class ActionTypeEditService
{
    private Connection $connection;
    private ActionTypeRegistry $registry;

    public function __construct(?Connection $connection = null, ?ActionTypeRegistry $registry = null)
    {
        $this->connection = $connection ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->registry = $registry ?? new ActionTypeRegistry();
    }

    public function create(string $key, string $label, ?string $parentKey): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,49}$/', $key) !== 1) {
            throw new InvalidArgumentException('La clé prend de 2 à 50 caractères : des minuscules sans accent, des chiffres ou _.');
        }
        if ($this->exists($key)) {
            throw new InvalidArgumentException('Le type ' . $key . ' existe déjà.');
        }
        $this->checkParent($key, $parentKey);

        $this->connection->insert('action_types', [
            'type_key' => $key,
            'parent_key' => $parentKey,
            'label' => $this->checkedLabel($label),
        ]);
        ActionTypeRegistry::forget();
    }

    public function save(string $key, string $label, ?string $parentKey, bool $abstract, bool $antiBerserk, bool $hideOnSuccess): void
    {
        if (!$this->exists($key)) {
            throw new InvalidArgumentException('Le type ' . $key . ' n\'existe pas.');
        }
        $this->checkParent($key, $parentKey);
        if ($abstract) {
            $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM actions WHERE type = ?', [$key]);
            if ($count > 0) {
                throw new InvalidArgumentException($count . ' actions ont ce type : il ne peut pas devenir un type de regroupement.');
            }
        }

        $this->connection->update('action_types', [
            'label' => $this->checkedLabel($label),
            'parent_key' => $parentKey,
            'is_abstract' => (int) $abstract,
            'anti_berserk' => (int) $antiBerserk,
            'hide_on_success' => (int) $hideOnSuccess,
        ], ['type_key' => $key]);
        ActionTypeRegistry::forget();
    }

    private function exists(string $key): bool
    {
        return isset($this->registry->assignableTypes()[$key]);
    }

    private function checkParent(string $key, ?string $parentKey): void
    {
        if ($parentKey === null) {
            return;
        }
        if (!$this->exists($parentKey)) {
            throw new InvalidArgumentException('Le type parent ' . $parentKey . ' n\'existe pas.');
        }
        // A parent below the type itself would close a loop in the tree.
        if (in_array($key, $this->registry->ancestryForTypeKey($parentKey), true)) {
            throw new InvalidArgumentException('Le type ' . $parentKey . ' est déjà sous ' . $key . ' : il ne peut pas être son parent.');
        }
    }

    private function checkedLabel(string $label): string
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 100) {
            throw new InvalidArgumentException('Le nom du type prend de 1 à 100 caractères.');
        }

        return $label;
    }
}
