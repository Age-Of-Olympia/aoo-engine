<?php
/**
 * The spells, techniques and passives one has, for the new board (module
 * BoardV2), as the game's panel shows them (load_upgrades.php?spells,
 * OwnedSpells): the cell markup as HtmlTree, and the skill trees by name
 * only, each loaded when unfolded (load_upgrades.php?tree=). A POST
 * {kind: spell|passive, name} forgets one (SkillForgetting).
 */

use App\Board\BoardRequest;
use App\Board\RequestRefused;
use App\Factory\PlayerFactory;
use App\Service\WarSchool\SkillForgetting;
use App\ReadModel\HtmlTree;
use App\ReadModel\OwnedSpells;
use App\View\WarSchool\SkillTreeView;

// Reading writes nothing in the session
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    define('SESSION_READ_ONLY', true);
}
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $player = $request->player;
    $player->get_data();
    $player->get_row();
    $player->get_caracs();
    if ($request->posted) {
        $kind = $request->text('kind');
        if (!in_array($kind, [SkillForgetting::SPELL, SkillForgetting::PASSIVE], true)) {
            throw RequestRefused::invalid();
        }

        return ['forgotten' => SkillForgetting::forget($player, $kind, $request->text('name'))];
    }

    $data = OwnedSpells::data($player);
    // The cells written as markup, as trees: the client builds their nodes without parsing HTML
    $trees = static fn (array $row, array $keys): array => array_merge($row, array_map(static fn (string $key): array => HtmlTree::of((string) $row[$key]), array_combine($keys, $keys)));
    return [
        'learned' => $data['learned'],
        'max' => $data['max'],
        'spells' => array_map(static fn (array $row): array => $trees($row, ['icon', 'cost', 'effect']), $data['spells']),
        'passives' => array_map(static fn (array $row): array => $trees($row, ['text', 'category']), $data['passives']),
        'trees' => array_map(
            static fn (string $key, $tab): array => ['key' => $key, 'title' => $tab->title, 'icon' => $tab->icon],
            array_keys(SkillTreeView::tabs()),
            SkillTreeView::tabs()
        ),
        'stylesheet' => SkillTreeView::STYLESHEET . '?v=' . (@filemtime(SkillTreeView::STYLESHEET) ?: 0),
    ];
}, PlayerFactory::legacy($_SESSION['playerId']));
