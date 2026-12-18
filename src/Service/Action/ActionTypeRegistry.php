<?php

namespace App\Service\Action;

use App\Entity\Action;
use App\Factory\EntityManagerFactory;
use ReflectionClass;

/**
 * The action types: key, parent, label and flags come from the action_types
 * table. Only the key => class map Doctrine instantiates still comes from the
 * classes (ActionTypeDiscovery).
 */
final class ActionTypeRegistry
{
    /** @var array<string, array{parent_key: ?string, label: string, is_abstract: bool, anti_berserk: bool, hide_on_success: bool}>|null */
    private static ?array $rows = null;

    /**
     * Every type key => label, grouping types ("attack") included.
     *
     * @return array<string, string>
     */
    public function assignableTypes(): array
    {
        return array_map(static fn (array $row): string => $row['label'], self::rows());
    }

    /**
     * The types an action can be created as or switched to: the map without
     * its abstract grouping classes ("attack"), which have no rows.
     *
     * @return array<string, class-string>
     */
    public function concreteTypes(): array
    {
        return self::concreteOnly($this->typeMap());
    }

    /**
     * The same rule on any key => class map, e.g. the one an EntityManager
     * reports for the Action metadata.
     *
     * @param array<string, class-string> $map
     * @return array<string, class-string>
     */
    public static function concreteOnly(array $map): array
    {
        return array_filter($map, static fn (string $class): bool => (new ReflectionClass($class))->isInstantiable());
    }

    /**
     * Type keys in an action's class ancestry (closest first), filtered to the
     * assignable set — e.g. a MeleeAction resolves to ['melee', 'attack'].
     *
     * @return array<int, string>
     */
    public function typeKeysForAction(Action $action): array
    {
        return $this->ancestryForTypeKey(ActionTypeDiscovery::typeOf($action));
    }

    /** Whether $action is of type $typeKey or of a type under it. */
    public function isA(Action $action, string $typeKey): bool
    {
        return in_array($typeKey, $this->typeKeysForAction($action), true);
    }

    /**
     * $typeKey and every type under it.
     *
     * @return list<string>
     */
    public function withDescendants(string $typeKey): array
    {
        return array_values(array_filter(
            array_keys(self::rows()),
            fn (string $key): bool => in_array($typeKey, $this->ancestryForTypeKey($key), true)
        ));
    }

    /**
     * The type-key ancestry of a type key (closest first, including the key
     * itself) — e.g. "spell" resolves to ['spell', 'technique', 'attack']. Same
     * chain typeKeysForAction returns, but resolved from a type key (so the
     * type-defaults editors can show what a type inherits).
     *
     * @return array<int, string>
     */
    public function ancestryForTypeKey(string $typeKey): array
    {
        $rows = self::rows();
        $keys = [];
        for ($key = $typeKey; isset($rows[$key]) && !in_array($key, $keys, true); $key = $rows[$key]['parent_key']) {
            $keys[] = $key;
        }

        return $keys;
    }

    /** Whether $typeKey or a type above it sets $flag (anti_berserk, hide_on_success). */
    public function hasFlag(string $typeKey, string $flag): bool
    {
        $rows = self::rows();
        foreach ($this->ancestryForTypeKey($typeKey) as $key) {
            if ($rows[$key][$flag]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each type key mapped to its position in the {@see tree()} depth-first order
     * — i.e. the order the "Types d'action" rail displays them. Lets a flat action
     * list be sorted to match the tree (attack family first, then heal, …).
     *
     * @return array<string, int>
     */
    public function typeOrderIndex(): array
    {
        $order = [];
        $this->flattenOrder($this->tree(), $order);

        return $order;
    }

    /**
     * @param array<int, ActionTypeNode> $nodes
     * @param array<string, int>         $order
     */
    private function flattenOrder(array $nodes, array &$order): void
    {
        foreach ($nodes as $node) {
            $order[$node->key] = count($order);
            $this->flattenOrder($node->children, $order);
        }
    }

    public function classForTypeKey(string $key): ?string
    {
        return $this->typeMap()[$key] ?? null;
    }

    /**
     * The type hierarchy as a tree of {@see ActionTypeNode} (attack →
     * melee/distance/technique → …). Roots are the types without a parent.
     * Children are sorted by key so the rendering is deterministic.
     *
     * @return array<int, ActionTypeNode>
     */
    public function tree(): array
    {
        /** @var array<string, list<string>> $childrenByParent keyed by parent type key ('' = root) */
        $childrenByParent = [];
        foreach (self::rows() as $key => $row) {
            $childrenByParent[$row['parent_key'] ?? ''][] = $key;
        }

        return $this->buildNodes($childrenByParent, '');
    }

    /**
     * @param array<string, list<string>> $childrenByParent
     * @return array<int, ActionTypeNode>
     */
    private function buildNodes(array $childrenByParent, string $parentKey): array
    {
        $rows = self::rows();
        $nodes = [];
        foreach ($childrenByParent[$parentKey] ?? [] as $key) {
            $nodes[] = new ActionTypeNode(
                $key,
                $rows[$key]['label'],
                $rows[$key]['is_abstract'],
                $this->buildNodes($childrenByParent, $key),
            );
        }

        return $nodes;
    }

    /**
     * The action_types rows by key, in key order. Kept for the process: the
     * table only changes through migrations.
     *
     * @return array<string, array{parent_key: ?string, label: string, is_abstract: bool, anti_berserk: bool, hide_on_success: bool}>
     */
    private static function rows(): array
    {
        if (self::$rows !== null) {
            return self::$rows;
        }
        $rows = [];
        $result = EntityManagerFactory::getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT type_key, parent_key, label, is_abstract, anti_berserk, hide_on_success FROM action_types ORDER BY type_key'
        );
        foreach ($result as $row) {
            $rows[(string) $row['type_key']] = [
                'parent_key' => $row['parent_key'] === null ? null : (string) $row['parent_key'],
                'label' => (string) $row['label'],
                'is_abstract' => (bool) $row['is_abstract'],
                'anti_berserk' => (bool) $row['anti_berserk'],
                'hide_on_success' => (bool) $row['hide_on_success'],
            ];
        }

        return self::$rows = $rows;
    }

    /**
     * @return array<string, class-string>
     */
    private function typeMap(): array
    {
        return ActionTypeDiscovery::typeMap(Action::class);
    }
}
