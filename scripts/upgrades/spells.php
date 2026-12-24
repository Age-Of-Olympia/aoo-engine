<?php

use App\Service\WarSchool\SkillForgetting;
use Classes\Str;

if (isset($_GET['forget']) && !empty($_POST['spell']) && SkillForgetting::forget($player, SkillForgetting::SPELL, (string) $_POST['spell'])) {
    ob_clean();
    exit('success');
}

if (isset($_GET['forget_p']) && !empty($_POST['passive']) && SkillForgetting::forget($player, SkillForgetting::PASSIVE, (string) $_POST['passive'])) {
    ob_clean();
    exit('success');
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

$data = \App\ReadModel\OwnedSpells::data($player);
$trStyle = '';
$buttonClass = '';

/* onze colonnes : image, nom, icône, coût, bonus, touche, durée, effet, type,
 * niveau, action — la dernière n'est plus conditionnelle depuis que le bouton
 * « Oublier » vit sur chaque ligne. */
$maxColSpan = 11;

$nbComp = $data['learned'];
$maxSpells = $data['max'];

if($maxSpells - $nbComp < 0){
    echo '<p style="color: red; text-align: center; margin: 6px 0; font-family: sans-serif; font-size: 1.05em;">Compétences apprises : '. $nbComp .'/'. $maxSpells .' (sorts + passifs cumulés)</p>';
    echo '<p style="color: red; text-align: center; margin: 6px 0; font-family: sans-serif; font-size: 1.05em;">Vous dépassez la limite : oubliez-en pour repasser sous '. $maxSpells .'.</p>';
    $trStyle = 'style="opacity: 0.5;"';
    /* Au-dessus de la limite, les boutons « Oublier » clignotent : ce sont
     * eux qui font sortir de l'impasse, autant les désigner. */
    $buttonClass = ' blink';
} else {
    echo '<p style="color: var(--ink); text-align: center; margin: 6px 0; font-family: sans-serif; font-size: 1.05em;">Compétences apprises : '. $nbComp .'/'. $maxSpells .' (sorts + passifs cumulés)</p>';
}

// The skills' stylesheet (greyed rows, the trees below), before the rows it styles
echo \App\View\WarSchool\SkillTreeView::styles();
echo '<table class="box-shadow marbre" border="1" cellspacing="0" align="center">';
echo '<tr><th colspan="'.$maxColSpan.'">Sorts et Techniques Possédés</th></tr>';

if (!$data['spells']) {
    echo '<tr><td colspan="'.$maxColSpan.'" align="center">Aucun sort ni technique appris : les arbres ci-dessous montrent ce qui vous est ouvert.</td></tr>';
} else {
    echo '<tr><th colspan="2">Sort</th><th></th><th>Coût</th><th>Bonus</th><th>Touche</th><th>Durée</th><th>Description</th><th>Type</th><th>Niveau</th><th>Action</th></tr>';
}

foreach($data['spells'] as $row){

    if ($row['broken']) {
        echo '<tr '. $trStyle .'><td colspan="'.$maxColSpan.'">Désolé, il y a un soucis : problème à remonter aux admins : le sort "'.$row['name'].'" semble mal configuré.</td></tr>';
        continue;
    }

    $spellRowClass = (!$row['usable'] || $trStyle !== '') ? ' class="spell-row-muted"' : '';
    $spellRowTitle = !$row['usable']
        ? ' title="Pré-requis ou emplacement de sort manquant"'
        : '';

    echo '
    <tr'. $spellRowClass . $spellRowTitle .'>
        <td valign="top" width="50">
            <img src="'. $row['image'] .'" width="50" />
        </td>
        <td align="left">
            <strong class="action-type-name'. ($row['tone'] !== null ? ' action-type-name--'. $row['tone'] : '') .'">'. htmlspecialchars($row['label'], ENT_QUOTES) .'</strong>
        </td>
        <td>
            '. $row['icon'] .'
        </td>
        <td>
            ' . $row['cost'] . '
        </td>
        ';

        echo '<td align="center">'. $row['bonus'] .'</td>';
        echo '<td align="center">'. $row['toHit'] .'</td>';
        echo '<td align="center">'. (implode('<br />', array_map('htmlspecialchars', $row['durations'])) ?: '&mdash;') .'</td>';


        echo '
        <td align="left">
            '. $row['effect'] .'
        </td>
        ';

        echo '
        <td>
            '. $row['type'] .'
        </td>
        ';

        echo '
        <td align="center">
            '. $row['level'] .'
        </td>
        ';


        /* Un sort prêté ne s'oublie pas : il part avec l'objet. La cellule
         * dit d'où il vient, à la place du bouton. */
        if ($row['grantedBy'] !== null) {
            echo '
        <td class="item-actions">
            <span class="text-muted" title="Sort accordé par un objet porté — hors plafond de compétences">
                <span class="ra ra-vest"></span> '. htmlspecialchars($row['grantedBy'], ENT_QUOTES) .'
            </span>
        </td>
        ';
        } elseif ($row['innate']) {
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
                data-spell="'. $row['name'] .'"
                data-name="'. $row['label'] .'"
                title="Oublier '. htmlspecialchars($row['label'], ENT_QUOTES) .'"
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
if (!empty($data['passives'])) {
    echo '<table class="box-shadow marbre" border="1" cellspacing="0" align="center">';
    echo '<tr><th colspan="6" style="background-color: rgba(0,0,139,0.1);"><font color="blue">Compétences Passives Possédées</font></th></tr>';
    echo '<tr><th colspan="2">Passif</th><th>Description</th><th>Catégorie</th><th>Niveau</th><th>Action</th></tr>';

    foreach($data['passives'] as $passive) {

        $passiveRow = $passive['usable']
            ? '<tr>'
            : '<tr class="spell-row-muted" title="Pré-requis manquant : ce passif est sans effet">';

        echo '
        '. $passiveRow .'
            <td width="50"><img src="'. $passive['image'] .'" width="50" /></td>
            <td align="left"><b>'. $passive['label'] .'</b></td>
            <td align="center">'. $passive['text'] .'</td>
            <td align="center"><strong>'. $passive['category'] .'</strong></td>
            <td align="center" style="font-size: 0.9em; max-width: 300px;">'. $passive['level'] .'</td>';
        
        echo '
            <td class="item-actions">
                <button
                    class="row-action forget"
                    data-passive="'. $passive['name'] .'"
                    data-name="'. $passive['label'] .'"
                    title="Oublier '. htmlspecialchars($passive['label'], ENT_QUOTES) .'"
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
echo '<div class="ws-content">'
    . '<h2 style="text-align:center">Arbres de compétences</h2>'
    . (new \App\View\WarSchool\SkillTreeView())->overview($player)
    . '</div>';

?>
<script src="js/forget_spells.js?v=20260716"></script>
<?php

echo Str::minify(ob_get_clean());
