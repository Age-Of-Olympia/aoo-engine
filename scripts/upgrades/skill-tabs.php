<?php
/** @var \Classes\Player $player */
$trees = [
    'melee' => 'Mêlée',
    'distance' => 'Distance',
    'magic' => 'Magie',
    'spell' => 'Sorts',
    'survival' => 'Survie',
    'stealth' => 'Furtivité',
];
$profiles = [
    'Guerrier polyvalent' => [
        'stats' => ['cc', 'f', 'e', 'res', 'mvt', 'pv'],
        'trees' => ['melee', 'survival'],
        'description' => 'Vous aimez prendre la tête du groupe et tenir le terrain. Gardez assez de Mvt pour rejoindre un allié menacé. Une fois au contact, votre E et votre Rés vous aident à supporter les ripostes physiques et magiques.',
    ],
    'Guerrier offensif' => [
        'stats' => ['cc', 'f', 'a'],
        'trees' => ['melee'],
        'description' => 'Vous cherchez à abattre une cible en une série de coups. La CC vous aide à toucher, la F rend chaque coup plus lourd et les A vous permettent d’enchaîner. Choisissez une cible que vous pouvez finir avant sa riposte.',
    ],
    'Guerrier ouvreur' => [
        'stats' => ['cc'],
        'trees' => ['melee'],
        'description' => 'Vous frappez le premier pour préparer les coups du groupe. Misez sur la CC pour toucher même un adversaire difficile à atteindre, puis laissez vos alliés exploiter les malus qu’il a accumulés.',
    ],
    'Duelliste' => [
        'stats' => ['cc', 'fm'],
        'trees' => ['melee', 'survival'],
        'description' => 'Vous aimez les face-à-face, même contre un adversaire qui manie la magie. Votre CC vous sert dans les échanges au contact et votre FM vous aide à résister aux sorts. Isolez votre adversaire pour limiter les attaques venues d’ailleurs.',
    ],
    'Archer polyvalent' => [
        'stats' => ['ct', 'f', 'agi', 'e', 'res', 'p', 'pv'],
        'trees' => ['distance', 'survival'],
        'description' => 'Vous voulez continuer à tirer même quand l’ennemi se rapproche. La P vous aide à repérer les menaces et l’Agi à esquiver. Si un coup passe, votre E, votre Rés et vos PV vous laissent le temps de vous replacer.',
    ],
    'Archer glass canon' => [
        'stats' => ['ct', 'f', 'a'],
        'trees' => ['distance'],
        'description' => 'Vous misez sur une volée de tirs dévastatrice. Cherchez une ligne de tir dégagée avant de dépenser vos A pour profiter pleinement de votre CT et de votre F. Prévoyez un abri à portée de mouvement.',
    ],
    'Archer ouvreur' => [
        'stats' => ['ct', 'p'],
        'trees' => ['distance'],
        'description' => 'Vous repérez la cible avant le reste du groupe et ouvrez le feu. Privilégiez la précision du premier tir, puis indiquez à vos alliés quel adversaire viser pour concentrer les attaques.',
    ],
    'Mage polyvalent' => [
        'stats' => ['fm', 'pui', 'e', 'res', 'mvt', 'p', 'pm'],
        'trees' => ['magic', 'spell'],
        'description' => 'Vous aimez adapter vos sorts à la situation. Gardez des PM en réserve et utilisez vos Mvt pour trouver un bon angle. Votre E et votre Rés vous permettent de rester dans le combat quand les ennemis vous prennent pour cible.',
    ],
    'Mage glass canon' => [
        'stats' => ['fm', 'pui', 'a', 'p'],
        'trees' => ['magic', 'spell'],
        'description' => 'Vous voulez lancer plusieurs sorts offensifs avant que l’ennemi puisse réagir. Repérez votre cible grâce à la P, puis combinez FM et Pui pour la toucher et lui infliger de lourds dégâts. Surveillez vos PM avant de vous exposer.',
    ],
    'Mage ouvreur' => [
        'stats' => ['fm', 'p', 'rm', 'pm'],
        'trees' => ['magic', 'spell'],
        'description' => 'Vous engagez le combat à distance pour faciliter l’offensive de vos alliés. La P vous aide à choisir la cible et la FM à l’atteindre. Avec une bonne réserve de PM et de la RM, vous pouvez préparer le terrain à chaque engagement.',
    ],
    'Soigneur' => [
        'stats' => ['fm', 'rm', 'pm', 'res', 'e'],
        'trees' => ['magic', 'spell'],
        'description' => 'Vous restez assez près du front pour secourir un allié dès qu’il vacille. Les PM et la RM vous permettent d’enchaîner les soins, tandis que l’E et la Rés vous aident à tenir sous le feu ennemi. Pensez aussi à la Rés du blessé, qui intervient dans les soins reçus.',
    ],
    'Esquiveur' => [
        'stats' => ['fm', 'agi'],
        'trees' => ['survival'],
        'description' => 'Vous préférez éviter les coups. Associez l’Agi pour les esquives et la FM pour la défense magique. Surveillez vos malus de défense et décrochez avant que trop d’adversaires ne vous prennent pour cible.',
    ],
    'Tank' => [
        'stats' => ['e', 'res', 'pv'],
        'trees' => ['survival'],
        'description' => 'Vous tenez les passages étroits et couvrez les alliés fragiles. L’E réduit les dégâts physiques et la Rés les dégâts magiques. Vos PV vous donnent une marge pour rester en position jusqu’au prochain soin.',
    ],
    'Guerrier-Mage' => [
        'stats' => ['cc', 'f', 'fm', 'pui'],
        'trees' => ['melee', 'magic'],
        'description' => 'Vous alternez coups et sorts selon les défenses de votre adversaire. Contre une forte E, exploitez votre FM et votre Pui. Face à une forte Rés, revenez au contact pour tirer parti de votre CC et de votre F.',
    ],
    'Archer-Mage' => [
        'stats' => ['ct', 'f', 'fm', 'pui'],
        'trees' => ['distance', 'magic'],
        'description' => 'Vous avez deux façons de menacer une cible à distance. Utilisez votre CT et votre F pour économiser vos PM en tirant, puis passez aux sorts offensifs quand les défenses physiques adverses freinent vos flèches.',
    ],
    'Maudisseur' => [
        'stats' => ['fm', 'rm', 'pm'],
        'trees' => ['magic', 'spell'],
        'description' => 'Vous cherchez à affaiblir l’adversaire sur la durée. Choisissez une malédiction qui gêne son point fort, puis surveillez quand la renouveler. Votre FM aide à la faire passer et votre RM à récupérer les PM nécessaires.',
    ],
    'Eclaireur' => [
        'stats' => ['mvt', 'p'],
        'trees' => ['stealth'],
        'description' => 'Vous partez en reconnaissance pour guider votre groupe. La P vous permet de repérer les ennemis de loin. Gardez une partie de vos Mvt pour vous replier après avoir identifié une menace ou un passage sûr.',
    ],
];
$caracsService = new \App\Service\PlayerCaracsService();
$availableStats = array_filter(CARACS, static fn(string $key): bool =>
    $key !== 'spd' && $caracsService->getUpgradeProgress($key) !== null, ARRAY_FILTER_USE_KEY);
