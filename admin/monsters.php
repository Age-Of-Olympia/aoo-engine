<?php
/**
 * Monsters (admin → Le monde → Monstres → Créatures): the list, how each one
 * behaves and what it drops, and placing one by hand.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/monster-helpers.php';

use App\Factory\EntityManagerFactory;
use App\Monster\MonsterCatalog;
use App\Monster\MonsterLife;
use App\Service\CsrfProtectionService;
use Classes\View;

const EMPTY_LOOT_LINES = 2;

$catalog = new MonsterCatalog();

if (isset($_POST['type_save'])) {
    handleAdminPost('monsters.php?edit=' . (int) ($_POST['race_id'] ?? 0), static function () use ($catalog): string {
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
$types = $catalog->all();
$tempers = $catalog->tempers();

$edited = array_column($types, null, 'race_id')[(int) ($_GET['edit'] ?? 0)] ?? null;
if ($edited !== null) {
    echo admin_layout(e($edited['label']), monsterModuleNotice() . monsterForm($edited, $catalog, $tempers, $token), ['back' => ['/admin/monsters.php', 'Créatures']]);
    exit;
}

$itemLabels = monsterItemLabels();
$rows = array_map(static fn (array $type): string => '<tr><td><a href="?edit=' . $type['race_id'] . '">' . e($type['label']) . '</a></td>'
    . '<td>' . e($tempers[$type['temper']]['label'] ?? $type['temper']) . '</td><td>' . $type['level'] . '</td><td>' . $type['alive'] . '</td>'
    . '<td>' . e(implode(', ', array_map(static fn (array $loot): string => $itemLabels[$loot['item']] ?? $loot['item'], $type['loot']))) . '</td>'
    . '<td><a class="btn btn-sm btn-outline-primary" href="?edit=' . $type['race_id'] . '">Modifier</a></td></tr>', $types);

$place = '<form method="post" class="form-row align-items-end">' . $token
    . formField('Monstre', formSelect('race', array_column($types, 'label', 'name')), 'form-group col-md-3')
    . formField('Plan', formSelect('plan', plan_choices()), 'form-group col-md-3')
    . formField('x', formInput('x', '0', 'type="number" required'), 'form-group col-md-1')
    . formField('y', formInput('y', '0', 'type="number" required'), 'form-group col-md-1')
    . formField('z', formInput('z', '0', 'type="number" required'), 'form-group col-md-1')
    . '<div class="form-group col-md-2"><button class="btn btn-primary" name="place" value="1">Poser</button></div></form>';

echo admin_layout('Monstres', monsterModuleNotice()
    . renderTable(['Créature', 'Tempérament', 'Rang', 'En jeu', 'Butin', ''], $rows)
    . formCard('Poser un monstre', $place, 'card mt-3'), [
    'intro' => 'Pour choisir les monstres de chaque biome et leur nombre : page <a href="/admin/biomes.php">Biomes</a>.'
        . ' Un monstre posé depuis cette page reste autour de sa case.',
    'actions' => bundleButtons('monster'),
]);

/**
 * @param array<string, mixed> $type a line of MonsterCatalog::all()
 * @param array<string, array<string, scalar|null>> $tempers MonsterCatalog::tempers()
 */
