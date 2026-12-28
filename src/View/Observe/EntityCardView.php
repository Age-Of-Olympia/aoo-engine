<?php

namespace App\View\Observe;

use App\ReadModel\FamilyStatus;
use App\ReadModel\SceneryPortrait;
use App\Entity\Action;
use App\Entity\BuildingDetails;
use App\Factory\PlayerFactory;
use App\Interface\ActorInterface;
use App\Monster\Fighter;
use App\Monster\Judgement;
use App\Monster\Monster;
use App\Monster\MonsterRepository;
use App\Monster\MonsterRules;
use App\Monster\MonsterSenses;
use App\Monster\State;
use App\Service\Observe\EntityButtons;
use App\Service\ActionService;
use App\View\Entity\EntityParts;
use App\ReadModel\EntityProfile;
use App\ReadModel\Matricule;
use Classes\Player;
use Classes\Ui;
use Classes\View;

/**
 * Carte d'une ENTITÉ sélectionnée (personnage, PNJ, bâtiment, objet
 * unique) pour le panneau d'observation : la carte mutualisée
 * (Ui::get_card) avec effets, boutons d'action filtrés (portée
 * self/target, catégorie TargetType, contexte d'affichage), boutons de
 * navigation (Missive, Marchander, Apprendre, Parler), pastille d'état
 * de bâtiment et équipement porté (HUD). Les co-occupants de la case
 * sont listés en « autre joueur » (échoués directement dans le tampon).
 */
final class EntityCardView
{
    /**
     * @param \mysqli_result $res    lignes players de la case (id, name)
     * @param int|string     $x      coordonnées de la case observée
     * @param int|string     $y
     * @param object         $coords coords du joueur (z / plan)
     *
     * @return array{0: string, 1: string} [$card, $equipStrip]
     */
    public static function render(Player $player, \mysqli_result $res, $x, $y, object $coords, int $focusId = 0): array
    {
        $ids = [];

        while ($row = $res->fetch_object()) {
            $ids[] = (int) $row->id;
        }

        if ($ids === []) {
            return ['', ''];
        }

        /* Whoever was asked for gets the card; failing that, the first. Asking
         * matters because the card is where the ACTIONS are: without it, the
         * others could be read but never acted on. */
        $focus = in_array($focusId, $ids, true) ? $focusId : $ids[0];

        $target = PlayerFactory::legacy($focus);
        $target->get_data();
        $target->get_caracs();

        [$card, $equipStrip] = self::renderTarget($player, $target, $x, $y, $coords);

        self::echoOthers($ids, $focus, $x, $y);

        return [$card, $equipStrip];
    }

    /**
     * The rest of the cell, as things one can switch to.
     *
     * They used to link to the character sheet, which answered « error target
     * id » on anything that is not a character, and never let one act on what
     * was clicked. Clicking now re-opens the panel ON that entity.
     *
     * @param list<int> $ids
     */
    private static function echoOthers(array $ids, int $focus, $x, $y): void
    {
        foreach ($ids as $id) {
            if ($id === $focus) {
                continue;
            }

            $other = PlayerFactory::legacy($id);
            $other->get_data();

            echo ' <div class="case-infos"> <div class="text"> aussi ici : '
                . '<a href="#" class="case-other" data-observe-entity="' . $id . '"'
                . ' data-observe-coords="' . (int) $x . ',' . (int) $y . '">'
                . htmlspecialchars((string) $other->data->name, ENT_QUOTES, 'UTF-8') . '</a>'
                . ' [' . Matricule::label($other) . ']</div> </div>';
        }
    }

    /**
     * La carte complète de la PREMIÈRE entité de la case : la forme
     * courte de la fiche, lue dans le même EntityProfile, avec les
     * gestes de la case en plus.
     *
     * @return array{0: string, 1: string} [$card, $equipStrip]
     */
    private static function renderTarget(Player $player, Player $target, $x, $y, object $coords): array
    {
        $profile = new EntityProfile($player, $target);
        $name = self::monsterIconsHtml($player, (int) $target->id) . self::nameHtml($profile);

        $data = (object) [
            'bg' => $profile->portraitUrl(),
            /* A multi-cell decor shows whole, not by the corner its
             * portrait happens to name. */
            'portraitHtml' => (new SceneryPortrait())->compose((int) $target->id),
            'name' => $name,
            'img' => self::buttonsHtml($player, $target, $profile->details, $profile->closure, $x, $y, $coords),
            'pvPct' => $profile->pvPct,
            'type' => $profile->typeLabel(),
            'text' => $profile->textHtml(),
            'race' => $target->data->race,
            'faction' => EntityParts::factionIconsHtml($profile),
        ];

        $card = Ui::get_card($data)
            . EntityParts::statusHtml($profile)
            . self::familyStatusHtml($player, $target, (string) $coords->plan, (int) $x, (int) $y);

        return [$card, self::equipStripHtml($profile)];
    }

