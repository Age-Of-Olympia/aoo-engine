<?php
/**
 * Monsters (admin → Le monde → Monstres): how each type behaves and what it
 * drops, placing one by hand, and the numbers they all go by.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Monster\MonsterCatalog;
use App\Monster\MonsterLife;
use App\Monster\MonsterRepository;
use App\Monster\MonsterRules;
use App\Service\CsrfProtectionService;
use Classes\View;

const EMPTY_LOOT_LINES = 2;

$catalog = new MonsterCatalog();
$rules = new MonsterRules();

if (isset($_POST['type_save'])) {
    handleAdminPost('monsters.php', static function () use ($catalog): string {
        $loot = [];
        foreach ((array) ($_POST['loot_item'] ?? []) as $line => $item) {
            if ((string) $item !== '') {
                $loot[] = ['item' => (string) $item, 'n_min' => (int) ($_POST['loot_min'][$line] ?? 1),
                    'n_max' => (int) ($_POST['loot_max'][$line] ?? 1), 'chance' => (int) ($_POST['loot_chance'][$line] ?? 100)];
            }
        }
        $catalog->save((int) ($_POST['race_id'] ?? 0), MonsterCatalog::behaviour($_POST), $loot);

        return 'Monstre enregistré.';
    });
}
if (isset($_POST['rules_save'])) {
    handleAdminPost('monsters.php', static function () use ($rules): string {
        foreach (array_intersect_key($_POST, MonsterRules::LEAST) as $name => $value) {
            $rules->set($name, (int) $value);
        }

        return 'Réglages enregistrés.';
    });
}
if (isset($_POST['tempers_save'])) {
    handleAdminPost('monsters.php', static function () use ($catalog): string {
        $catalog->saveTempers(postedLines());

        return 'Tempéraments enregistrés.';
    });
}
if (isset($_POST['chances_save'])) {
    handleAdminPost('monsters.php', static function () use ($catalog): string {
        $catalog->saveNoticeChances(postedLines());

        return 'Chances enregistrées.';
    });
}
if (isset($_POST['fires_save'])) {
    handleAdminPost('monsters.php', static function () use ($catalog): string {
        $catalog->saveFires(postedLines());

        return 'Feux enregistrés.';
    });
}
if (isset($_POST['place'])) {
    handleAdminPost('monsters.php', static function (): string {
        $cell = (object) ['x' => (int) $_POST['x'], 'y' => (int) $_POST['y'], 'z' => (int) $_POST['z'], 'plan' => (string) ($_POST['plan'] ?? '')];
        if (!plans()->exists($cell->plan)) {
            throw new InvalidArgumentException('Plan inconnu.');
        }
        $id = (new MonsterLife())->appear((string) ($_POST['race'] ?? ''), (int) View::get_coords_id($cell));

        return 'Monstre posé en ' . $cell->x . ',' . $cell->y . ',' . $cell->z . ' (n° ' . $id . ').';
    });
}

$token = (new CsrfProtectionService())->renderTokenField();
$tempers = array_column($catalog->tempers(), 'label', 'code');
$hints = array_column($catalog->tempers(), 'hint', 'code');
$conn = EntityManagerFactory::getEntityManager()->getConnection();
$actions = $conn->fetchAllKeyValue('SELECT name, name FROM actions ORDER BY name');
$items = $conn->fetchAllKeyValue("SELECT name, IF(MAX(label) <> '', MAX(label), name) FROM items GROUP BY name ORDER BY 2");
$carcassTypes = $catalog->carcassTypes();
$types = $catalog->all();

$cards = '';
foreach ($types as $type) {
    $lines = '';
    foreach ([...$type['loot'], ...array_fill(0, EMPTY_LOOT_LINES, ['item' => null, 'n_min' => 1, 'n_max' => 1, 'chance' => 50])] as $loot) {
        $lines .= '<div class="form-row align-items-end mb-2">'
            . formField('Objet', formSelect('loot_item[]', $items, $loot['item'], '— aucun —'), 'form-group col-md-5 mb-0')
            . formField('De', formInput('loot_min[]', (string) $loot['n_min'], 'type="number" min="1"'), 'form-group col-md-2 mb-0')
            . formField('à', formInput('loot_max[]', (string) $loot['n_max'], 'type="number" min="1"'), 'form-group col-md-2 mb-0')
            . formField('Chance (%)', formInput('loot_chance[]', (string) $loot['chance'], 'type="number" min="1" max="100"'), 'form-group col-md-2 mb-0')
            . '</div>';
    }
    $cards .= formCard($type['label'] . ' (' . $type['alive'] . ' en jeu)', '<form method="post">' . $token
        . '<input type="hidden" name="race_id" value="' . $type['race_id'] . '"><div class="form-row">'
        . formField('Tempérament', formSelect('temper', $tempers, $type['temper']), 'form-group col-md-3', (string) $hints[$type['temper']])
        . formField('Rang', formInput('level', (string) $type['level'], 'type="number" min="1"'), 'form-group col-md-2')
        . formField('XP à partager', formInput('xp', (string) $type['xp'], 'type="number" min="0" placeholder="' . 10 * $type['level'] . '"'), 'form-group col-md-2', 'Vide : rang × 10.')
        . formField('Poursuite', formInput('chase_range', (string) $type['chase_range'], 'type="number" min="0"'), 'form-group col-md-2', 'Cases au-delà de son territoire.')
        . formField('Territoire', formInput('territory_radius', (string) $type['territory_radius'], 'type="number" min="0"'), 'form-group col-md-2', 'Rayon hors biome, ou autour de son repaire.')
        . formField('Meute', formInput('pack_size', (string) $type['pack_size'], 'type="number" min="1"'), 'form-group col-md-1', 'Nés ensemble.')
        . '</div><div class="form-row">'
        . formField('Verbe de l\'attaque', formInput('attack_text', $type['attack_text'], 'maxlength="30" placeholder="mord"'), 'form-group col-md-3', 'Le loup vous <i>mord</i> : -8 PV.')
        . formField('Action d\'attaque', formSelect('attack_action', $actions, $type['attack_action']), 'form-group col-md-3', 'Elle doit accepter la portée choisie.')
        . formField('Portée', formInput('attack_range', (string) $type['attack_range'], 'type="number" min="1"'), 'form-group col-md-2', 'Cases. À partir de 2, il tire et garde ses distances.')
        . formField('Indice de sa présence', formInput('sign_text', (string) $type['sign_text'], 'maxlength="120" placeholder="Un hurlement monte"'), 'form-group col-md-6', 'Lu parfois en marchant, avant de le voir. Le jeu ajoute la direction. Vide : aucun indice.')
        . '</div>' . formCheckbox('starts_asleep', $type['starts_asleep'], 'Endormi à l\'apparition')
        . formCheckbox('keeps_to_lair', $type['keeps_to_lair'], 'Reste autour de son repaire, même dans un biome')
        . formCheckbox('fears_fire', $type['fears_fire'], 'Craint le feu : n\'attaque pas un joueur protégé par un feu (liste plus bas), sauf s\'il l\'a provoqué')
        . '<h6 class="mt-3">Butin</h6><div class="form-row">'
        . formField('Carcasse', formSelect('carcass', $carcassTypes, $type['carcass'], '— aucune, le butin tombe au sol —'), 'form-group col-md-5', 'Elle garde le butin. Un joueur la dépèce depuis une case voisine.')
        . '</div>' . $lines
        . '<button class="btn btn-primary" name="type_save" value="1">Enregistrer</button>'
        . ' <a class="btn btn-outline-secondary" href="/admin/races.php?edit=' . $type['race_id'] . '">Caracs</a></form>');
}

/** card => setting => label, help */
$settings = [
    'Protection des joueurs' => [
        MonsterRules::ATTACK_DELAY => ['Délai avant la première attaque (h)', 'Après avoir repéré le joueur, pendant le tour du monstre. Sans effet si le joueur l\'attaque ou vient à son contact.'],
        MonsterRules::MAX_ATTACKERS => ['Attaquants par joueur', ''],
        MonsterRules::MAX_ATTACKS => ['Attaques par joueur', ''],
        MonsterRules::LIMIT_WINDOW => ['Sur une durée de (h)', ''],
        MonsterRules::HUNT_LENGTH => ['Durée d\'une chasse (h)', 'Ensuite, le monstre abandonne.'],
        MonsterRules::RESPITE => ['Répit après une morsure (h)', 'Les autres monstres ne chassent pas le joueur : ils le suivent des yeux ou s\'enfuient. S\'il en attaque un, ce monstre riposte.'],
        MonsterRules::LATE => ['Retard toléré (h)', 'Au-delà, un joueur qui n\'a pas repris son tour est absent : les monstres le laissent.'],
        MonsterRules::HIDDEN_FROM => ['Apparition loin des joueurs', 'Cases : aucun monstre n\'apparaît plus près.'],
    ],
    'Perception' => [
        MonsterRules::SIGHT_MAX => ['Vue maximale', 'Cases. Limite la Perception des monstres et la portée des indices ; plus elle est grande, plus chaque pas de joueur coûte au serveur.'],
        MonsterRules::SCENT => ['Flair', 'Cases : il suit jusque-là un joueur qui l\'a attaqué, même sans le voir.'],
        MonsterRules::SIGN_ONE_IN => ['Un indice lu tous les … pas', 'En moyenne, près d\'un monstre encore hors de vue.'],
    ],
    'Jugement d\'un combat' => [
        MonsterRules::MISJUDGEMENT => ['Erreur de jugement (%)', 'Il se croit plus fort ou plus faible, jusqu\'à ce point.'],
        MonsterRules::ALLIES_RANGE => ['Meute à ses côtés', 'Cases.'],
        MonsterRules::COMPANIONS_RANGE => ['Joueurs qui comptent contre lui', 'Cases autour de lui ou de sa cible.'],
        MonsterRules::RECOVERY_WEIGHT => ['Poids de la récupération (%)', 'Part des PV récupérés par tour déduite des dégâts.'],
        MonsterRules::DAUNTING => ['Crâne « Dangereux » à partir de (%)', '100 : le combat paraît égal au joueur.'],
    ],
    'Déplacements' => [
        MonsterRules::SAFE_DISTANCE => ['Distance de sécurité', 'Cases : il cesse alors de fuir.'],
        MonsterRules::RUNS_ONE_IN => ['Élan de fuite : 1 mouvement sur', 'Part des mouvements restants dépensée d\'un coup. 1 : tous.'],
        MonsterRules::LIMPS_UNDER => ['Boite sous (% des PV)', 'Seulement quand il fuit.'],
        MonsterRules::LIMP => ['Mouvements divisés par', 'Quand il boite.'],
        MonsterRules::STROLL => ['Promenade', 'Cases au plus par tour.'],
        MonsterRules::PACK_SPREAD => ['Écart dans une meute', 'Cases, en promenade.'],
        MonsterRules::PROWL => ['Rôde autour du feu', 'Cases : à cette distance, le joueur en est averti.'],
    ],
];
$settingCards = '';
foreach ($settings as $title => $fields) {
    $inputs = '';
    foreach ($fields as $name => [$label, $help]) {
        $inputs .= formField($label, formInput($name, (string) $rules->get($name), 'type="number" min="' . MonsterRules::LEAST[$name] . '"'), 'form-group col-md-3', $help);
    }
    $settingCards .= formCard($title, '<form method="post">' . $token . '<div class="form-row">' . $inputs . '</div>'
        . '<button class="btn btn-primary" name="rules_save" value="1">Enregistrer</button></form>');
}

