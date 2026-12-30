<?php

namespace App\Service\Observe;

use App\Action\Condition\ConditionObject;
use App\Action\Condition\RequiresTraitValueCondition;
use App\Entity\Action;
use App\Service\Action\ActionTargeting;
use App\Service\ActionService;
use App\Service\PlayerActionsService;
use App\Service\RaceService;
use App\Service\WarSchool\SkillPrerequisiteService;
use App\View\Action\ActionIconView;
use Classes\Player;

/**
 * The actions a character can aim at an entity, for the card's panel
 * (EntityCardView): in order, by colour, with what keeps each from working.
 * The new board brings its own, fuller version of this class.
 */
final class EntityButtons
{
    private const NEUTRAL = 'neutral';
    private const OFFENSIVE = 'offensive';

    /** The colours that frame the actions, in the panel's order. */
    private const GROUPS = [self::NEUTRAL, self::OFFENSIVE, 'curse', 'blessing', 'defensive'];

    /**
     * The viewer's actions that can be aimed at this target (reach
     * self/other, target type), in the panel's order. `refusal`: why the
     * display context keeps one out of here, the panel showing it on demand
     * only. `lacking`: what is missing to pay it. A learned skill whose
     * prerequisites are no longer met shows unusable.
     *
     * @return list<array{action: Action, usable: bool, refusal: ?string, lacking: ?string}>
     */
    public static function displayableActions(Player $viewer, Player $target): array
    {
        $actionService = new ActionService();
        $targeting = new ActionTargeting();
        $names = $viewer->get_actions();
        $actionService->preload($names);
        $types = (new PlayerActionsService())->getActionsWithType($viewer->getId());
        $prerequisites = SkillPrerequisiteService::forPlayer($viewer->getId());
        // The weapon conditions read what is in hand, known with the characteristics
        if (!isset($viewer->emplacements->main1)) {
            $viewer->get_caracs();
        }

        $shown = [];
        $answers = [];
        foreach (self::sorted($viewer, $names, $actionService) as $action) {
            if (!self::canAimAt($viewer, $target, $action, $targeting)) {
                continue;
            }
            $learned = ($types[$action->getName()] ?? '') === 'sort';
            $refusal = $targeting->displayRefusal($action, $viewer, $target, $answers);
            $shown[] = [
                'action' => $action,
                'usable' => !$learned || $prerequisites->areOwnedActionPrerequisitesMet($action),
                'refusal' => $refusal,
                'lacking' => $refusal === null ? self::lacking($viewer, $target, $action) : null,
            ];
        }

        return $shown;
    }

    /** Reach (self on oneself, target on another) and the target's category (TargetType: no barber on a palisade). */
    private static function canAimAt(Player $viewer, Player $target, Action $action, ActionTargeting $targeting): bool
    {
        $allowed = ($viewer->id == $target->id) ? $targeting->canTargetSelf($action) : $targeting->canTargetOther($action);

        return $allowed && $targeting->canTargetEntity($action, $target->data->player_type ?? 'real');
    }

    /**
     * The frame an action goes in, by the colour it wears. A spell or a
     * technique without a category is an attack; anything else without a
     * plate is a neutral gesture.
     */
    public static function group(Action $action): string
    {
        $icon = new ActionIconView();

        return $icon->hasPlate($action) ? ($icon->toneForAction($action) ?? self::OFFENSIVE) : self::NEUTRAL;
    }

    /**
     * By colour (GROUPS). In the neutral one, the race's starting actions in
     * the order of its list (editable on the Races page); in the others,
     * techniques and heals before spells, then by level and name.
     *
     * @param list<string> $names
     * @return list<Action>
     */
    private static function sorted(Player $viewer, array $names, ActionService $actionService): array
    {
        $raceData = (new RaceService())->getRaceData((string) ($viewer->data->race ?? ''));
        $starters = array_flip(is_array($raceData->actions ?? null) ? $raceData->actions : []);

        $ranked = [];
        foreach ($names as $name) {
            $action = $actionService->getActionByName($name);
            if (!$action instanceof Action) {
                continue;
            }
            $group = self::group($action);
            $ranked[] = ['action' => $action, 'rank' => [
                array_search($group, self::GROUPS, true),
                $group === self::NEUTRAL ? ($starters[$name] ?? count($starters)) : 0,
                self::shapeRank($action),
                (int) $action->getLevel(),
                (string) iconv('UTF-8', 'ASCII//TRANSLIT', $action->getDisplayName()),
            ]];
        }
        usort($ranked, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return array_column($ranked, 'action');
    }

    /** Close techniques and heals, then ranged techniques, then spells. */
    private static function shapeRank(Action $action): int
    {
        return match (true) {
            $action->getType() === 'heal' => 0,
            $action->getType() !== 'technique' => 2,
            str_starts_with((string) $action->getCategory(), 'distance') => 1,
            default => 0,
        };
    }

    /** What the viewer lacks to pay the action, as its cost condition says it; null when they can. */
    private static function lacking(Player $viewer, Player $target, Action $action): ?string
    {
        $cost = new RequiresTraitValueCondition();
        foreach ($action->getConditions() as $condition) {
            if ($condition->getConditionType() !== 'RequiresTraitValue') {
                continue;
            }
            $result = $cost->check($viewer, $target, $condition, new ConditionObject());
            if (!$result->isSuccess()) {
                return implode(', ', $result->getConditionFailureMessages() ?? []);
            }
        }

        return null;
    }
}