    /**
     * The card's name line: a link to the sheet, the effects, and for an
     * altar WHOSE it is, a link to its god's sheet.
     */
    public static function nameHtml(EntityProfile $profile): string
    {
        $target = $profile->target;

        return '<a href="infos.php?targetId=' . $target->id . '">' . $target->data->name . '</a>'
            . EntityParts::effectIconsHtml($profile)
            . ($profile->god !== null
                ? ' <a href="infos.php?targetId=' . $profile->god->id . '">('
                    . htmlspecialchars((string) $profile->god->data->name, ENT_QUOTES, 'UTF-8') . ')</a>'
                : '');
    }

    /** What the entity wears, in the HUD's selection (not in old-school). */
    public static function equipStripHtml(EntityProfile $profile): string
    {
        return Ui::theme() !== 'oldschool' && $profile->detailed ? \App\View\EquipmentSlotsView::render($profile->target->id) : '';
    }


    /**
     * Tous les boutons de la carte : Missive, les actions du joueur
     * (filtrées), puis la navigation (Marchander, Apprendre, Ouvrir,
     * Parler). Ce qui s'affiche vient d'EntityButtons, que lit aussi le
     * nouveau plateau.
     */
    private static function buttonsHtml(
        Player $player,
        Player $target,
        ?BuildingDetails $buildingDetails,
        ?string $buildingClosure,
        $x,
        $y,
        object $coords
    ): string {
        $missive = EntityButtons::missive($player, $target);
        $html = $missive !== null ? self::linkHtml($missive) . '<br/>' : '';

        $html .= self::actionButtonsHtml($player, $target);

        /* class="action" : sans elle, la grille d'actions du HUD ignore ces
         * boutons. Un lien en navigation, comme Marchander : les gestionnaires
         * d'action s'écartent et le routeur de panneaux du HUD prend le relais. */
        foreach (EntityButtons::links($player, $target, $buildingDetails, $buildingClosure) as $link) {
            $html .= self::linkHtml($link);
        }

        return $html;
    }

    /** @param array{label: string, icon: string, url: ?string, title: ?string} $link */
    private static function linkHtml(array $link): string
    {
        $inner = '<span class="ra ' . htmlspecialchars($link['icon']) . '"></span> <span class="action-name">' . htmlspecialchars($link['label']) . '</span>';

        // Too far: the button says so, disabled, rather than disappearing
        return $link['url'] === null
            ? '<button class="action" disabled title="' . htmlspecialchars((string) $link['title']) . '">' . $inner . '</button>'
            : '<a href="' . htmlspecialchars($link['url']) . '"><button class="action">' . $inner . '</button></a>';
    }

    /** Les boutons d'action du joueur, dans l'ordre et passés au filtre d'affichage d'EntityButtons. */
    private static function actionButtonsHtml(Player $player, Player $target): string
    {
        $actionService = new ActionService();

        $html = '';
        foreach (EntityButtons::displayableActions($player, $target) as $shown) {
            $html .= self::buildActionToDisplay($target, $shown['action'], $actionService, actor: $player, usable: $shown['usable']);
        }

        return $html;
    }

    /** The badge under the card that says what this family of entity is good for. */
    public static function familyStatusHtml(Player $viewer, Player $target, string $plan, int $x, int $y): string
    {
        $badge = FamilyStatus::of($viewer, $target, $plan, $x, $y);
        if ($badge === null) {
            return '';
        }
        $label = htmlspecialchars($badge['label']);
        if ($badge['harvestTypeUrl'] !== null) {
            $label .= ' <small>(type « ' . htmlspecialchars((string) $target->data->race) . ' » sans rendement — '
                . '<a href="' . $badge['harvestTypeUrl'] . '">régler</a>)</small>';
        }
        $pick = match ($badge['pick']) {
            'here' => '<button class="action action--direct ground-take" data-plants="1">'
                . '<span class="ra ra-hand"></span> <span class="action-name">Cueillir</span></button>',
            'elsewhere' => '<sup>Allez sur la case pour cueillir.</sup>',
            default => '',
        };

        return self::statusBadgeHtml($label, $badge['spent']) . $pick;
    }