function monsterForm(array $type, MonsterCatalog $catalog, array $tempers, string $token): string
{
    $carcassTypes = $catalog->carcassTypes();
    $actions = EntityManagerFactory::getEntityManager()->getConnection()->fetchAllKeyValue('SELECT name, name FROM actions ORDER BY name');
    $items = monsterItemLabels();

    $lines = '';
    foreach ([...$type['loot'], ...array_fill(0, EMPTY_LOOT_LINES, ['item' => null, 'n_min' => 1, 'n_max' => 1, 'chance' => 50])] as $loot) {
        $lines .= '<div class="form-row align-items-end mb-2">'
            . formField('Objet', formSelect('loot_item[]', $items, $loot['item'], '— aucun —'), 'form-group col-md-5 mb-0')
            . formField('De', formInput('loot_min[]', (string) $loot['n_min'], 'type="number" min="1"'), 'form-group col-md-2 mb-0')
            . formField('à', formInput('loot_max[]', (string) $loot['n_max'], 'type="number" min="1"'), 'form-group col-md-2 mb-0')
            . formField('Chance (%)', formInput('loot_chance[]', (string) $loot['chance'], 'type="number" min="1" max="100"'), 'form-group col-md-2 mb-0')
            . '</div>';
    }
    return formCard('Fiche (' . $type['alive'] . ' en jeu)', '<form method="post">' . $token
        . '<input type="hidden" name="race_id" value="' . $type['race_id'] . '"><h6>Comportement</h6><div class="form-row">'
        . formField('Tempérament', formSelect('temper', array_column($tempers, 'label', 'code'), $type['temper']), 'form-group col-md-3 mb-3', (string) $tempers[$type['temper']]['hint'])
        . formField('Rang', formInput('level', (string) $type['level'], 'type="number" min="1"'), 'form-group col-md-1 mb-3')
        . formField('XP à partager', formInput('xp', (string) $type['xp'], 'type="number" min="0" placeholder="' . 10 * $type['level'] . '"'), 'form-group col-md-2 mb-3', 'Si le champ est vide : rang × 10.')
        . formField('Poursuite (cases)', formInput('chase_range', (string) $type['chase_range'], 'type="number" min="0"'), 'form-group col-md-2 mb-3', 'Distance de poursuite en dehors de son territoire.')
        . formField('Territoire (cases)', formInput('territory_radius', (string) $type['territory_radius'], 'type="number" min="0"'), 'form-group col-md-2 mb-3', 'Rayon autour de son point d\'apparition, s\'il n\'est pas dans un biome ou s\'il reste près de ce point.')
        . formField('Meute', formInput('pack_size', (string) $type['pack_size'], 'type="number" min="1"'), 'form-group col-md-2 mb-3', 'Nombre de monstres qui apparaissent ensemble.')
        . formField('Indice à l\'approche', formInput('sign_text', (string) $type['sign_text'], 'maxlength="120" placeholder="Un hurlement monte"'), 'form-group col-md-6 mb-3', 'Message affiché de temps en temps à un joueur qui passe à proximité sans voir le monstre. Le jeu ajoute la direction. Si le champ est vide, il n\'y a pas d\'indice.')
        . '</div>'
        . '<div>' . formCheckbox('starts_asleep', $type['starts_asleep'], 'Dort quand il apparaît') . '</div>'
        . '<div>' . formCheckbox('keeps_to_lair', $type['keeps_to_lair'], 'Reste près de son point d\'apparition, même dans un biome') . '</div>'
        . '<div>' . formCheckbox('fears_fire', $type['fears_fire'], 'Craint le feu : il n\'attaque pas un joueur protégé par un feu (voir la page Feux). Si ce joueur l\'attaque, il riposte seulement sur le moment') . '</div>'
        . '<h6 class="mt-4">Attaque</h6><div class="form-row">'
        . formField('Verbe de l\'attaque', formInput('attack_text', $type['attack_text'], 'maxlength="30" placeholder="mord"'), 'form-group col-md-3 mb-3', 'Par exemple « mord » : « Loup vous mord : -8 PV. »')
        . formField('Action d\'attaque', formSelect('attack_action', $actions, $type['attack_action']), 'form-group col-md-3 mb-3', 'Choisir une action qui fonctionne à la portée indiquée.')
        . formField('Portée (cases)', formInput('attack_range', (string) $type['attack_range'], 'type="number" min="1"'), 'form-group col-md-2 mb-3', 'À partir de 2, le monstre attaque à distance et recule quand on s\'approche.')
        . formField('Ripostes', formInput('strike_backs', (string) $type['strike_backs'], 'type="number" min="0"'), 'form-group col-md-4 mb-3', 'Nombre de coups auxquels il répond pendant chaque tour du joueur qui l\'attaque. Une riposte ne consomme pas ses actions, et le joueur ne connaît pas ce nombre.')
        . '</div>'
        . '<h6 class="mt-4">Butin</h6><div class="form-row">'
        . formField('Carcasse', formSelect('carcass', $carcassTypes, $type['carcass'], '— aucune —'), 'form-group col-md-5 mb-3', 'Elle contient le butin, et les joueurs la dépècent depuis une case voisine. Sans carcasse, le butin tombe au sol.')
        . '</div>' . $lines
        . '<button class="btn btn-primary" name="type_save" value="1">Enregistrer</button>'
        . ' <a class="btn btn-outline-secondary" href="/admin/races.php?edit=' . $type['race_id'] . '">Caractéristiques</a></form>');
}

/** @return array<string, string> name => label */
function monsterItemLabels(): array
{
    return EntityManagerFactory::getEntityManager()->getConnection()
        ->fetchAllKeyValue("SELECT name, IF(MAX(label) <> '', MAX(label), name) FROM items GROUP BY name ORDER BY 2");
}
