<?php
/**
 * The spells, techniques and passives one has, for the new board (module
 * BoardV2), as the game's panel shows them (load_upgrades.php?spells,
 * SpellsView): the cell markup as HtmlTree, and the skill trees by name
 * only, each loaded when unfolded (load_upgrades.php?tree=). A POST
 * {kind: spell|passive, name} forgets one (SkillForgetting).
 */

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\WarSchool\SkillForgetting;
use App\View\HtmlTree;
use App\View\SpellsView;
use App\View\WarSchool\SkillTreeView;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$player = PlayerFactory::legacy($_SESSION['playerId']);
$player->get_data();
$player->get_row();
$player->get_caracs();
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // JSON only: a cross-site form cannot post it without a preflight
    $body = str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')
        ? json_decode((string) file_get_contents('php://input'), true) : null;
    if (!in_array($body['kind'] ?? null, [SkillForgetting::SPELL, SkillForgetting::PASSIVE], true) || !is_string($body['name'] ?? null)) {
        http_response_code(400);
        ExitError('Invalid request');
    }
    echo json_encode(['forgotten' => SkillForgetting::forget($player, $body['kind'], $body['name'])]);
    exit();
}

$data = SpellsView::data($player);
// The cells written as markup, as trees: the client builds their nodes without parsing HTML
$trees = static fn (array $row, array $keys): array => array_merge($row, array_map(static fn (string $key): array => HtmlTree::of((string) $row[$key]), array_combine($keys, $keys)));
echo json_encode([
    'learned' => $data['learned'],
    'max' => $data['max'],
    'spells' => array_map(static fn (array $row): array => $trees($row, ['icon', 'cost', 'effect']), $data['spells']),
    'passives' => array_map(static fn (array $row): array => $trees($row, ['text', 'category']), $data['passives']),
    'trees' => array_map(
        static fn (string $key, $tab): array => ['key' => $key, 'title' => $tab->title],
        array_keys(SkillTreeView::tabs()),
        SkillTreeView::tabs()
    ),
    'stylesheet' => SkillTreeView::STYLESHEET . '?v=' . (@filemtime(SkillTreeView::STYLESHEET) ?: 0),
], JSON_UNESCAPED_UNICODE);