    /**
     * What a glance at a monster tells: what it is busy with, and a skull
     * when it looks stronger than the reader. The rest is for them to find
     * out. Goes before the name, whose end is cut on a narrow screen.
     */
    private static function monsterIconsHtml(Player $viewer, int $id): string
    {
        $monster = $id < 0 ? (new MonsterRepository())->find($id) : null;
        if ($monster === null) {
            return '';
        }
        // The pack fights with it
        $pack = [Fighter::ofId($id), ...array_map(static fn (Monster $ally): Fighter => Fighter::ofId($ally->id), (new MonsterSenses())->alliesOf($monster))];
        $rules = new MonsterRules();
        $balance = Judgement::balance($pack, [Fighter::of($viewer)], $rules->get(MonsterRules::RECOVERY_WEIGHT));
        $icons = array_filter([
            match ($monster->state) {
                State::Asleep => ['ra-moon-sun', 'Endormi'],
                State::Fleeing => ['ra-footprint', 'Apeuré'],
                State::Hunting => $monster->targetId === (int) $viewer->id ? ['ra-bleeding-eye', 'Vous chasse'] : ['ra-eyeball', 'En chasse'],
                default => null,
            },
            $balance * 100 >= $rules->get(MonsterRules::DAUNTING) ? ['ra-skull', 'Dangereux'] : null,
        ]);

        return $icons === [] ? '' : '<span class="monster-signs">' . implode('', array_map(
            static fn (array $icon): string => '<span class="ra ' . $icon[0] . '" role="img" title="' . $icon[1] . '" aria-label="' . $icon[1] . '"></span>',
            $icons
        )) . '</span> ';
    }

    /** Pastille sous la carte — `--closed` grise ce dont on ne tire plus rien. */
    private static function statusBadgeHtml(string $label, bool $spent): string
    {
        return '<div class="building-status' . ($spent ? ' building-status--closed' : '') . '">'
            . '<span class="building-status-state">' . $label . '</span>'
            . '</div>';
    }

    /** Un bouton d'action du panneau (coût en info-bulle, coords de la cible). */
    private static function buildActionToDisplay(ActorInterface $target, Action $action, ActionService $actionService, ?string $nameOverride = null, ?ActorInterface $actor = null, bool $usable = true): string
    {
        if ($action->getName() === 'donner' && $target instanceof Player && $actor instanceof Player) {
            ['label' => $label, 'incoming' => $incomingProposal] = EntityButtons::giving($actor, $target, $action);
            $iconView = new \App\View\Action\ActionIconView();
            $icon = $incomingProposal
                ? $iconView->render('ra-hand-emblem', null, 'span', ['player-exchange-incoming-icon'])
                : $iconView->forAction($action, 'span');
            $buttonClass = $incomingProposal ? 'action player-exchange-incoming' : 'action';

            return '<a href="give.php?targetId=' . (int) $target->id . '"><button class="' . $buttonClass . '">'
                . $icon . ' <span class="action-name">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>'
                . '</button></a><br/>';
        }

        $icon = (new \App\View\Action\ActionIconView())->forActionBar($action);
        $costs = $actionService->getCostsArray(null, $action, $actor);
        if ($costs !== []) {
            $icon = '<span flow="up" tooltip="Coût : ' . implode(', ', $costs) . '">' . $icon . '</span>';
        }

        $name = $nameOverride ?? $action->getName();
        $label = $nameOverride !== null ? ucfirst($nameOverride) : $action->getDisplayName();

        /* A gesture carrying a text (InscriptionText): the button asks for
         * it, pre-filled with what is written now (js/observe.js). */
        $asked = $target instanceof Player ? EntityButtons::askText($action, $target) : null;
        $askText = $asked === null ? '' : ' data-ask-text="' . $asked['label'] . '" data-text-default="'
            . htmlspecialchars($asked['default'], ENT_QUOTES, 'UTF-8', false) . '"';

        return '<button
                class="action' . ($usable ? '' : ' action--unusable') . '"
                ' . ($usable ? '' : 'disabled title="Action indisponible, les pré-requis ne sont pas remplis" style="opacity:.45;filter:grayscale(1);cursor:not-allowed"') . '
                data-coords-x="' . $target->getCoords()->x . '"
                data-coords-y="' . $target->getCoords(refresh:false)->y . '"
                data-coords-z="' . $target->getCoords(refresh:false)->z . '"
                data-coords-plan="' . $target->getCoords(refresh:false)->plan . '"
                data-target-id="' . $target->getId() . '"
                data-action="' . $name . '"' . $askText . '
                >
                ' . $icon . '
                <span class="action-name">' . $label . '</span>
                </button><br/>';
    }
}
