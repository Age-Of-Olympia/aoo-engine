<?php

/**
 * Plays every action that can aim at a character, over HTTP, several times
 * each: hits and misses, whatever the dice give.
 *
 *   php play-actions.php <code folder> <output.json> <port> [name filter, regex]
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/MessageShape.php';

use App\Factory\PlayerFactory;
use Classes\Item;
use Classes\Player;
use Classes\View;

const TIMES = 10;
const PASSWORD = 'throwaway';
const X = 900;
const Y = 900;
/** What to hold for each weapon type an action may ask for. */
const WEAPONS = ['melee' => ['gladius'], 'tir' => ['arc', 'fleche'], 'jet' => ['lance']];
/** These act on an object, a tile or a building. */
const NOT_ON_A_CHARACTER = ['build', 'consume', 'craft', 'dig', 'equip', 'gesture', 'give', 'repair', 'search', 'work'];

final class Scene
{
    private string $held = '';
    private CurlHandle $browser;

    public function __construct(
        private Doctrine\DBAL\Connection $db,
        private string $url,
        public readonly int $actor,
        public readonly int $target,
    ) {
        $this->browser = curl_init();
        curl_setopt_array($this->browser, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 60]);
        $this->post('login.php', ['name' => $actor, 'psw' => PASSWORD]);
    }

    /** @param array<string, int|string> $fields */
    private function post(string $page, array $fields): string
    {
        curl_setopt_array($this->browser, [CURLOPT_URL => $this->url . '/' . $page, CURLOPT_POSTFIELDS => http_build_query($fields)]);

        return (string) curl_exec($this->browser);
    }

    /** Both fighters lightly wounded, rested, with no effect, $distance tiles apart. */
    private function reset(int $distance): void
    {
        $both = $this->actor . ',' . $this->target;
        $this->db->executeStatement("DELETE FROM players_bonus WHERE player_id IN ($both)
            OR player_id IN (SELECT id FROM players WHERE holder_id = {$this->actor})");
        $this->db->executeStatement("DELETE FROM players_effects WHERE player_id IN ($both)");
        $this->db->executeStatement("INSERT INTO players_bonus (player_id, name, n) VALUES ({$this->actor}, 'pv', -5), ({$this->target}, 'pv', -5)");
        $this->db->executeStatement("UPDATE turns SET anti_berserk_time = 0 WHERE player_id IN ($both)");
        // A tired target: without it the attacks of a beginner almost always miss.
        $this->db->executeStatement("UPDATE players SET malus = IF(id = {$this->target}, 12, 0) WHERE id IN ($both)");
        $this->place($this->actor, X);
        $this->place($this->target, X + $distance);
    }

    private function place(int $id, int $x): void
    {
        $coordsId = View::get_coords_id((object) ['x' => $x, 'y' => Y, 'z' => 0, 'plan' => 'gaia']);
        $this->db->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$coordsId, $id]);
        (new App\Service\Map\EntityCellService($this->db))->syncCells($id);
    }

    private function hold(string $weaponType): void
    {
        if ($this->held === $weaponType) {
            return;
        }
        foreach (WEAPONS[$weaponType] as $name) {
            $this->reset(1);
            $answer = $this->post('action.php', ['action' => 'equiper', 'itemId' => Item::get_item_by_name($name)->id, 'rowEquipped' => '0']);
            if (!str_contains($answer, 'Vous équipez')) {
                throw new RuntimeException("cannot hold $name: " . implode(' / ', MessageShape::linesOf($answer)));
            }
        }
        $this->held = $weaponType;
    }

    /** Distance 0 aims at oneself. */
    public function play(string $action, string $weaponType, int $distance): string
    {
        $this->hold($weaponType);
        $this->reset(max(1, $distance));

        $faith = [];
        if (in_array($action, ['prier','consacrer','venerer'], true)) {
            preg_match('/data-token="([^"]+)"/', $this->post('pantheon.php', []), $matches);
            $faith = ['csrf_token'=>$matches[1]??'', 'gesture'=>bin2hex(random_bytes(16))];
        }
        return $this->post('action.php', $faith + [
            'action' => $action,
            'targetId' => $distance === 0 ? $this->actor : $this->target,
            'coordsX' => X + $distance, 'coordsY' => Y, 'coordsZ' => 0, 'coordsPlan' => 'gaia',
        ]);
    }
}

