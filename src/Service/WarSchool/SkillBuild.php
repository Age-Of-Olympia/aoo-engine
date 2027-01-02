<?php

namespace App\Service\WarSchool;

use App\Entity\Action;
use App\Entity\ActionPassive;
use App\Service\ActionService;
use App\Service\ActionPassiveService;
use App\Service\PlayerActionsService;
use App\Service\PlayerPassiveService;

/** Projet en mémoire. Chaque requête rejoue les choix dans leur ordre d'apprentissage. */
final class SkillBuild
{
    /** @var array<string, Action|ActionPassive> */
    private array $skills = [];
    /** @var array<string, string> */
    private array $excludedBy = [];
    private SkillPrerequisiteService $rules;

    /**
     * @param iterable<Action|ActionPassive> $skills
     * @param array<string,string> $actions
     * @param array<string,array{category:?string,level:int,innate?:bool}> $catalog
     * @param array<ActionPassive> $passives
     */
    public function __construct(
        iterable $skills,
        private array $actions,
        private array $catalog,
        private array $passives,
        private string $race,
        private int $limit,
    ) {
        foreach ($skills as $skill) {
            $this->skills[$skill->getName()] = $skill;
        }
        $this->refresh();
    }

    /** @param list<string> $trees */
    public static function forPlayer(int $id, string $race, bool $blank, array $trees): self
    {
        $active = new ActionService();
        $passive = new ActionPassiveService();
        $catalog = $active->getCatalogMeta();
        $owned = (new PlayerActionsService())->getActionsWithType($id);
        if ($blank) {
            foreach ($owned as $name => $type) {
                if ($type === 'sort' && empty($catalog[$name]['innate']) && !SkillPrerequisiteService::isInnate($name)) {
                    unset($owned[$name]);
                }
            }
        }
        $skills = [];
        foreach ($trees as $tree) {
            array_push($skills, ...$active->getActionsByCategory($tree));
            if ($tree !== 'spell') {
                array_push($skills, ...$passive->getActionPassivesByCategory($tree));
            }
        }
        return new self($skills, $owned, $catalog,
            $blank ? [] : (new PlayerPassiveService())->getLearnedPassivesByPlayerId($id),
            $race, NUMBER_MAX_COMP);
    }

    private function refresh(): void
    {
        $this->rules = SkillPrerequisiteService::fromHoldings($this->actions, $this->catalog, $this->passives, $this->limit);
        foreach ($this->skills as $name => $skill) {
            if ($this->rules->owns($name)) {
                foreach (json_decode($skill->getPrerequisites() ?? '', true)['forbidden'] ?? [] as $other) {
                    $this->excludedBy[$other] = $skill->getDisplayName();
                }
            }
        }
    }

    private function blocked(Action|ActionPassive $skill): ?string
    {
        $name = $skill->getName();
        $category = $skill->getCategory();
        $level = $skill->getLevel();
        $tree = SkillPrerequisiteService::tree($category);
        if ($this->rules->owns($name)) {
            return 'Déjà apprise';
        }
        if (SkillPrerequisiteService::isInnate($name) || !empty($this->catalog[$name]['innate'])) {
            return 'Capacité innée';
        }
        if ($skill->getRace() && $skill->getRace() !== $this->race) {
            return 'Race requise · ' . $skill->getRace();
        }
        if ($tree !== 'spell' && $this->rules->isFull()) {
            return 'Limite de compétences atteinte';
        }
        if (isset($this->excludedBy[$name])) {
            return 'Incompatible avec ' . $this->excludedBy[$name];
        }
        if ($this->rules->isSkillUsable($category, $level, $skill->getPrerequisites())) {
            return null;
        }
        if (!$this->rules->isLevelOpen($category, $level)) {
            if ($tree === 'spell') {
                return "Il faut un emplacement libre de niveau $level en Magie.";
            }
            if ($tree !== null) {
                for ($i = 1; $i < $level; ++$i) {
                    $missing = SkillPrerequisiteService::requiredPerLevel($tree) - $this->rules->treeCountAt($tree, $i);
                    if ($missing > 0) {
                        return $missing === 1 ? "Il manque 1 compétence de niveau $i." : "Il manque $missing compétences de niveau $i.";
                    }
                }
            }
            return 'Un autre arbre principal est déjà au niveau 4.';
        }
        $requirements = json_decode($skill->getPrerequisites() ?? '', true);
        foreach (['need' => 'Requiert ', 'forbidden' => 'Incompatible avec '] as $key => $label) {
            foreach ($requirements[$key] ?? [] as $other) {
                if ($this->rules->owns($other) !== ($key === 'need')) {
                    return $label . (isset($this->skills[$other]) ? $this->skills[$other]->getDisplayName() : $other);
                }
            }
        }
        return 'Prérequis manquants';
    }

