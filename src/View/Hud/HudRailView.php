<?php

namespace App\View\Hud;

use Classes\Player;

/**
 * The HUD's left rail, in the order js/hud.js gives MenuView's links on the
 * game's page: the character (characteristics, spells, inventory, crafting,
 * bank), the world (map, missives), the faction. Each icon-only button
 * carries its name, shown in the phone drawer, hidden on the desktop rail.
 */
final class HudRailView
{
    public static function render(Player $player): string
    {
        $links = [
            ['#', 'show-caracs', 'Caractéristiques', 'ra-player'],
            ['upgrades.php?spells', 'show-spells', 'Sorts &amp; Techniques', 'ra-fairy-wand'],
            ['inventory.php', 'show-inventory', 'Inventaire', 'ra-ammo-bag'],
            ['inventory.php?craft', 'show-craft', 'Artisanat', 'ra-forging'],
            ['inventory.php?bank', 'show-bank', 'Banque', 'ra-gold-bar'],
            null,
            ['map.php', '', 'Carte', 'ra-scroll-unfurled'],
            ['forum.php?forum=Missives', '', 'Missives', 'ra-quill-ink'],
        ];
        $faction = (string) ($player->data->faction ?? '');
        if ($faction !== '') {
            $links[] = null;
            $links[] = ['faction.php?faction=' . htmlspecialchars(rawurlencode($faction), ENT_QUOTES), 'show-faction', 'Faction', 'ra-castle-flag'];
        }

        $html = '';
        foreach ($links as $link) {
            if ($link === null) {
                $html .= '<span class="hud-rail-sep"></span>';
                continue;
            }
            [$href, $id, $label, $icon] = $link;
            // The missives button keeps its id: the unread count lands on it
            $button = $label === 'Missives' ? '<button id="missive-btn">' : '<button>';
            $html .= '<a href="' . $href . '"' . ($id === '' ? '' : ' id="' . $id . '"') . ' title="' . $label . '">'
                . $button . '<span class="ra ' . $icon . '"></span> ' . $label . '</button></a>';
        }

        return '<nav id="hud-rail"><div id="menu">' . $html . '</div>'
            . '<div class="hud-rail-anim"><div class="hud-layers-title">Animations</div>' . AnimationQualityView::render() . '</div></nav>';
    }
}
