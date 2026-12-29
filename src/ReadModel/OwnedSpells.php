<?php

namespace App\ReadModel;

use App\Entity\Action;
use App\Service\ActionService;
use App\Service\EffectService;
use App\Service\OutcomeInstructionService;
use App\Service\WarSchool\SkillPrerequisiteService;
use App\View\Action\ActionCostView;
use App\View\Action\ActionIconView;
use App\View\Action\RulesTextView;
use Classes\Player;

/**
 * The spells and techniques a character owns, and its passives, as rows:
 * the game's panel prints them (scripts/upgrades/spells.php), the new
 * board draws them (api/board/spells.php). The rich cells (cost, icon,
 * description) are the game's markup; the new board receives them as
 * HtmlTree.
 *
 * @phpstan-type SpellRow array{name: string, broken: bool, label: string, image: string, icon: string, cost: string,
 *     tone: ?string, bonus: string, toHit: string, durations: list<string>, effect: string, type: string, level: int, usable: bool, grantedBy: ?string, innate: bool}
 * @phpstan-type PassiveRow array{name: string, label: string, image: string, text: string, category: string, level: string, usable: bool}
 */
final class OwnedSpells
{
    /**
     * What the screen shows: the skills learned against the cap, the spells
     * owned (learned, then lent by a worn item) and the learned passives.
     *
     * @return array{learned: int, max: int, spells: list<SpellRow>, passives: list<PassiveRow>}
     */
    public static function data(Player $player): array
    {
        $prerequisites = SkillPrerequisiteService::forPlayer($player->getId());
        $learned = $player->get_spells();
        // Lent by a worn item (items.spell): listed, but neither counted in the cap nor forgettable
        $granted = array_diff_key($player->get_item_granted_spells(), array_flip($learned));
        $actions = new ActionService();
        $rows = new self($actions, new ActionCostView($actions), new EffectService());
        $spells = [];
        foreach (array_merge($learned, array_keys($granted)) as $name) {
            $spells[] = $rows->spellRow($name, $granted[$name] ?? null, $learned, $prerequisites);
        }
        $passives = [];
        foreach ($player->playerPassiveService->getLearnedPassivesByPlayerId($player->id) as $passive) {
            $passives[] = [
                'name' => (string) $passive->getName(),
                'label' => (string) $passive->getDisplayName(),
                'image' => self::image('img/passives/' . $passive->getName() . '.jpeg'),
                'text' => $rows->rulesText->render((string) $passive->getText()),
                'category' => (string) $passive->getCategoryRender(),
                'level' => (string) $passive->getLevel(),
                'usable' => $prerequisites->areOwnedPassivePrerequisitesMet($passive),
            ];
        }

        return ['learned' => $prerequisites->capCount(), 'max' => NUMBER_MAX_COMP, 'spells' => $spells, 'passives' => $passives];
    }

    private function __construct(
        private readonly ActionService $actions,
        private readonly ActionCostView $costs,
        private readonly EffectService $effects,
        private readonly RulesTextView $rulesText = new RulesTextView(),
        private readonly ActionIconView $icons = new ActionIconView(),
        private readonly OutcomeInstructionService $instructions = new OutcomeInstructionService(),
    ) {
    }

    private static function image(string $path): string
    {
        return file_exists($path) ? $path : 'img/spells/todo.jpeg';
    }

    /**
     * @param list<string> $learned
     * @return SpellRow
     */
    private function spellRow(string $name, ?string $grantedBy, array $learned, SkillPrerequisiteService $prerequisites): array
    {
        $spell = $this->actions->getActionByName($name);
        if ($spell === null) {
            return ['name' => $name, 'broken' => true, 'label' => $name, 'image' => '', 'icon' => '', 'cost' => '',
                'tone' => null, 'bonus' => '', 'toHit' => '', 'durations' => [], 'effect' => '',
                'type' => '', 'level' => 0, 'usable' => false, 'grantedBy' => $grantedBy, 'innate' => false];
        }
        $outcomes = $spell->getOnSuccessOutcomes();
        $effect = $this->rulesText->render($spell->getText());
        $applied = $this->appliedEffects($outcomes);
        $badges = $this->effectBadges($applied);
        if ($badges !== []) {
            $effect .= '<br />' . implode(' ; ', $badges);
        }

        return [
            'name' => $name,
            'broken' => false,
            'label' => (string) $spell->getDisplayName(),
            'image' => self::image('img/spells/' . $name . '.jpeg'),
            'icon' => $this->icons->forAction($spell, 'span'),
            'cost' => $this->costs->forAction($spell),
            'tone' => ActionIcon::tone($spell),
            'bonus' => self::bonus($this->bonusValue($outcomes[0] ?? null)),
            'toHit' => self::toHit($spell),
            'durations' => $this->durations($applied),
            'effect' => $effect,
            // heal, buff and spell are spells; only 'technique' is a technique (#287)
            'type' => in_array($spell->getType(), ['spell', 'heal', 'buff'], true) ? 'Sort' : 'Technique',
            'level' => (int) $spell->getLevel(),
            'usable' => $grantedBy !== null || !in_array($name, $learned, true) || $prerequisites->areOwnedActionPrerequisitesMet($spell),
            'grantedBy' => $grantedBy,
            'innate' => in_array($name, SkillPrerequisiteService::INNATE_SPELLS, true),
        ];
    }

