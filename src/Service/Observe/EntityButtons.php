<?php

namespace App\Service\Observe;

use App\Action\Condition\ConditionObject;
use App\Action\Condition\RequiresTraitValueCondition;
use App\Entity\Action;
use App\Entity\BuildingDetails;
use App\ReadModel\ActionIcon;
use App\Service\Action\ActionTargeting;
use App\Service\ActionService;
use App\Service\BuildingService;
use App\Service\ContainerService;
use App\Service\CookingService;
use App\Service\DialogService;
use App\Service\EntityVisibility;
use App\Service\LockService;
use App\Service\PlayerActionsService;
use App\Service\PlayerExchangeService;
use App\Service\RaceService;
use App\Service\WarSchool\SkillPrerequisiteService;
use Classes\Player;
use Classes\View;

/**
 * What a character can do with an entity they look at, as data: their
 * actions on it, and the screens it leads to (Missive, counters, Ouvrir,
 * Lire / Parler). The current board's card (EntityCardView) and the new
 * board's panel both read it, so the two never disagree.
 */
final class EntityButtons
{
    private const NEUTRAL = 'neutral';
    private const OFFENSIVE = 'offensive';

    /** The colours that frame the actions, in the panel's order. */
    private const GROUPS = [self::NEUTRAL, self::OFFENSIVE, 'curse', 'blessing', 'defensive'];

    /**
     * The viewer's actions shown on this target, as buttons. `donner` leads
     * to the exchange screen instead of running.
     *
     * @return list<array{name: string, label: string, icon: string, iconColor: ?string, incoming: bool, costs: list<string>, usable: bool, askText: ?array{label: string, default: string}, url: ?string, group: string, refusal: ?string, lacking: ?string}>
     */
    public static function actions(Player $viewer, Player $target): array
    {
        $actionService = new ActionService();

        return array_map(
            static fn (array $shown): array => [
                ...self::button($viewer, $target, $shown['action'], $actionService, $shown['usable'], $shown['refusal'] === null),
                'group' => self::group($shown['action']),
                'refusal' => $shown['refusal'],
                'lacking' => $shown['lacking'],
            ],
            self::displayableActions($viewer, $target)
        );
    }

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

    /**
     * A letter to the target, when the viewer may write to them: shown
     * before the actions.
     *
     * @return array{label: string, icon: string, url: ?string, title: ?string}|null
     */
    public static function missive(Player $viewer, Player $target): ?array
    {
        return $viewer->check_missive_permission($target)
            ? self::link('Missive', 'ra-quill-ink', 'forum.php?newTopic=Missives&targetId=' . $target->id)
            : null;
    }

    /**
     * The screens the target leads to, shown after the actions, each with
     * its link; a link of null is shown disabled, with why in `title`.
     *
     * @return list<array{label: string, icon: string, url: ?string, title: ?string}>
     */
    public static function links(Player $viewer, Player $target, ?BuildingDetails $details, ?string $closure): array
    {
        $links = [];

        /* One button per counter served, its icon and label from the
         * admin's dialog JSON (DialogService::counterButtons). A closed
         * building serves none, the same rule as Parler. */
        $dialog = ($closure === null && $details !== null) ? $details->getDialog() : '';
        $counters = $dialog !== '' ? (new DialogService())->counterButtons($dialog) : [];
        foreach ($counters as $counter) {
            $links[] = self::link($counter['label'], $counter['icon'], $counter['script'] . '?targetId=' . $target->id . ($counter['tab'] !== '' ? '&' . $counter['tab'] : ''));
        }

        /* The way into a container, when it serves from here; its lock is
         * the `fermer` / `ouvrir` engine actions, among the actions. */
        if ((new LockService())->isLockable((int) $target->id)) {
            try {
                (new ContainerService())->assertUsable((int) $target->id, (int) $viewer->id);
                $links[] = self::link('Ouvrir', 'ra-ammo-bag', 'container.php?targetId=' . (int) $target->id);
            } catch (\RuntimeException) {
                // Too far, shut, or not one of its people: no way in from here
            }
        }

        // A campfire within reach: the way into the cooking pot
        if ((new CookingService())->mayCookAt($viewer, (int) $target->id)) {
            $links[] = self::link('Cuisiner', 'ra-chicken-leg', 'cooking.php?targetId=' . (int) $target->id);
        }

        $talk = self::talk($viewer, $target, $details, $closure, $counters !== []);
        if ($talk !== null) {
            $links[] = $talk;
        }

        return $links;
    }

