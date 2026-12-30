<?php

namespace App\Service\Action;

use App\Entity\Action;
use App\Enum\OutcomeTarget;

/**
 * Single source of truth for an action's targeting scope — who it can be used
 * on: only the actor (SELF), only another player (TARGET), both (BOTH), or
 * NONE (not usable on anyone via the observe panel).
 *
 * There is no stored scope column; the rule is derived from who receives the
 * SUCCESS outcomes ({@see \App\Enum\OutcomeTarget}):
 *   - only the actor: SELF;
 *   - the target, for a buff or a heal: BOTH, unless a condition rules the
 *     actor out (a minimum distance, structures only);
 *   - the target, for anything else: TARGET.
 * Failure outcomes are ignored: a jump attack that hurts the caster
 * only when it MISSES is still a target action. An action with no success
 * outcomes (and not a buff) is NONE — it surfaces no button (e.g. a technique /
 * spell-modifier that only tweaks a later attack), so it must not appear on a
 * target.
 *
 * Extracted so observe.php and the simulator agree on who an action targets
 * instead of each re-deriving it.
 */
final class ActionTargeting
{
    public const SELF = 'self';
    public const TARGET = 'target';
    public const BOTH = 'both';
    public const NONE = 'none';

    public function scopeOf(Action $action): string
    {
        $hasSelf = false;
        foreach ($action->getOutcomes() as $outcome) {
            // Only success outcomes say who the action is aimed at. A failure
            // outcome that lands on the caster (e.g. self-damage on a missed jump
            // attack) must not make the action usable on yourself.
            if (!$outcome->getTrigger()->matches(true)) {
                continue;
            }
            if ($outcome->getApplyTo() === OutcomeTarget::Target) {
                return $this->supportsItsCaster($action) ? self::BOTH : self::TARGET;
            }
            $hasSelf = true;
        }

        if ($hasSelf) {
            return self::SELF;
        }

        // No success outcomes: a buff (heal included) with none still acts on the
        // caster; anything else is a no-target modifier (no observe button).
        return (new ActionTypeRegistry())->isA($action, 'buff') ? self::SELF : self::NONE;
    }

    /** A buff or a heal whose conditions let its caster be the target. */
    private function supportsItsCaster(Action $action): bool
    {
        if (!(new ActionTypeRegistry())->isA($action, 'buff') || !$this->canTargetEntity($action, null)) {
            return false;
        }

        foreach ($action->getConditions() as $condition) {
            if ($condition->getConditionType() === 'RequiresDistance' && (int) ($condition->getParameters()['min'] ?? 0) > 0) {
                return false;
            }
        }

        return true;
    }

    /** True when the action can be used on the actor themselves. */
    public function canTargetSelf(Action $action): bool
    {
        $scope = $this->scopeOf($action);

        return $scope === self::SELF || $scope === self::BOTH;
    }

    /** True when the action can be used on another player. */
    public function canTargetOther(Action $action): bool
    {
        $scope = $this->scopeOf($action);

        return $scope === self::TARGET || $scope === self::BOTH;
    }

    /**
     * True when the action may target THIS entity, mirroring what
     * TargetTypeCondition will decide at execution time: an action WITHOUT a
     * TargetType condition is unrestricted (legacy behavior), one WITH it only
     * reaches what it declares. Lets observe.php hide the Barbier button on a
     * palissade instead of showing a button that can only block.
     *
     * Pass the DISCRIMINATOR, not the branch: declarations name families too,
     * and narrowing to `structure` here would show buttons the execution
     * refuses.
     *
     * @param ?string $playerType the target's players.player_type (null = legacy)
     */
    public function canTargetEntity(Action $action, ?string $playerType): bool
    {
        foreach ($action->getConditions() as $condition) {
            if ($condition->getConditionType() !== 'TargetType') {
                continue;
            }

            $params = $condition->getParameters();
            $allowed = is_array($params['allowed'] ?? null) ? $params['allowed'] : [];

            // self / none are no entity kind: the scope filter already
            // settled who the action reaches.
            if (array_intersect($allowed, [
                \App\Action\Condition\TargetTypeCondition::KIND_SELF,
                \App\Action\Condition\TargetTypeCondition::KIND_NONE,
            ]) !== []) {
                return true;
            }

            return \App\Action\Condition\TargetTypeCondition::reaches($playerType, $allowed);
        }

        // Sans condition TargetType : PERSONNAGES seulement — le défaut
        // sûr. Une action voulant viser les structures le déclare
        // (['character','structure']), comme melee/distance au backfill.
        return \App\Enum\EntityCategory::fromPlayerType($playerType) === \App\Enum\EntityCategory::Character;
    }

    /**
     * Contexte d'affichage : les conditions marquées display_context au
     * workbench sont évaluées AU RENDU du panneau — le bouton n'apparaît
     * que si elles passent (ex. RequiresDistance contextuelle = bouton
     * visible seulement à portée). Les autres conditions restent des
     * refus à l'exécution, comme avant.
     *
     * En cas d'erreur d'évaluation, on AFFICHE (fail open) : un bouton
     * de trop est refusé par l'exécuteur, un bouton manquant est un
     * gameplay cassé silencieusement.
     */
    public function matchesDisplayContext(
        Action $action,
        \App\Interface\ActorInterface $actor,
        ?\App\Interface\ActorInterface $target
    ): bool {
        $answers = [];

        return $this->displayRefusal($action, $actor, $target, $answers) === null;
    }

    /**
     * Why the display context hides the action on this target, in the
     * refusing condition's own words; null when it shows.
     *
     * @param array<string, ?string> $answers what each condition already answered for this
     *        actor and target: most actions share the same few, each a query
     */
    public function displayRefusal(
        Action $action,
        \App\Interface\ActorInterface $actor,
        ?\App\Interface\ActorInterface $target,
        array &$answers
    ): ?string {
        $registry = new \App\Action\Condition\ConditionRegistry();

        foreach ($action->getConditions() as $condition) {
            if (!$condition->isDisplayContext()) {
                continue;
            }

            $asked = $condition->getConditionType() . json_encode($condition->getParameters());
            if (array_key_exists($asked, $answers)) {
                if ($answers[$asked] !== null) {
                    return $answers[$asked];
                }
                continue;
            }

            $impl = $registry->getCondition($condition->getConditionType());
            if ($impl === null) {
                continue;
            }

            try {
                $result = $impl->check($actor, $target, $condition, new \App\Action\Condition\ConditionObject());
            } catch (\Throwable $e) {
                error_log('[ActionTargeting] display context eval failed for '
                    . $action->getName() . '/' . $condition->getConditionType() . ': ' . $e->getMessage());
                continue;
            }

            $answers[$asked] = $result->isSuccess() ? null : implode(' ', $result->getConditionFailureMessages() ?? []);
            if ($answers[$asked] !== null) {
                return $answers[$asked];
            }
        }

        return null;
    }

    /** Friendly French label for the config UI. */
    public function label(Action $action): string
    {
        return match ($this->scopeOf($action)) {
            self::SELF => 'sur soi',
            self::TARGET => 'sur une cible',
            self::BOTH => 'sur soi ou une cible',
            default => 'sans cible',
        };
    }
}