    /** The damage or healing bonus of the first success outcome, as its instruction stores it. */
    private function bonusValue(?object $outcome): mixed
    {
        if ($outcome === null) {
            return '';
        }
        $read = function (string $type, string $key) use ($outcome): mixed {
            $found = $this->instructions->getOutcomeInstructionByTypeByOutcome($type, $outcome->getId());

            return $found === [] ? '' : ($found[0]->getParameters()[$key] ?? '');
        };
        $heal = $read('HealingOutcomeInstruction', 'bonusHealingTrait');

        return $heal !== '' ? $heal : $read('LifeLossOutcomeInstruction', 'bonusDamagesTrait');
    }

    /** A whole number (+4, -3), a bare carac ("pui": +PUI) or [carac, divisor] (["pui", 3]: +PUI/3). */
    private static function bonus(mixed $value): string
    {
        if ($value === '' || $value === null) {
            return '';
        }
        if (is_array($value)) {
            return '+' . strtoupper((string) $value[0]) . (isset($value[1]) ? '/' . $value[1] : '');
        }
        if (is_numeric($value)) {
            return $value < 0 ? (string) (int) $value : '+' . (int) $value;
        }

        return '+' . strtoupper((string) $value);
    }

    /** The bonus to the attacker's roll, signed: the first condition carrying one, else what the text says (« +2 pour toucher »). */
    private static function toHit(Action $spell): string
    {
        $bonus = null;
        foreach ($spell->getConditions() as $condition) {
            $bonus ??= $condition->getParameters()['actorRollBonus'] ?? null;
        }
        if ($bonus === null && preg_match('/([+-]\s*\d+)\s*(?:(?:pour|à|au)\s+)?toucher\b/iu', (string) $spell->getText(), $matches) === 1) {
            $bonus = preg_replace('/\s+/', '', $matches[1]);
        }

        return (int) $bonus === 0 ? '' : sprintf('%+d', (int) $bonus);
    }

    /**
     * How long the effects last: one line when they all last the same,
     * else one per effect and duration, named.
     *
     * @param list<array{name: string, parameters: array<string, mixed>}> $applied
     * @return list<string>
     */
    private function durations(array $applied): array
    {
        $lines = [];
        $distinct = [];
        foreach ($applied as ['name' => $name, 'parameters' => $parameters]) {
            $duration = self::duration((int) ($parameters['duration'] ?? 1), (bool) ($parameters['degressive'] ?? false));
            $distinct[$duration] = $duration;
            $lines[$name . ' ' . $duration] = $this->effects->getLabel($name) . ' : ' . $duration;
        }

        return array_values(count($distinct) > 1 ? $lines : $distinct);
    }

    private static function duration(int $turns, bool $degressive): string
    {
        return match (true) {
            $turns === 0 => 'Tour courant',
            $turns < 0 => 'Sans limite',
            default => $turns . ' activation' . ($turns === 1 ? '' : 's'),
        } . ($degressive ? ' (Dégressif)' : '');
    }

    /**
     * The effects the spell lays (ApplyStatus instructions), known to the
     * catalogue.
     *
     * @param iterable<object> $outcomes
     * @return list<array{name: string, parameters: array<string, mixed>}>
     */
    private function appliedEffects(iterable $outcomes): array
    {
        $applied = [];
        foreach ($outcomes as $outcome) {
            foreach ($this->instructions->getOutcomeInstructionByTypeByOutcome('ApplyStatusOutcomeInstruction', $outcome->getId()) as $status) {
                $parameters = $status->getParameters();
                // The recent form {"effect":"x","apply":true} and the legacy one {"x":true}
                $name = array_key_exists('effect', $parameters) ? (string) $parameters['effect'] : (string) array_key_first($parameters);
                $apply = filter_var(array_key_exists('effect', $parameters) ? ($parameters['apply'] ?? true) : ($parameters[$name] ?? true), FILTER_VALIDATE_BOOLEAN);
                if ($apply && $name !== '' && $this->effects->exists($name)) {
                    $applied[] = ['name' => $name, 'parameters' => $parameters];
                }
            }
        }

        return $applied;
    }

    /**
     * Each effect laid, once: icon, label, value, and the description in
     * the tooltip.
     *
     * @param list<array{name: string, parameters: array<string, mixed>}> $applied
     * @return list<string>
     */
    private function effectBadges(array $applied): array
    {
        $badges = [];
        foreach ($applied as ['name' => $name, 'parameters' => $parameters]) {
            $badges[$name] ??= $this->badge($name, $parameters);
        }

        return array_values($badges);
    }

    /**
     * One effect: its label titles the badge, the tooltip adds the
     * description. Its value as the run applies it: '+' when the effect
     * stacks, 'x' otherwise; a list of numbers is a random range.
     *
     * @param array<string, mixed> $parameters
     */
    private function badge(string $name, array $parameters): string
    {
        $label = $this->effects->getLabel($name);
        $description = $this->effects->getEffectByName($name)?->getDescription() ?? '';
        $tooltip = $description !== '' ? $label . ' : ' . $description : $label;
        $value = $parameters['value'] ?? 1;
        $prefix = filter_var($parameters['stackable'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '+' : 'x';
        $suffix = '';
        if (is_numeric($value)) {
            $suffix = ' (' . $prefix . $value . ')';
        } elseif (is_array($value) && $value !== [] && count(array_filter($value, 'is_numeric')) === count($value)) {
            $suffix = ' (' . $prefix . implode('-', $value) . ')';
        }

        /* The tooltip sits on the outer span (its bubble may wrap), the
         * icon and name on an inner one that does not */
        return '<span flow="up" tooltip="' . htmlspecialchars($tooltip, ENT_QUOTES) . '" style="text-decoration:none;cursor:help;">'
            . '<span style="white-space:nowrap;"><span class="ra ' . $this->effects->getIcon($name) . '"></span> ' . htmlspecialchars($label) . $suffix . '</span>'
            . '</span>';
    }
}
