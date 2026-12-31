<?php

use App\Service\ActionService;
use App\View\Action\ActionCostView;
use App\Service\OutcomeInstructionService;
use App\Service\WarSchool\SkillPrerequisiteService;
use Classes\Str;

if (isset($_GET['forget']) && !empty($_POST['spell'])) {
    if ($player->have_spell($_POST['spell'])) {
        $player->end_spell($_POST['spell']);
        
        ob_clean(); 
        exit('success');
    }
}

if (isset($_GET['forget_p']) && !empty($_POST['passive'])) {
    if ($player->have_action_passive($_POST['passive'])) {
        $player->end_action_passive($_POST['passive']);
        
        ob_clean(); 
        exit('success');
    }
}

/*
 * Table unique : la colonne Action porte le bouton « Oublier » sur
 * chaque ligne, comme l'inventaire (mêmes classes item-actions /
 * row-action, mêmes styles de panneau) — l'ancien « mode oubli »
 * (?forget / ?forget_p), page séparée, déroutait les joueurs
 * (retours juillet 2026). Les handlers POST ci-dessus gardent les
 * mêmes URLs.
 *
 * La table s'ouvre plus bas : le décompte des compétences est un
 * paragraphe, pas une ligne de tableau.
 */

require __DIR__ . '/skill-tabs.php';

$spellList = $player->get_spells();
$basicSpell = SkillPrerequisiteService::INNATE_SPELLS;

/* Sorts prêtés par un objet porté (items.spell) : ils se listent avec les
 * autres, mais ne sont pas des lignes apprises — ni dans le décompte du
 * plafond, ni oubliables. Un sort déjà appris n'est pas doublé. */
$grantedSpells = array_diff_key($player->get_item_granted_spells(), array_flip($spellList));
$trStyle = '';
$buttonClass = '';

/* onze colonnes : image, nom, icône, coût, bonus, touche, durée, effet, type,
 * niveau, action — la dernière n'est plus conditionnelle depuis que le bouton
 * « Oublier » vit sur chaque ligne. */
$maxColSpan = 11;

$skillPrerequisites = SkillPrerequisiteService::forPlayer($player->getId());
$nbComp = $skillPrerequisites->capCount();
$numberOfSpellsAvailable = NUMBER_MAX_COMP - $nbComp;
$maxSpells = NUMBER_MAX_COMP;

if($numberOfSpellsAvailable < 0){
    echo '<p style="color: red; text-align: center; margin: 6px 0; font-family: sans-serif; font-size: 1.05em;">Compétences apprises : '. $nbComp .'/'. $maxSpells .' (compétences actives et passives, hors sorts)</p>';
    echo '<p style="color: red; text-align: center; margin: 6px 0; font-family: sans-serif; font-size: 1.05em;">Vous dépassez la limite : oubliez-en pour repasser sous '. $maxSpells .'.</p>';
    $trStyle = 'style="opacity: 0.5;"';
    /* Au-dessus de la limite, les boutons « Oublier » clignotent : ce sont
     * eux qui font sortir de l'impasse, autant les désigner. */
    $buttonClass = ' blink';
} else {
    echo '<p style="color: var(--ink); text-align: center; margin: 6px 0; font-family: sans-serif; font-size: 1.05em;">Compétences apprises : '. $nbComp .'/'. $maxSpells .' (compétences actives et passives, hors sorts)</p>';
}

echo '<style>.spell-row-muted>td:not(.item-actions){opacity:.45;filter:grayscale(1)}</style>';
echo '<table class="box-shadow marbre" border="1" cellspacing="0" align="center">';
echo '<tr><th colspan="'.$maxColSpan.'">Sorts et Techniques Possédés</th></tr>';

$ownedSpells = array_merge($spellList, array_keys($grantedSpells));

if (!$ownedSpells) {
    echo '<tr><td colspan="'.$maxColSpan.'" align="center">Aucun sort ni technique appris : les arbres ci-dessous montrent ce qui vous est ouvert.</td></tr>';
} else {
    echo '<tr><th colspan="2">Sort</th><th></th><th>Coût</th><th>Bonus</th><th>Touche</th><th>Durée</th><th>Description</th><th>Type</th><th>Niveau</th><th>Action</th></tr>';
}