    /**
     * Lire (an inscription) or Parler (a dialogue) on an open building,
     * unless a counter already carries the conversation. Too far, it says so
     * rather than hiding: a missing button looks like a mute object.
     *
     * @return array{label: string, icon: string, url: ?string, title: ?string}|null
     */
    private static function talk(Player $viewer, Player $target, ?BuildingDetails $details, ?string $closure, bool $hasCounter): ?array
    {
        if ($closure !== null) {
            return null;
        }
        $inscription = BuildingService::inscriptionOf($target);
        $hasDialog = !$hasCounter && $details !== null && $details->getDialog() !== '';
        if ($inscription === '' && !$hasDialog) {
            return null;
        }

        $reads = $inscription !== '';
        $icon = $reads ? 'ra-scroll-unfurled' : 'ra-speech-bubble';
        $label = $reads ? 'Lire' : 'Parler';
        // One talks to a building from any of its cells
        $canAccess = $reads
            ? (new EntityVisibility($viewer))->readsInscriptionOf($target, $details)
            : View::get_distance_to_entity($viewer->getCoords(), (int) $target->id, $target->getCoords()) <= 1;

        return $canAccess
            ? self::link($label, $icon, 'infos.php?targetId=' . $target->id)
            : ['label' => $reads ? 'Trop loin pour lire' : 'Trop loin pour parler', 'icon' => $icon, 'url' => null, 'title' => 'Approchez-vous pour ' . strtolower($label)];
    }

    /** @return array{label: string, icon: string, url: ?string, title: ?string} */
    private static function link(string $label, string $icon, string $url): array
    {
        return ['label' => $label, 'icon' => $icon, 'url' => $url, 'title' => null];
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
        $plate = ActionIcon::plate($action);

        return $plate === null ? self::NEUTRAL : ($plate['tone'] ?? self::OFFENSIVE);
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

    /**
     * Giving opens the exchange screen; a proposal waiting for the viewer turns it into Recevoir.
     *
     * @return array{label: string, incoming: bool}
     */
    public static function giving(Player $viewer, Player $target, Action $action): array
    {
        $incoming = (new PlayerExchangeService())->hasIncomingValidatedProposal($viewer, $target);

        return ['label' => $incoming ? 'Recevoir' : $action->getDisplayName(), 'incoming' => $incoming];
    }

    /**
     * A gesture carrying a text asks for it, pre-filled with what is written now.
     *
     * @return array{label: string, default: string}|null
     */
    public static function askText(Action $action, Player $target): ?array
    {
        foreach ($action->getConditions() as $condition) {
            if ($condition->getConditionType() === 'InscriptionText') {
                return ['label' => 'Inscription :', 'default' => BuildingService::inscriptionOf($target)];
            }
        }

        return null;
    }

    /** @return array{name: string, label: string, icon: string, iconColor: ?string, incoming: bool, costs: list<string>, usable: bool, askText: ?array{label: string, default: string}, url: ?string} */
    private static function button(Player $viewer, Player $target, Action $action, ActionService $actionService, bool $usable, bool $inReach): array
    {
        // Out of reach, giving opens nothing: a plain button, which says why
        if ($action->getName() === 'donner' && $inReach) {
            $giving = self::giving($viewer, $target, $action);

            return [
                'name' => 'donner',
                'label' => $giving['label'],
                'icon' => $giving['incoming'] ? 'ra-hand-emblem' : $action->getIcon(),
                'iconColor' => $giving['incoming'] ? null : $action->getIconColor(),
                'incoming' => $giving['incoming'],
                'costs' => [],
                'usable' => true,
                'askText' => null,
                'url' => 'give.php?targetId=' . (int) $target->id,
            ];
        }

        return [
            'name' => $action->getName(),
            'label' => $action->getDisplayName(),
            'icon' => $action->getIcon(),
            'iconColor' => $action->getIconColor(),
            'incoming' => false,
            'costs' => array_values($actionService->getCostsArray(null, $action, $viewer)),
            'usable' => $usable,
            'askText' => self::askText($action, $target),
            'url' => null,
        ];
    }
}