    /**
     * @param list<string> $priorities
     * @param list<string> $trees
     * @return array<string,mixed>
     */
    public function simulateProfile(array $priorities, array $trees): array
    {
        // Prefer the profile's skills, then its trees, then defensive options.
        $order = array_flip(array_unique($priorities));
        $trees = array_values(array_unique([...$trees, 'survival', 'stealth', 'spell']));
        $rank = [];
        foreach ($this->skills as $name => $skill) {
            $tree = SkillPrerequisiteService::tree($skill->getCategory());
            $index = array_search($tree, $trees, true);
            if ($index !== false) {
                $rank[$name] = isset($order[$name])
                    ? [-1, $order[$name], $name]
                    : [$index, -$skill->getLevel(), $name];
            }
        }
        asort($rank);
        $choices = [];
        // Each acquisition may unlock an earlier priority, including a spell.
        while ($rank) {
            foreach ($rank as $name => $_) {
                if ($this->blocked($this->skills[$name]) === null) {
                    $this->learn($this->skills[$name]);
                    $choices[] = $name;
                    unset($rank[$name]);
                    continue 2;
                }
            }
            break;
        }
        return $this->snapshot($choices, []);
    }

    private function learn(Action|ActionPassive $skill): void
    {
        if ($skill instanceof ActionPassive) {
            $this->passives[] = $skill;
        } else {
            $this->actions[$skill->getName()] = 'sort';
        }
        $this->refresh();
    }

    /** @param list<mixed> $choices
     *  @return array<string,mixed>
     */
    public function simulate(array $choices): array
    {
        $accepted = $removed = [];
        foreach ($choices as $name) {
            if (!is_string($name) || !isset($this->skills[$name])) {
                continue;
            }
            $skill = $this->skills[$name];
            if ($this->blocked($skill) !== null) {
                $removed[] = $skill->getDisplayName();
                continue;
            }
            $this->learn($skill);
            $accepted[] = $name;
        }
        return $this->snapshot($accepted, $removed);
    }

    /** @param list<string> $accepted
     *  @param list<string> $removed
     *  @return array<string,mixed>
     */
    private function snapshot(array $accepted, array $removed): array
    {
        $items = $slots = [];
        foreach ($this->skills as $name => $skill) {
            $level = $skill->getLevel();
            $tree = SkillPrerequisiteService::tree($skill->getCategory());
            if ($tree === 'spell' || $this->rules->spellSlotsAt($level) > 0) {
                $slots[$level] = $this->rules->spellCountAt($level) . '/' . $this->rules->spellSlotsAt($level);
            }
            $items[] = [
                'name' => $name, 'label' => $skill->getDisplayName(), 'tree' => $tree,
                'level' => $level, 'text' => $skill->getText(),
                'kind' => $tree === 'spell' ? 'Sort' : ($skill instanceof ActionPassive ? 'Passif' : 'Actif'),
                'owned' => $this->rules->owns($name), 'reason' => $this->blocked($skill),
            ];
        }
        ksort($slots);
        return ['choices' => $accepted, 'removed' => $removed, 'items' => $items, 'slots' => $slots,
            'count' => $this->rules->capCount(), 'limit' => $this->limit];
    }
}
