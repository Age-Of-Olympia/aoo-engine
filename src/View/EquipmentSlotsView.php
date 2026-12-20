<?php

namespace App\View;

use Classes\Item;
use Classes\Str;

/**
 * Bandeau d'équipement porté — thème papier.
 *
 * Rend les objets équipés d'un personnage en « alvéoles » : tuiles
 * parchemin fixes de 46px, creusées dans la feuille (ombre interne),
 * précédées du titre gravé « Équipement » (mêmes petites capitales
 * filetées que les sections de la vue de sélection). Utilisé par la
 * fiche de personnage en panneau (load_infos.php) et par la vue de
 * sélection du plateau sur écrans larges (observe.php + js/hud.js).
 *
 * Les <img> gardent la classe .infos-item et les data-* de la fiche
 * héritée : dans le panneau Personnage, js/infos.js continue d'ouvrir
 * l'aperçu de l'objet au clic ; dans le bandeau de sélection, sans
 * infos.js, elles sont inertes et le title suffit.
 */
final class EquipmentSlotsView
{
    /** Chaîne vide si le personnage ne porte rien. */
    /**
     * The items the entity wears, as the strip shows them: picture, what
     * they are (name, characteristics, slot, wear), their wear gauge, and
     * the viewer's mark on the exemplars they registered.
     *
     * Its sheet comes as data: the name, the description as a rich text
     * tree, the picture and the characteristics (Item::caracs).
     *
     * @return list<array{itemId: int, image: string, title: string, alt: string, wear: ?array{pct: int, level: string}, kept: bool, sheet: array{name: string, text: list<mixed>, img: string, caracs: list<array{text: string, tone: string, struck: bool}>}}>
     */
    public static function slots(int $targetId): array
    {
        return array_map(static fn (array $slot): array => [
            ...$slot,
            'sheet' => [
                'name' => $slot['sheet']['name'],
                'text' => Str::richTextTree($slot['sheet']['text']),
                'img' => $slot['sheet']['img'],
                'caracs' => $slot['sheet']['caracList'],
            ],
        ], self::read($targetId));
    }

    public static function render(int $targetId): string
    {
        $slots = self::read($targetId);
        if ($slots === []) {
            return '';
        }

        $html = '<div class="equip-strip"><div class="equip-strip-title">Équipement</div><div class="equip-slots">';
        foreach ($slots as $slot) {
            $sheet = $slot['sheet'];
            $wear = $slot['wear'] === null ? '' : '<span class="equip-wear equip-wear--' . $slot['wear']['level'] . '">'
                . '<span class="equip-wear-fill" style="width:' . $slot['wear']['pct'] . '%"></span></span>';
            $html .= '<span class="equip-slot' . (($slot['wear']['level'] ?? '') === 'broken' ? ' equip-slot--broken' : '') . '">'
                . '<img
                    class="infos-item"
                    data-id="' . $slot['itemId'] . '"
                    data-name="' . $sheet['name'] . '"
                    data-n="' . $sheet['n'] . '"
                    data-text="' . $sheet['text'] . '"
                    data-price="' . $sheet['price'] . '"
                    data-type="' . $sheet['type'] . '"
                    data-img="' . $sheet['img'] . '"
                    data-caracs="' . htmlspecialchars($sheet['caracs'], ENT_QUOTES) . '"
                    title="' . htmlspecialchars($slot['title'], ENT_QUOTES) . '"
                    alt="' . htmlspecialchars($slot['alt'], ENT_QUOTES) . '"
                    src="' . $slot['image'] . '" />'
                . $wear
                . ($slot['kept'] ? '<span class="equip-kept ra ra-ankh" aria-hidden="true"></span>' : '')
                . '</span>';
        }

        return Str::minify($html . '</div></div>');
    }

    /**
     * The slots with what the legacy item sheet reads off the picture
     * (js/infos.js: name, count, text, price, type, picture, characteristics).
     *
     * @return list<array{itemId: int, image: string, title: string, alt: string, wear: ?array{pct: int, level: string}, kept: bool, sheet: array{name: string, n: int|string, text: string, price: int|string, type: string, img: string, caracs: string, caracList: list<array{text: string, tone: string, struck: bool}>}}>
     */
    private static function read(int $targetId): array
    {
        $itemList = Item::get_equiped_list($targetId);
        if (empty($itemList)) {
            return [];
        }

        $strikeByItem = (new \App\Service\ItemEffectService())->mapForItems(array_column($itemList, 'id'));
        // The viewer's own registered exemplars: never another's, on someone else's sheet
        $keptMarks = !empty($_SESSION['playerId'])
            ? (new \App\Service\ItemKeepingService())->keptMarks(\App\Factory\PlayerFactory::activeId())
            : [];

        $slots = [];
        foreach ($itemList as $row) {
            $item = new Item($row->id, $row);
            $item->get_data();

            $itemName = Item::get_formatted_name(ucfirst($item->data->name), $row);
            $caracList = Item::caracs($item->data, $strikeByItem[(int) $row->id] ?? []);
            $caracs = implode(', ', Item::get_item_carac($item->data, $strikeByItem[(int) $row->id] ?? []));

            // Some items have no _mini picture: the full one always exists, the slot shrinks it
            $img = $item->data->mini;
            if (!is_file($img)) {
                $img = 'img/items/' . $item->row->name . '.webp';
            }

            // get_item_carac answers HTML (<font>, <del>…): a native title would show it as is
            $title = strip_tags($itemName);
            if ($caracs !== '') {
                $title .= ' : ' . strip_tags($caracs);
            }
            if (!empty($row->equiped)) {
                $title .= \App\Service\EquipmentSlotService::isTwoHanded($item) ? ' (main1 et main2)' : ' (' . $row->equiped . ')';
            }

            // Wear: a thin gauge under the picture as soon as the row is an exemplar
            $wear = null;
            if (isset($row->durability, $row->durability_max) && (int) $row->durability_max > 0) {
                $durability = (int) $row->durability;
                $pct = max(0, min(100, (int) round($durability / (int) $row->durability_max * 100)));
                $wear = ['pct' => $pct, 'level' => $durability <= 0 ? 'broken' : ($pct < 20 ? 'low' : ($pct < 50 ? 'mid' : 'ok'))];
                $title .= $durability <= 0 ? '. Brisé' : '. Durabilité ' . $durability . '/' . (int) $row->durability_max;
            }

            $keptLabel = isset($row->instance_id) ? ($keptMarks[(int) $row->instance_id] ?? '') : '';
            if ($keptLabel !== '') {
                $title .= '. ' . $keptLabel;
            }

            $slots[] = [
                'itemId' => (int) $row->id,
                'image' => (string) $img,
                'title' => $title,
                'alt' => strip_tags($itemName),
                'wear' => $wear,
                'kept' => $keptLabel !== '',
                'sheet' => [
                    'name' => $itemName,
                    'n' => $row->n,
                    'text' => (string) $item->data->text,
                    'price' => $item->data->price,
                    'type' => !empty($item->data->type) ? (string) $item->data->type : '',
                    'img' => 'img/items/' . $item->row->name . '.webp',
                    'caracs' => $caracs,
                    'caracList' => $caracList,
                ],
            ];
        }

        return $slots;
    }
}