$upgradesByStat = [];
foreach ($availableStats as $key => $label) {
    $upgradesByStat[$key] = (int) ($player->upgrades->$key ?? 0);
}
arsort($upgradesByStat);
$investments = array_filter($upgradesByStat);
$profileScores = [];
foreach ($profiles as $name => $profile) {
    $profileScores[$name] = array_sum(array_intersect_key($investments, array_flip($profile['stats'])));
}
arsort($profileScores);
?>
<link rel="stylesheet" href="css/skill-tabs.css?v=5">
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
        <div class="sk-box sk-priorities">
            <?php foreach (['primary' => 'principales (obligatoires)', 'secondary' => 'secondaires (optionnelles)'] as $group => $heading): ?>
                <fieldset class="sk-priority-row">
                    <legend>Caractéristiques <?= $heading ?></legend>
                    <div class="sk-stats">
                        <?php foreach ($availableStats as $key => $label): ?>
                            <label title="<?= htmlspecialchars(CARACS_TXT[$key] ?? $label, ENT_QUOTES) ?>">
                                <input type="checkbox" data-priority="<?= $group ?>" value="<?= $key ?>"
                                       aria-label="<?= htmlspecialchars(CARACS_TXT[$key] ?? $label, ENT_QUOTES) ?>">
                                <?= $label ?><?= isset($investments[$key]) ? ' +' . $investments[$key] : '' ?>
                            </label>
                        <?php endforeach ?>
                    </div>
                </fieldset>
            <?php endforeach ?>
            <?php if ($investments): ?>
                <small>Les valeurs précédées de + indiquent vos améliorations actuelles.</small>
            <?php endif ?>
            <div class="sk-actions">
                <button type="button" data-clear-stats>Tout décocher</button>
                <small>Les profils en vert sont classés par nombre de critères secondaires remplis.</small>
            </div>
        </div>
        <div class="sk-results" role="status" data-profile-count></div>
        <div class="sk-grid">
            <?php foreach ($profileScores as $name => $score):
                $profile = $profiles[$name];
                $stats = $profile['stats']; ?>
                <article data-match="<?= implode(' ', $stats) ?>">
                    <h3><?= htmlspecialchars($name, ENT_QUOTES) ?></h3>
                    <?php if ($score && $score === reset($profileScores)): ?>
                        <strong class="sk-match" data-invested>En accord avec vos améliorations</strong>
                    <?php endif ?>
                    <strong class="sk-match" data-score hidden></strong>
                    <small><?= implode(' · ', array_map(fn($stat) => CARACS[$stat], $stats)) ?></small>
                    <p><?= htmlspecialchars($profile['description'], ENT_QUOTES) ?></p>
                    <div class="sk-actions">
                        <?php foreach ($profile['trees'] as $treeId): ?>
                            <button type="button" data-try="<?= $treeId ?>"><?= $treeId === 'spell' ? 'Voir les sorts' : 'Essayer en ' . $trees[$treeId] ?></button>
                        <?php endforeach ?>
                    </div>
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
                    <?php foreach ($trees as $treeId => $title): ?>
                        <option value="<?= $treeId ?>"><?= $title ?></option>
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