$number = static fn (string $name, string $value): string => formInput($name, $value, 'type="number" min="0" style="width:6rem"');
$text = static fn (string $name, string $value): string => formInput($name, $value, 'maxlength="255" style="min-width:9rem"');
$yesNo = static fn (string $name, string $value): string => formSelect($name, ['1' => 'oui', '0' => 'non'], $value === '' ? '0' : $value, null, 'class="form-control" style="min-width:5rem"');
$temperCard = formCard('Tempéraments', '<form method="post">' . $token
    . '<p class="text-muted">Le monstre compare sa force à celle du joueur : 100 % est un combat égal, 200 % un combat deux fois à son avantage.</p>'
    . renderLineEditor([
        'code' => ['Code', $text], 'label' => ['Nom', $text], 'hint' => ['Description', $text], 'attacks_from' => ['Attaque à partir de (%)', $number],
        'flees_under' => ['Fuit en dessous de (%)', $number], 'hesitation' => ['Une fois en fuite, ce seuil × (%)', $number],
        'dying_under' => ['Fuit toujours sous (% des PV)', $number], 'frightening' => ['Effraie les autres bêtes', $yesNo],
    ], array_values($catalog->tempers()), 1) . '<button class="btn btn-primary" name="tempers_save" value="1">Enregistrer</button></form>');
