<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * Which biome type each ground, element, tree or background image stands
 * for (biome_auto_rules), for every plan or as an exception of one.
 *
 * @phpstan-type Rule array{type: ?int, trees: bool}
 */
final class BiomeAutoRulesService
{
    public const KINDS = ['ground' => 'Sols', 'element' => 'Éléments', 'tree' => 'Arbres', 'background' => 'Images de fond'];

    /** The plan of the rules common to all */
    public const EVERY_PLAN = '';

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The rules of a plan, its exceptions over the common ones. A
     * background image without a rule follows the ground of the same name.
     *
     * @return array<string, array<string, Rule>> kind => name => rule
     */
    public function of(string $plan): array
    {
        $rules = array_fill_keys(array_keys(self::KINDS), []);
        foreach ([self::EVERY_PLAN, $plan] as $scope) {
            foreach ($this->savedFor($scope) as $kind => $named) {
                $rules[$kind] = $named + $rules[$kind];
            }
        }
        $rules['background'] += $rules['ground'];

        return $rules;
    }

    /** @return array<string, array<string, Rule>> kind => name => rule, as saved for that plan alone */
    public function savedFor(string $plan): array
    {
        $rules = [];
        foreach ($this->db->fetchAllAssociative('SELECT kind, name, biome_type_id, follows_trees FROM biome_auto_rules WHERE plan = ?', [$plan]) as $row) {
            $rules[(string) $row['kind']][(string) $row['name']] = [
                'type' => $row['biome_type_id'] === null ? null : (int) $row['biome_type_id'],
                'trees' => (bool) $row['follows_trees'],
            ];
        }

        return $rules;
    }

    /**
     * What a plan shows on its surface, or all plans: what there is to give a type to.
     *
     * @return array<string, array<string, int>> kind => name => cells (plans for a background)
     */
    public function used(string $plan = self::EVERY_PLAN): array
    {
        $onPlan = $plan === self::EVERY_PLAN ? '' : ' AND c.plan = :plan';
        $params = $plan === self::EVERY_PLAN ? [] : ['plan' => $plan];
        $count = fn (string $sql): array => array_map('intval', $this->db->fetchAllKeyValue($sql, $params));

        return [
            'ground' => $count('SELECT ' . GroundBlendService::GROUND . ', COUNT(*) FROM map_tiles t JOIN coords c ON c.id = t.coords_id ' . GroundBlendService::JOIN
                . " WHERE c.z = 0 AND t.foreground = 0 AND " . GroundBlendService::GROUND . " NOT IN ('') AND " . GroundBlendService::GROUND . " NOT LIKE 'trans\\_%'{$onPlan} GROUP BY 1 ORDER BY 2 DESC"),
            'element' => $count("SELECT e.name, COUNT(*) FROM map_elements e JOIN coords c ON c.id = e.coords_id WHERE c.z = 0{$onPlan} GROUP BY e.name ORDER BY 2 DESC"),
            'tree' => $count("SELECT p.race, COUNT(*) FROM players p JOIN coords c ON c.id = p.coords_id WHERE p.player_type = 'resource' AND c.z = 0{$onPlan} GROUP BY p.race ORDER BY 2 DESC"),
            'background' => $count('SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(c.bg, \'/\', -1), \'.\', 1), COUNT(*) FROM plans c WHERE c.bg IS NOT NULL'
                . str_replace('c.plan', 'c.slug', $onPlan) . ' GROUP BY 1 ORDER BY 2 DESC'),
        ];
    }

    /**
     * Replaces the rules of one scope.
     *
     * @param array<string, array<string, array{type: ?int, trees: bool}>> $rules kind => name => rule; absent: no rule
     */
    public function save(string $plan, array $rules): void
    {
        $types = array_flip($this->db->fetchFirstColumn('SELECT id FROM biome_types'));
        $this->db->transactional(function (Connection $db) use ($plan, $rules, $types): void {
            $db->delete('biome_auto_rules', ['plan' => $plan]);
            foreach ($rules as $kind => $named) {
                if (!isset(self::KINDS[$kind])) {
                    throw new InvalidArgumentException('Règle inconnue : ' . $kind . '.');
                }
                foreach ($named as $name => $rule) {
                    if ($rule['type'] !== null && !isset($types[$rule['type']])) {
                        throw new InvalidArgumentException('Type de biome inconnu pour ' . $name . '.');
                    }
                    $db->insert('biome_auto_rules', [
                        'plan' => $plan,
                        'kind' => $kind,
                        'name' => (string) $name,
                        'biome_type_id' => $rule['type'],
                        'follows_trees' => (int) $rule['trees'],
                    ]);
                }
            }
        });
    }
}
