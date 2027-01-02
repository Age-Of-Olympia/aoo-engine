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
$profiles = require __DIR__ . '/skill-profiles.php';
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
<link rel="stylesheet" href="css/skill-tabs.css?v=10">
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
        <h2 id="sk-role-label">Quel rôle vais-je endosser ?</h2>
        <div class="sk-actions sk-roles" role="radiogroup" aria-labelledby="sk-role-label">
            <label><input type="radio" name="profile-role" value="Tous" checked> Tous</label>
            <?php foreach ([
                'DPS' => 'DPS, pour <em lang="en">Damage Per Second</em>. Ce rôle a pour objectif de faire un maximum de dégâts en un minimum de temps pour tuer rapidement ses adversaires.',
                'Tank' => 'Ce rôle a pour objectif d’être capable d’encaisser les attaques. Que ce soit par le biais d’esquives ou de réduction des dégâts, c’est un personnage qui sera en première ligne.',
                'Support' => 'Ce rôle a pour objectif d’aider ses camarades. Il peut agir par le biais de soins ou de bénédictions pour ses alliés mais également via des malédictions qui vont entraver les adversaires.',
            ] as $role => $description): ?>
                <div class="sk-role">
                    <label>
                        <input type="radio" name="profile-role" value="<?= $role ?>" aria-describedby="sk-tip-<?= $role ?>">
                        <span><?= $role ?></span>
                    </label>
                    <div class="sk-role-tip" role="tooltip" id="sk-tip-<?= $role ?>"><?= $description ?></div>
                </div>
            <?php endforeach ?>
        </div>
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
        </div>
        <div class="sk-results" role="status" data-profile-count></div>
        <div class="sk-grid">
            <?php foreach ($profileScores as $name => $score):
                $profile = $profiles[$name];
                $stats = $profile['stats']; ?>
                <article data-roles="<?= implode(' ', $profile['roles']) ?>" data-match="<?= implode(' ', $stats) ?>">
                    <h3><?= htmlspecialchars($name, ENT_QUOTES) ?></h3>
                    <?php if ($score && $score === reset($profileScores)): ?>
                        <strong class="sk-match" data-invested>En accord avec vos améliorations</strong>
                    <?php endif ?>
                    <strong class="sk-match" data-score hidden></strong>
                    <small><b><?= implode(' · ', array_map(fn($stat) => CARACS[$stat], $stats)) ?></b></small>
                    <p><?= htmlspecialchars($profile['description'], ENT_QUOTES) ?></p>
                    <p><strong class="sk-profile-label">Conseils</strong><br>
                        <?= htmlspecialchars($profile['conseils'], ENT_QUOTES) ?>
                    </p>
                    <div class="sk-favorites">
                        <strong class="sk-profile-label">Arbres privilégiés :</strong>
                        <ul>
                            <?php foreach ($profile['trees'] as $treeId): ?>
                                <li><?= htmlspecialchars($trees[$treeId], ENT_QUOTES) ?></li>
                            <?php endforeach ?>
                        </ul>
                        <button type="button" data-simulate-profile="<?= htmlspecialchars($name, ENT_QUOTES) ?>">Simuler le profil</button>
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
                        <optgroup label="Profils sur feuille vierge">
                            <?php foreach ($profiles as $name => $profile): ?>
                                <option value="<?= htmlspecialchars($name, ENT_QUOTES) ?>" data-first-tree="<?= $profile['trees'][0] ?>"><?= htmlspecialchars($name, ENT_QUOTES) ?></option>
                            <?php endforeach ?>
                        </optgroup>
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