$actionService = new ActionService();
$costView = new ActionCostView($actionService);
$actionIconView = new \App\View\Action\ActionIconView();
$effectService = new \App\Service\EffectService();
$rulesText = new \App\View\Action\RulesTextView($effectService);
$toHitBonusForAction = static function (\App\Entity\Action $action): ?int {
    foreach ($action->getConditions() as $condition) {
        $parameters = $condition->getParameters() ?? [];
        if (array_key_exists('actorRollBonus', $parameters)) {
            return (int) $parameters['actorRollBonus'];
        }
    }

    if (preg_match('/([+-]\s*\d+)\s*(?:(?:pour|à|au)\s+)?toucher\b/iu', $action->getText(), $matches) !== 1) {
        return null;
    }

    return (int) preg_replace('/\s+/', '', $matches[1]);
};
$formatEffectDuration = static function (int $duration, bool $degressive = false): string {
    if ($duration === 0) {
        $formatted = 'Tour courant';
    } elseif ($duration < 0) {
        $formatted = 'Sans limite';
    } else {
        $formatted = $duration . ' activation' . ($duration === 1 ? '' : 's');
    }

    return $formatted . ($degressive ? ' (Dégressif)' : '');
};
foreach($ownedSpells as $e){
    $grantedBy = $grantedSpells[$e] ?? null;
    $spell = $actionService->getActionByName($e);

    if ($spell == null) {
        echo '<tr '. $trStyle .'><td colspan="'.$maxColSpan.'">Désolé, il y a un soucis : problème à remonter aux admins : le sort "'.$e.'" semble mal configuré.</td></tr>';
        continue;
    }

    $spellUsable = $grantedBy !== null
        || !in_array($e, $spellList, true)
        || $skillPrerequisites->areOwnedActionPrerequisitesMet($spell);
    $spellRowClass = (!$spellUsable || $trStyle !== '') ? ' class="spell-row-muted"' : '';
    $spellRowTitle = !$spellUsable
        ? ' title="Pré-requis ou emplacement de sort manquant"'
        : '';

    $img = (file_exists('img/spells/'.$e.'.jpeg') ? 'img/spells/'. $e .'.jpeg' : 'img/spells/todo.jpeg');

    $cost = $costView->forAction($spell);

    $outcomes = $spell->getOnSuccessOutcomes();

    $bonusDamages = "";
    $bonusHeal = "";

    $outcomeInstructionService = new OutcomeInstructionService();

    // Some catalogue entries have no success outcome (for example, utility spells).
    $firstOutcome = $outcomes[0] ?? null;
    if ($firstOutcome !== null) {
        // getOutcomeInstructionByTypeByOutcome returns a list; read the first instruction's parameters.
        $instructionLifeLoss = $outcomeInstructionService->getOutcomeInstructionByTypeByOutcome(
            'LifeLossOutcomeInstruction',
            $firstOutcome->getId()
        );
        if (!empty($instructionLifeLoss)) {
            $instructionParameters = $instructionLifeLoss[0]->getParameters();
            if (isset($instructionParameters['bonusDamagesTrait'])) {
                $bonusDamages = $instructionParameters['bonusDamagesTrait'];
            }
        }

        $instructionHealing = $outcomeInstructionService->getOutcomeInstructionByTypeByOutcome(
            'HealingOutcomeInstruction',
            $firstOutcome->getId()
        );
        if (!empty($instructionHealing)) {
            $instructionParameters = $instructionHealing[0]->getParameters();
            if (isset($instructionParameters['bonusHealingTrait'])) {
                $bonusHeal = $instructionParameters['bonusHealingTrait'];
            }
        }
    }

    // heal/buff/spell sont des sorts ; seul 'technique' est une technique (#287)
    $type = in_array($spell->getType(), ['spell', 'heal', 'buff'], true) ? "Sort" : "Technique";
    $actionTone = $actionIconView->toneForAction($spell);
    $actionNameClass = $actionTone !== null ? ' action-type-name--' . $actionTone : '';
    $actionDisplayName = htmlspecialchars($spell->getDisplayName(), ENT_QUOTES, 'UTF-8');
    $toHitBonus = $toHitBonusForAction($spell);
    $toHit = $toHitBonus === null || $toHitBonus === 0
        ? ''
        : ($toHitBonus > 0 ? '+' : '') . $toHitBonus;

    // Effets posés par le sort (instructions applystatus) : icône + nom + tooltip explicatif
    $effectBadges = [];
    $effectDurations = [];
    $seenEffects = [];
    foreach ($outcomes as $outcome) {
        $statusInstructions = $outcomeInstructionService->getOutcomeInstructionByTypeByOutcome("ApplyStatusOutcomeInstruction", $outcome->getId());
        foreach ($statusInstructions as $status) {
            $statusParams = $status->getParameters();

            // gère la forme récente {"effect":"x","apply":true} et la forme legacy {"x":true}
            if (array_key_exists('effect', $statusParams)) {
                $effectName = (string) $statusParams['effect'];
                $apply = filter_var($statusParams['apply'] ?? true, FILTER_VALIDATE_BOOLEAN);
            } else {
                $effectName = (string) array_key_first($statusParams);
                $apply = filter_var($statusParams[$effectName] ?? true, FILTER_VALIDATE_BOOLEAN);
            }

            /* Effets réellement appliqués, une fois chacun, et connus du
             * catalogue — qui vit en base depuis la conversion des effets :
             * l'icône et le libellé s'éditent donc depuis l'administration
             * au lieu d'être figés dans un `define()`. */
            if (!$apply || $effectName === '' || !$effectService->exists($effectName)) {
                continue;
            }

            /* Le libellé titre la pastille ; la bulle ajoute la description
             * quand le catalogue en porte une (« Protection : Augmente votre
             * jet de défense »). Sans description, la bulle répète le
             * libellé — mieux que rien à survoler. */
            $label = $effectService->getLabel($effectName);
            $duration = (int) ($statusParams['duration'] ?? 1);
            $degressive = (bool) ($statusParams['degressive'] ?? false);
            $durationKey = $effectName . ':' . $duration . ':' . (int) $degressive;
            $effectDurations[$durationKey] = [
                'label' => $label,
                'duration' => $duration,
                'degressive' => $degressive,
            ];

            if (isset($seenEffects[$effectName])) {
                continue;
            }
            $seenEffects[$effectName] = true;

            $effectDescription = $effectService->getEffectByName($effectName)?->getDescription() ?? '';
            $tooltip = ($effectDescription !== '') ? $label .' : '. $effectDescription : $label;

            // valeur de l'effet (ex. Protection x2) : essentielle pour les effets qui stackent.
            // Préfixe cohérent avec l'exécution (ApplyStatusOutcomeInstruction) :
            // '+' si l'effet est cumulable (stackable), 'x' sinon.
            // scalaire => (x2)/(+2) ; tableau de nombres (aléatoire, ex. [1,2]) => (x1-2)
            $value = $statusParams['value'] ?? 1;
            $prefix = filter_var($statusParams['stackable'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '+' : 'x';
            if (is_numeric($value)) {
                $valueSuffix = ' ('. $prefix . $value .')';
            } elseif (is_array($value) && $value !== [] && count(array_filter($value, 'is_numeric')) === count($value)) {
                $valueSuffix = ' ('. $prefix . implode('-', $value) .')';
            } else {
                $valueSuffix = '';
            }

            // - le tooltip et l'icône rpg-awesome utilisent tous deux ::before :
            //   tooltip sur le span parent, icône dans un span enfant
            // - le span parent reste en white-space normal pour que la bulle (::after,
            //   qui hérite du white-space) puisse wrapper ; le nowrap va sur un span
            //   interne pour garder icône + nom sur la même ligne
            $effectBadges[] = '<span flow="up" tooltip="'. htmlspecialchars($tooltip, ENT_QUOTES) .'" style="text-decoration:none;cursor:help;">'
                . '<span style="white-space:nowrap;"><span class="ra '. $effectService->getIcon($effectName) .'"></span> '. htmlspecialchars($label) . $valueSuffix .'</span>'
                . '</span>';
        }
    }

    // Cellule Effet : texte descriptif du sort + badges des effets posés.
    // (le texte doit rester de la prose, sans réénumérer les effets)
    $effetCell = $rulesText->render($spell->getText());
    if (!empty($effectBadges)) {
        $effetCell .= '<br />' . implode(' ; ', $effectBadges);
    }

    $uniqueDurations = [];
    foreach ($effectDurations as $effectDuration) {
        $key = $effectDuration['duration'] . ':' . (int) $effectDuration['degressive'];
        $uniqueDurations[$key] = $effectDuration;
    }

    if (count($uniqueDurations) === 1) {
        foreach ($uniqueDurations as $effectDuration) {
            $durationCell = $formatEffectDuration($effectDuration['duration'], $effectDuration['degressive']);
        }
    } elseif (count($uniqueDurations) > 1) {
        $durationDetails = [];
        foreach ($effectDurations as $effectDuration) {
            $durationDetails[] = htmlspecialchars($effectDuration['label'], ENT_QUOTES, 'UTF-8')
                . ' : ' . $formatEffectDuration($effectDuration['duration'], $effectDuration['degressive']);
        }
        $durationCell = implode('<br />', $durationDetails);
    } else {
        $durationCell = '&mdash;';
    }

    echo '
    <tr'. $spellRowClass . $spellRowTitle .'>
        <td valign="top" width="50">
            <img src="'. $img .'" width="50" />
        </td>
        <td align="left">
            <strong class="action-type-name'. $actionNameClass .'">'. $actionDisplayName .'</strong>
        </td>
        <td>
            '. $actionIconView->forAction($spell, 'span') .'
        </td>
        <td>
            ' . $cost . '
        </td>
        ';

        // Le bonus peut être un entier (+4, -3), un trait nu ("pui" => +Pui)
        // ou un tableau [trait, diviseur] (["pui", 3] => +Pui/3, bonus basé sur une carac)
        $bonus = '';
        $bonusValue = ($bonusHeal !== "") ? $bonusHeal : $bonusDamages;

        if ($bonusValue !== "" && $bonusValue !== null) {
            if (is_array($bonusValue)) {
                $bonus = '+'. strtoupper((string) $bonusValue[0]) . (isset($bonusValue[1]) ? '/'. $bonusValue[1] : '');
            } elseif (is_numeric($bonusValue)) {
                $bonus = ($bonusValue < 0) ? (string) (int) $bonusValue : '+'. (int) $bonusValue;
            } else {
                $bonus = '+'. strtoupper((string) $bonusValue);
            }
        }

        echo '<td align="center">'. $bonus .'</td>';
        echo '<td align="center">'. $toHit .'</td>';
        echo '<td align="center">'. $durationCell .'</td>';


        echo '
        <td align="left">
            '. $effetCell .'
        </td>
        ';

        echo '
        <td>
            '. $type .'
        </td>
        ';

        echo '
        <td align="center">
            '. $spell->getLevel() .'
        </td>
        ';


        /* Un sort prêté ne s'oublie pas : il part avec l'objet. La cellule
         * dit d'où il vient, à la place du bouton. */
        if ($grantedBy !== null) {
            echo '
        <td class="item-actions">
            <span class="text-muted" title="Sort accordé par un objet porté — hors plafond de compétences">
                <span class="ra ra-vest"></span> '. htmlspecialchars($grantedBy, ENT_QUOTES) .'
            </span>
        </td>
        ';
        } elseif (in_array($e, $basicSpell)) {
            // Le sort de base ne s'oublie pas
            echo '
        <td class="item-actions">
            <span class="text-muted" title="Sort inné — hors plafond de compétences">
                <span class="ra ra-player"></span> Sort de base
            </span>
        </td>
        ';
        } else {
            echo '
        <td class="item-actions">
            <button
                class="row-action forget'. $buttonClass .'"
                data-spell="'. $e .'"
                data-name="'. $spell->getDisplayName() .'"
                title="Oublier '. htmlspecialchars($spell->getDisplayName(), ENT_QUOTES) .'"
                ><span class="ra ra-burning-book"></span>Oublier</button>
        </td>
        ';
        }

        echo '
    </tr>
    ';
}

echo '
</table>
';

echo '<div style="margin-top: 20px;"></div>';

// Every learned passive, locked ones included: they count toward the cap, so they must be seen and forgettable.
$passives = $player->playerPassiveService->getLearnedPassivesByPlayerId($player->id);

if (!empty($passives)) {
    echo '<table class="box-shadow marbre" border="1" cellspacing="0" align="center">';
    echo '<tr><th colspan="6" style="background-color: rgba(0,0,139,0.1);"><font color="blue">Compétences Passives Possédées</font></th></tr>';
    echo '<tr><th colspan="2">Passif</th><th>Description</th><th>Catégorie</th><th>Niveau</th><th>Action</th></tr>';

    foreach($passives as $passive) {

        $imgP = (file_exists('img/passives/'.$passive->getName().'.jpeg') ? 'img/passives/'.$passive->getName().'.jpeg' : 'img/spells/todo.jpeg');
        
        $passiveRow = $skillPrerequisites->areOwnedPassivePrerequisitesMet($passive)
            ? '<tr>'
            : '<tr class="spell-row-muted" title="Pré-requis manquant : ce passif est sans effet">';

        echo '
        '. $passiveRow .'
            <td width="50"><img src="'. $imgP .'" width="50" /></td>
            <td align="left"><b>'. $passive->getDisplayName() .'</b></td>
            <td align="center">'. $rulesText->render((string) $passive->getText()) .'</td>
            <td align="center"><strong>'. $passive->getCategoryRender() .'</strong></td>
            <td align="center" style="font-size: 0.9em; max-width: 300px;">'. $passive->getLevel() .'</td>';
        
        echo '
            <td class="item-actions">
                <button
                    class="row-action forget"
                    data-passive="'. $passive->getName() .'"
                    data-name="'. $passive->getDisplayName() .'"
                    title="Oublier '. htmlspecialchars($passive->getDisplayName(), ENT_QUOTES) .'"
                    ><span class="ra ra-burning-book"></span>Oublier</button>
            </td>
            ';

        echo '</tr>';
    }

    echo '</table>';
}

/* Every tree, read-only: where the player stands, level by level, without
 * walking to a school. The buttons stay at the school. */
echo '<div style="margin-top: 20px;"></div>';
echo \App\View\WarSchool\SkillTreeView::styles();
echo '<div class="ws-content">'
    . '<h2 style="text-align:center">Arbres de compétences</h2>'
    . (new \App\View\WarSchool\SkillTreeView())->overview($player)
    . '</div>';

?>
</section>
</div>
<script src="js/skill-tabs.js?v=4"></script>
<script src="js/forget_spells.js?v=20260716"></script>
<?php

echo Str::minify(ob_get_clean());