$chances = [];
foreach ((new MonsterRepository())->noticeChances()->lines as $distance => [$awake, $asleep]) {
    $chances[] = ['distance' => $distance, 'awake' => $awake, 'asleep' => $asleep];
}
$chanceCard = formCard('Chances de repérer un joueur', '<form method="post">' . $token
    . '<p class="text-muted">À chaque pas ou action du joueur en vue. Entre deux lignes, la chance varie peu à peu.</p>'
    . renderLineEditor(['distance' => ['Distance (cases)', $number], 'awake' => ['Éveillé (%)', $number], 'asleep' => ['Endormi (%)', $number]], $chances)
    . '<button class="btn btn-primary" name="chances_save" value="1">Enregistrer</button></form>');
$fireCard = formCard('Feux qui éloignent les monstres', '<form method="post">' . $token
    . '<p class="text-muted">Un monstre qui craint le feu n\'attaque pas un joueur près d\'un de ces bâtiments, ou qui porte un de ces objets.</p>'
    . renderLineEditor([
        'name' => ['Code du bâtiment ou de l\'objet', $text],
        'kind' => ['Sorte', static fn (string $name, string $value): string => formSelect($name, [MonsterCatalog::BUILDING => 'bâtiment posé', MonsterCatalog::WORN => 'objet porté'], $value)],
        'reach' => ['Portée (cases, bâtiment seulement)', $number],
    ], $catalog->fires()) . '<button class="btn btn-primary" name="fires_save" value="1">Enregistrer</button></form>');

