<?php
/** @var \Classes\Player $player */
$paths = [
    'melee' => ['Mêlée', 'Tenir la première ligne', ['cc','f','e','pv'],
        'La CC vous aide à toucher au contact. La F augmente vos dégâts physiques, tandis que l’E et les PV vous aident à tenir face aux ripostes.',
        'Comparez Coup ajusté et Coup d’épaule, puis regardez Parade en Survie si vous restez exposé.'],
    'distance' => ['Distance', 'Tirer ou harceler', ['ct','f','p'],
        'La CT vous aide à toucher et la F augmente les dégâts physiques. La perception vous permet de repérer vos cibles plus loin. Gardez une ligne de tir dégagée.',
        'Essayez Tir ajusté pour les tirs directs ou Tir en cloche pour franchir un obstacle avec une arme à munitions.'],
    'magic' => ['Magie', 'Lancer des sorts offensifs', ['fm','pui','pm','rm'],
        'La FM vous aide à toucher avec vos sorts. La Pui renforce les dégâts directs. Les PM et la RM permettent de lancer des sorts plus souvent.',
        'Ajoutez Apprenti I en Magie, puis ouvrez Sorts et essayez Dard. Les passifs de Magie ouvrent des emplacements du niveau indiqué.'],
    'spell' => ['Sorts', 'Soigner ou déplacer une cible', ['pm','rm','fm','pui'],
        'Les soins dépendent de la Rés de la cible. Investissez en PM et en RM pour les enchaîner. Pour repousser un adversaire avec Bourrasque, privilégiez aussi la FM et la Pui.',
        'Visez un emplacement de niveau 2 pour Bourrasque ou de niveau 3 pour Soin. Commencez par les passifs de Magie.'],
    'survival' => ['Survie', 'Résister aux attaques', ['pv','e','res','r','agi'],
        'L’E réduit les dégâts physiques et la Rés réduit les dégâts magiques. Les PV vous donnent une marge de sécurité et la R vous aide à récupérer. L’Agi intervient dans les esquives.',
        'Comparez Encaisser, Parade et Pas de côté. Vous pouvez compléter ainsi une spécialisation offensive.'],
    'stealth' => ['Furtivité', 'Choisir le moment de frapper', ['mvt','p','a'],
        'Les Mvt facilitent le placement, les A permettent d’enchaîner les actions et la perception aide à repérer les adversaires. Surveillez votre Imposture, qui peut augmenter le coût des actions furtives.',
        'Essayez Pas léger pour vous déplacer sans laisser de traces, puis combinez la Furtivité avec la Mêlée ou la Distance selon votre arme.'],
];
$profiles = [
    'Guerrier polyvalent' => ['cc', 'f', 'e', 'res', 'mvt', 'pv'],
    'Guerrier offensif' => ['cc', 'f', 'a'],
    'Guerrier ouvreur' => ['cc'],
    'Duelliste' => ['cc', 'fm'],
    'Archer polyvalent' => ['ct', 'f', 'agi', 'e', 'res', 'p', 'pv'],
    'Archer glass canon' => ['ct', 'f', 'a'],
    'Archer ouvreur' => ['ct', 'p'],
    'Mage polyvalent' => ['fm', 'pui', 'e', 'res', 'mvt', 'p', 'pm'],
    'Mage glass canon' => ['fm', 'pui', 'a', 'p'],
    'Mage ouvreur' => ['fm', 'p', 'rm', 'pm'],
    'Soigneur' => ['fm', 'rm', 'pm', 'res', 'e'],
    'Esquiveur' => ['fm', 'agi'],
    'Tank' => ['e', 'res', 'pv'],
    'Guerrier-Mage' => ['cc', 'f', 'fm', 'pui'],
    'Archer-Mage' => ['ct', 'f', 'fm', 'pui'],
    'Maudisseur' => ['fm', 'rm', 'pm'],
    'Eclaireur' => ['mvt', 'p'],
];
$upgradesByStat = [];
foreach (CARACS as $key => $label) {
    $upgradesByStat[$key] = (int) ($player->upgrades->$key ?? 0);
}
arsort($upgradesByStat);
$investments = array_filter($upgradesByStat);
$pathScores = [];
foreach ($paths as $treeId => $path) {
    $pathScores[$treeId] = array_sum(array_intersect_key($investments, array_flip($path[2])));
}
arsort($pathScores);
?>
<link rel="stylesheet" href="css/skill-tabs.css?v=3">
<div class="skill-page" data-player="<?= (int) $player->getId() ?>">
    <nav class="sk-tabs" aria-label="Sorts et compétences">
        <?php foreach (['help' => 'Trouver ma voie', 'build' => 'Simulateur', 'skills' => 'Sorts &amp; Compétences'] as $tabId => $tabLabel): ?>
            <div class="sk-tab">
                <button type="button" data-tab="<?= $tabId ?>" aria-pressed="<?= $tabId === 'help' ? 'true' : 'false' ?>"><?= $tabLabel ?></button>
                <button type="button" data-favorite="<?= $tabId ?>" aria-label="Onglet favori · <?= $tabLabel ?>">☆</button>
            </div>
        <?php endforeach ?>
    </nav>
    <small data-storage role="status"></small>
    <section data-panel="help">
        <h2>Quelles caractéristiques vais-je prioriser ?</h2>
        <div class="sk-box sk-priorities" data-profiles="<?= htmlspecialchars(json_encode($profiles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
            <p>Type de personnage : <strong data-profile aria-live="polite">À définir</strong></p>
            <?php foreach (['principales' => 2, 'secondaires' => 1] as $group => $weight): ?>
                <div class="sk-priority-row">
                    <strong>Caractéristiques <?= $group ?></strong>
                    <?php foreach ([1, 2] as $position): ?>
                        <select data-weight="<?= $weight ?>" aria-label="Caractéristique <?= rtrim($group, 's') ?> <?= $position ?>">
                            <option value="">Choisir…</option>
                            <?php foreach (CARACS as $key => $label): ?>
                                <?php if (in_array($key, ['spd','ae','ac','sac'], true)) continue; ?>
                                <option value="<?= $key ?>"><?= htmlspecialchars(CARACS_TXT[$key] ?? $label) ?> (<?= $label ?>)<?= !empty($investments[$key]) ? ' +' . $investments[$key] : '' ?></option>
                            <?php endforeach ?>
                        </select>
                    <?php endforeach ?>
                </div>
            <?php endforeach ?>
            <?php if ($investments): ?>
                <small>Les valeurs précédées de + indiquent vos améliorations actuelles.</small>
            <?php endif ?>
        </div>
        <div class="sk-grid">
            <?php foreach ($pathScores as $treeId => $score):
                [$title, $style, $stats, $advice, $example] = $paths[$treeId]; ?>
                <article data-match="<?= implode(' ', $stats) ?>">
                    <?php if ($score && $score === reset($pathScores)): ?>
                        <strong class="sk-match">En accord avec vos améliorations</strong>
                    <?php endif ?>
                    <small><?= $title ?> · <?= implode(' · ', array_map(fn($stat) => CARACS[$stat], $stats)) ?></small>
                    <h3><?= $style ?></h3>
                    <p><?= $advice ?></p><p><?= $example ?></p>
                    <button type="button" data-try="<?= $treeId === 'spell' ? 'magic' : $treeId ?>">Essayer en <?= $treeId === 'spell' ? 'Magie' : $title ?></button>
                </article>
            <?php endforeach ?>
        </div>
    </section>
    <section data-panel="build" hidden>
        <h2>Préparer mon personnage</h2>
        <p>Ajoutez des compétences dans l’ordre où vous les apprendriez. Vous pouvez retirer vos essais à tout moment. Le simulateur ignore votre budget en or et en ressources. Aucun achat ni oubli réel.</p>
        <div class="sk-box">
            <div class="sk-actions">
                <label>Départ
                    <select data-base>
                        <option value="current">Mon personnage</option>
                        <option value="blank">Feuille vierge</option>
                    </select>
                </label>
                <button type="button" data-reset>Réinitialiser cet essai</button>
            </div>
            <p data-count></p>
            <div class="sk-actions" data-choices></div>
            <small>Chaque départ conserve son essai tant que la page reste ouverte. Retirer un prérequis retire aussi les choix qui en dépendent.</small>
        </div>
        <details><summary>Comment débloquer les niveaux ?</summary>
            <p>En Mêlée, Distance et Magie, apprenez deux compétences de chaque niveau inférieur. Un seul de ces arbres peut atteindre le niveau 4. En Survie et Furtivité, une par niveau suffit. Les passifs comptent aussi.</p>
            <p>Chaque sort occupe un emplacement de son niveau ouvert par un passif de Magie. Les sorts ont leur propre limite.</p>
        </details>
        <div class="sk-actions">
            <label>Arbre
                <select data-tree>
                    <?php foreach ($paths as $treeId => $path): ?>
                        <option value="<?= $treeId ?>"><?= $path[0] ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <label><input type="checkbox" data-open> Disponibles uniquement</label>
        </div>
        <p data-status role="status"></p>
        <button type="button" data-retry hidden>Réessayer</button>
        <div class="sk-grid" data-items></div>
    </section>
    <section data-panel="skills" hidden>