function newCharacter(Doctrine\DBAL\Connection $db, string $name): int
{
    $id = Player::put_player($name . '_' . bin2hex(random_bytes(4)), 'elfe');
    (new App\Service\AccountService())->setPassword($id, password_hash(PASSWORD, PASSWORD_DEFAULT));
    $db->update('players',['pf'=>1000],['id'=>$id]);
    $god=$db->fetchOne('SELECT MIN(god_id) FROM cults');
    if ($god) {
        $db->insert('player_gods',['player_id'=>$id,'god_id'=>$god,'affinity'=>100]);
        $db->insert('pantheon_favorites',['player_id'=>$id,'god_id'=>$god]);
    }

    return $id;
}

/** Keeps what one answer says, or why there is none. */
function noteAnswer(array &$result, string $answer): void
{
    $crash = crashIn($answer);
    if ($crash !== null) {
        $result['crash'] ??= $crash;

        return;
    }
    $result['lines'] += MessageShape::linesOf($answer);
}

function crashIn(string $answer): ?string
{
    return preg_match('~(Fatal error|Warning|Uncaught)[^\n]{0,250}~', strip_tags($answer), $m) ? $m[0] : null;
}

$actor = newCharacter($db, 'Acteur');
$target = newCharacter($db, 'Cible');
$bag = PlayerFactory::legacy($actor);
$bag->get_data();
foreach (['gladius' => 1, 'arc' => 1, 'fleche' => 2000, 'lance' => 1000] as $name => $n) {
    Item::get_item_by_name($name)->add_item($bag, $n);
}

$actions = $db->fetchAllKeyValue(
    "SELECT a.name, COALESCE(MAX(c.parameters), '') FROM actions a
       LEFT JOIN action_conditions c ON c.action_id = a.id AND c.conditionType = 'RequiresWeaponType'
      WHERE a.type NOT IN (?) AND a.name NOT LIKE 'tuto/%' GROUP BY a.name ORDER BY a.name",
    [NOT_ON_A_CHARACTER],
    [Doctrine\DBAL\ArrayParameterType::STRING]
);
$db->executeStatement('DELETE FROM players_actions WHERE player_id = ?', [$actor]);
$scene = new Scene($db, 'http://localhost:' . $argv[3], $actor, $target);
$report = [];
foreach ($actions as $name => $weapons) {
    if (!preg_match('~' . ($argv[4] ?? '') . '~', $name)) {
        continue;
    }
    $db->executeStatement("INSERT INTO players_actions (player_id, name, type) VALUES (?, ?, '')", [$actor, $name]);
    $weaponType = array_find(array_keys(WEAPONS), static fn (string $type): bool => str_contains($weapons, $type)) ?? 'melee';

    $result = ['crash' => null, 'played' => false, 'lines' => []];
    foreach ([1, 4, 0] as $distance) {
        $answer = $scene->play($name, $weaponType, $distance);
        noteAnswer($result, $answer);
        $result['played'] = (bool) preg_match('~Réussite|Echec~', $answer);
        if ($result['played']) {
            break;
        }
    }
    for ($i = 1; $result['played'] && $i < TIMES; $i++) {
        noteAnswer($result, $scene->play($name, $weaponType, $distance));
    }
    $report[$name] = $result;
}
file_put_contents($argv[2], json_encode($report, JSON_THROW_ON_ERROR));
echo count($report), ' actions tried, ', count(array_filter($report, static fn (array $r): bool => $r['played'])), " played\n";