$place = '<form method="post" class="form-row align-items-end">' . $token
    . formField('Monstre', formSelect('race', array_column($types, 'label', 'name')), 'form-group col-md-3')
    . formField('Plan', formSelect('plan', plan_choices()), 'form-group col-md-3')
    . formField('x', formInput('x', '0', 'type="number" required'), 'form-group col-md-1')
    . formField('y', formInput('y', '0', 'type="number" required'), 'form-group col-md-1')
    . formField('z', formInput('z', '0', 'type="number" required'), 'form-group col-md-1')
    . '<div class="form-group col-md-2"><button class="btn btn-primary" name="place" value="1">Poser</button></div></form>';

echo admin_layout('Monstres', (Modules::used(Module::Monsters) ? '' : '<div class="alert alert-warning">Le module Monstres est désactivé :'
        . ' aucun monstre n\'apparaît ni ne joue. On l\'active dans <a href="/admin/modules.php">Administration › Modules</a>.</div>')
    . formCard('Poser un monstre', $place) . $cards . $settingCards . $temperCard . $chanceCard . $fireCard, [
    'intro' => 'Où et combien de monstres apparaissent se règle sur chaque biome, page <a href="/admin/biomes.php">Biomes</a>, avec ce qui y pousse.'
        . ' Un monstre posé ici reste autour de sa case.',
    'actions' => bundleButtons('monster'),
]);
