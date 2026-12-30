<?php
/** Monster settings (admin → Le monde → Monstres → Réglages): the numbers they all go by. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/monster-helpers.php';

use App\Monster\MonsterRules;

saveMonsterRules('monster-settings.php');

echo admin_layout('Réglages des monstres', monsterModuleNotice() . monsterRuleCards([
    'Protection des joueurs' => [
        MonsterRules::ATTACK_DELAY => ['Délai avant la première attaque (heures)', 'Temps entre le moment où le monstre repère un joueur et sa première attaque. Il n\'attend pas si le joueur l\'attaque ou s\'approche à sa portée.'],
        MonsterRules::MAX_ATTACKERS => ['Nombre maximum d\'attaquants par joueur', 'Pendant la période de calcul. Un joueur qui attaque un monstre n\'est plus protégé contre lui.'],
        MonsterRules::MAX_ATTACKS => ['Nombre maximum d\'attaques par joueur', 'Pendant la période de calcul.'],
        MonsterRules::LIMIT_WINDOW => ['Période de calcul (heures)', 'Pour les nombres maximums d\'attaquants et d\'attaques.'],
        MonsterRules::HUNT_LENGTH => ['Durée maximale d\'une chasse (heures)', 'Au bout de ce temps, le monstre abandonne.'],
        MonsterRules::RESPITE => ['Répit après une attaque (heures)', 'Quand un monstre vient d\'attaquer un joueur, les autres ne le chassent pas pendant ce temps : ils le suivent des yeux ou s\'enfuient. Ils ripostent quand même s\'il les attaque.'],
        MonsterRules::LATE => ['Joueur absent après (heures)', 'Si un joueur n\'a toujours pas pris son nouveau tour après ce temps, les monstres arrêtent de le chasser.'],
        MonsterRules::HIDDEN_FROM => ['Distance d\'apparition (cases)', 'Les monstres n\'apparaissent jamais plus près d\'un joueur.'],
    ],
    'Estimation d\'un combat' => [
        MonsterRules::MISJUDGEMENT => ['Erreur d\'estimation (%)', 'Écart maximum, en plus ou en moins, quand le monstre estime sa propre force.'],
        MonsterRules::ALLIES_RANGE => ['Distance des alliés (cases)', 'Quand le monstre estime sa force, il ajoute celle des membres de sa meute situés à cette distance ou moins.'],
        MonsterRules::COMPANIONS_RANGE => ['Distance des adversaires (cases)', 'Le monstre tient compte de tous les joueurs à cette distance de lui ou de sa cible.'],
        MonsterRules::RECOVERY_WEIGHT => ['Prise en compte de la récupération (%)', 'Quand le monstre estime les dégâts par tour, il en soustrait ce pourcentage des PV récupérés à chaque tour.'],
        MonsterRules::SWITCH_GAP => ['Écart pour changer de proie (cases)', 'Un monstre change de proie si un autre joueur est plus proche d\'autant de cases, ou à côté de lui. Il le fait une fois par tour au plus, et jamais si sa proie l\'a frappé.'],
        MonsterRules::HARD_HIT => ['« Frappe très fort » à partir de (% des PV)', 'La fiche du monstre prévient le joueur quand un seul coup peut lui retirer cette part de ses PV.'],
        MonsterRules::DAUNTING => ['Crâne « Plus fort que vous » à partir de (%)', 'Force du monstre par rapport au joueur qui le regarde, avec tous ses PV. À 100, ils sont de force égale.'],
    ],
    'Déplacements' => [
        MonsterRules::SAFE_DISTANCE => ['Distance de sécurité (cases)', 'Un monstre en fuite s\'arrête quand il est à cette distance du joueur.'],
        MonsterRules::RUNS_ONE_IN => ['Vitesse de fuite : 1 mouvement sur …', 'Part des mouvements restants que le monstre utilise à chaque réaction. Avec 1, il les utilise tous ; avec 2, la moitié.'],
        MonsterRules::LIMPS_UNDER => ['Boite en dessous de (% des PV)', 'Un monstre blessé fuit moins vite.'],
        MonsterRules::LIMP => ['Ralentissement quand il boite', 'Le jeu divise ses mouvements par ce nombre.'],
        MonsterRules::STROLL => ['Promenade (cases)', 'Distance maximale à chaque tour, quand il n\'a pas de cible.'],
        MonsterRules::STROLL_SHARE => ['Mouvements utilisés en promenade (%)', 'Le monstre garde le reste pour fuir ou poursuivre un joueur.'],
        MonsterRules::PACK_SPREAD => ['Écart dans une meute (cases)', 'Distance maximale entre les membres d\'une meute qui se promène.'],
        MonsterRules::FIRE_DISTANCE => ['Distance gardée avec un feu (cases)', 'Un monstre qui craint le feu ne s\'approche pas plus près, sauf pendant son propre tour si le joueur dort hors de portée du feu. Cette distance s\'ajoute à la portée du feu. Si elle est trop courte, un joueur peut l\'attaquer puis revenir se protéger dans le même tour.'],
        MonsterRules::PROWL => ['Recul après une attaque près d\'un feu (cases)', 'Un monstre attaqué par un joueur que le feu protège s\'éloigne d\'autant de cases en plus. Un message prévient aussi le joueur quand un monstre rôde à cette distance de la limite.'],
    ],
]), ['intro' => 'Ces réglages s\'appliquent à tous les monstres.']);
