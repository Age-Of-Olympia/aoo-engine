<?php

namespace App\Service;

use App\Service\Map\BoardChanges;
use Classes\Db;
use Classes\Element;
use RuntimeException;

/**
 * Éléments posés sur les cases (map_elements) — LE lien case ↔ effet :
 * marcher sur une case applique l'effet du même nom (Player::go →
 * add_effect ; l'élément et l'effet partagent leur nom, même convention
 * que le Saignement des races). Socle du panneau admin
 * « Cartes → Éléments » : inventaire par plan, pose (durée ou
 * permanent — endTime = 0, que le cron horaire delete_elements ne purge
 * jamais) et retrait. La pose passe par Element::put, qui tient les
 * règles de la case : un seul élément, et un sol dessous.
 */
class MapElementService
{
    /**
     * Placeable elements: every image in img/elements. The effect of the
     * same name, when one exists, is applied on step; otherwise the
     * element is decor.
     *
     * @return list<string>
     */
    public function placeableNames(): array
    {
        $names = [];
        $pattern = '/img/elements/*.{' . implode(',', TileCatalogService::IMAGE_EXTENSIONS) . '}';
        foreach (glob($this->root() . $pattern, GLOB_BRACE) ?: [] as $file) {
            $names[] = pathinfo($file, PATHINFO_FILENAME);
        }
        sort($names);

        return array_values(array_unique($names));
    }

    /**
     * Stacking levels of elements on the board, bottom to top: sheets cover
     * the ground (water, lava, mud), traces mark it (blood, footprints),
     * volumes and effects stand on it (fire, brambles). A type left unset
     * is a volume: better seen by mistake than hidden under a sheet.
     */
    public const DEPTH_SHEET = 1;
    public const DEPTH_TRACE = 2;
    public const DEPTH_VOLUME = 3;
    public const DEPTH_LABELS = [
        self::DEPTH_SHEET  => 'Nappe',
        self::DEPTH_TRACE  => 'Trace au sol',
        self::DEPTH_VOLUME => 'Volume ou effet',
    ];

    /** What an element does to what stands on it unless its type says otherwise */
    public const SINKS_FULLY = 100;

    /** @var array<string, array{effect: ?string, fluid: bool, opacity: ?int, depth: int, label: string, duration: int, value: int, degressive: bool, lifetime: int, chance: int, glows: bool, sinks: int}>|null element_types, read once per request */
    private static ?array $types = null;

    /** Placeable elements that do apply an effect on step. @return list<string> */
    public function namesWithEffect(): array
    {
        return array_values(array_filter($this->placeableNames(), fn(string $name) => $this->effectOf($name) !== null));
    }

    /**
     * The effect stepping on this element applies: the one its type names
     * (element_types), else the effect of the same name. Null = decor.
     */
    public function effectOf(string $element): ?string
    {
        $types = self::types();
        $effect = isset($types[$element]) ? $types[$element]['effect'] : $element;

        return $effect !== null && (new EffectService())->exists($effect) ? $effect : null;
    }

    /** Turns the effect lasts once stepped on; a type without a row: one. */
    public function effectDurationOf(string $element): int
    {
        return self::types()[$element]['duration'] ?? 1;
    }

    /** Intensity the effect lands with; a type without a row: one. */
    public function effectValueOf(string $element): int
    {
        return self::types()[$element]['value'] ?? 1;
    }

    /** Whether the effect loses one intensity point per turn. */
    public function effectDegressiveOf(string $element): bool
    {
        return self::types()[$element]['degressive'] ?? false;
    }

    /** Duration in turns (0 = until next turn, -1 = endless) and intensity (≥ 1). */
    public function setEffectStrength(string $element, int $duration, int $value, bool $degressive = false): void
    {
        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name, effect_duration, effect_value, effect_degressive)
             SELECT ?, (SELECT name FROM effects WHERE name = ?), ?, ?, ?
             ON DUPLICATE KEY UPDATE effect_duration = VALUES(effect_duration), effect_value = VALUES(effect_value), effect_degressive = VALUES(effect_degressive)',
            [$element, $element, max(-1, $duration), max(1, $value), (int) $degressive]
        );
        self::clearCache();
    }

    /** Turns the element stays on the floor once a wound spills it (-1 = never fades); a type without a row: two. */
    public function lifetimeTurnsOf(string $element): int
    {
        return self::types()[$element]['lifetime'] ?? 2;
    }

    /** Percent chance that a wound really spills the element; a type without a row: always. */
    public function spillChanceOf(string $element): int
    {
        return self::types()[$element]['chance'] ?? 100;
    }

    /** Whether this wound spills the element, rolled against its chance. */
    public function rollsSpill(string $element): bool
    {
        return mt_rand(1, 100) <= $this->spillChanceOf($element);
    }

    public function setSpill(string $element, int $lifetimeTurns, int $chance): void
    {
        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name, lifetime_turns, spill_chance)
             SELECT ?, (SELECT name FROM effects WHERE name = ?), ?, ?
             ON DUPLICATE KEY UPDATE lifetime_turns = VALUES(lifetime_turns), spill_chance = VALUES(spill_chance)',
            [$element, $element, max(-1, $lifetimeTurns), max(0, min(100, $chance))]
        );
        self::clearCache();
    }

    /** Whether the element blends with its neighbours (edge fades, elbows); a type without a row does. */
    public function isFluid(string $element): bool
    {
        return self::types()[$element]['fluid'] ?? true;
    }

    /** Whether the element glows: seen from a level above, it keeps its colours under the mist (lava, fire). */
    public function glows(string $element): bool
    {
        return self::types()[$element]['glows'] ?? false;
    }

    public function setGlows(string $element, bool $glows): void
    {
        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name, glows)
             SELECT ?, (SELECT name FROM effects WHERE name = ?), ?
             ON DUPLICATE KEY UPDATE glows = VALUES(glows)',
            [$element, $element, (int) $glows]
        );
        self::clearCache();
        BoardChanges::world();
    }

    /** Opacity on the board, in percent; null = the image's default (half for a webp texture). */
    public function opacityOf(string $element): ?int
    {
        return self::types()[$element]['opacity'] ?? null;
    }

    public function setOpacity(string $element, ?int $opacity): void
    {
        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name, opacity)
             SELECT ?, (SELECT name FROM effects WHERE name = ?), ?
             ON DUPLICATE KEY UPDATE opacity = VALUES(opacity)',
            [$element, $element, $opacity === null ? null : max(0, min(100, $opacity))]
        );
        self::clearCache();
        BoardChanges::world();
    }

    /** How far what stands on the element sinks into it, in percent: at 100 its bottom is gone, at 0 it stays whole. */
    public function sinksOf(string $element): int
    {
        return self::types()[$element]['sinks'] ?? self::SINKS_FULLY;
    }

    public function setSinks(string $element, int $percent): void
    {
        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name, sinks)
             SELECT ?, (SELECT name FROM effects WHERE name = ?), ?
             ON DUPLICATE KEY UPDATE sinks = VALUES(sinks)',
            [$element, $element, max(0, min(self::SINKS_FULLY, $percent))]
        );
        self::clearCache();
        BoardChanges::world();
    }

    /** Stacking level of the element on the board (DEPTH_*); a type without a row is a volume. */
    public function depthOf(string $element): int
    {
        return self::types()[$element]['depth'] ?? self::DEPTH_VOLUME;
    }

    public function setDepth(string $element, int $depth): void
    {
        if (!isset(self::DEPTH_LABELS[$depth])) {
            throw new RuntimeException("Niveau d'élément inconnu : {$depth}.");
        }
        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name, depth)
             SELECT ?, (SELECT name FROM effects WHERE name = ?), ?
             ON DUPLICATE KEY UPDATE depth = VALUES(depth)',
            [$element, $element, $depth]
        );
        self::clearCache();
        BoardChanges::world();
    }

    /**
     * SQL expression giving the stacking level of an element from its name
     * column, for the board query to sort elements by level. Built from the
     * catalogue, not joined: the two name columns do not share a collation.
     */
    public function depthSql(string $nameColumn): string
    {
        $cases = '';
        foreach (self::types() as $name => $type) {
            if ($type['depth'] !== self::DEPTH_VOLUME && preg_match('/^[\w-]+$/', $name)) {
                $cases .= " WHEN '" . $name . "' THEN " . $type['depth'];
            }
        }

        return $cases === '' ? (string) self::DEPTH_VOLUME : 'CASE ' . $nameColumn . $cases . ' ELSE ' . self::DEPTH_VOLUME . ' END';
    }

    /** Name shown to players: the type's label, else its code as a word. */
    public function labelOf(string $element): string
    {
        $label = self::types()[$element]['label'] ?? '';

        return $label !== '' ? $label : ucfirst(str_replace('_', ' ', $element));
    }

    public function setLabel(string $element, string $label): void
    {
        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name, label)
             SELECT ?, (SELECT name FROM effects WHERE name = ?), ?
             ON DUPLICATE KEY UPDATE label = VALUES(label)',
            [$element, $element, $label]
        );
        self::clearCache();
    }

    /** @return array<string, array{effect: ?string, fluid: bool, opacity: ?int, depth: int, label: string, duration: int, value: int, degressive: bool, lifetime: int, chance: int, glows: bool, sinks: int}> */
    private static function types(): array
    {
        if (self::$types === null) {
            self::$types = [];
            /* Every column there is: a code deploy can precede the migration
             * that adds one, each then has its default below. Without depth, a
             * fluid type is a sheet and the others volumes: fire already
             * stands over lava. */
            $res = (new Db())->exe('SELECT * FROM element_types');
            while ($row = $res->fetch_object()) {
                $fluid = (bool) $row->fluid;
                self::$types[(string) $row->name] = ['effect' => $row->effect_name, 'fluid' => $fluid,
                    'opacity' => $row->opacity === null ? null : (int) $row->opacity,
                    'depth' => isset($row->depth) ? (int) $row->depth : ($fluid ? self::DEPTH_SHEET : self::DEPTH_VOLUME),
                    'label' => (string) $row->label, 'duration' => (int) $row->effect_duration,
                    'value' => (int) $row->effect_value, 'degressive' => (bool) ($row->effect_degressive ?? false),
                    'lifetime' => isset($row->lifetime_turns) ? (int) $row->lifetime_turns : 2,
                    'chance' => isset($row->spill_chance) ? (int) $row->spill_chance : 100,
                    'glows' => (bool) ($row->glows ?? false),
                    'sinks' => (int) ($row->sinks ?? self::SINKS_FULLY)];
            }
        }

        return self::$types;
    }

    public static function clearCache(): void
    {
        self::$types = null;
    }

    /** Names the effect an element type applies; null makes it decor. */
    public function setEffect(string $element, ?string $effect): void
    {
        if ($effect !== null && !(new EffectService())->exists($effect)) {
            throw new RuntimeException("Effet « {$effect} » inconnu.");
        }

        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name) VALUE (?, ?)
             ON DUPLICATE KEY UPDATE effect_name = VALUES(effect_name)',
            [$element, $effect]
        );
        self::clearCache();
    }

    public function setFluid(string $element, bool $fluid): void
    {
        /* A new row keeps the implicit effect (the one of the same name),
         * as effectOf() gives it to a type without a row. */
        (new Db())->exe(
            'INSERT INTO element_types (name, effect_name, fluid)
             SELECT ?, (SELECT name FROM effects WHERE name = ?), ?
             ON DUPLICATE KEY UPDATE fluid = VALUES(fluid)',
            [$element, $element, (int) $fluid]
        );
        self::clearCache();
        BoardChanges::world();
    }

    /** Construction over an element follows its effect; decor blocks. */
    public function isBuildableOver(string $element): bool
    {
        $effect = $this->effectOf($element);

        return $effect !== null && (new EffectService())->isBuildableOver($effect);
    }

    /** Chemin web de l'image d'un élément, ou '' si absente. */
    public function imagePath(string $name): string
    {
        foreach (TileCatalogService::IMAGE_EXTENSIONS as $extension) {
            if (is_file($this->root() . '/img/elements/' . $name . '.' . $extension)) {
                return 'img/elements/' . $name . '.' . $extension;
            }
        }

        return '';
    }

    /**
     * Inventaire d'un plan — les traces de pas (bruit du moteur, une par
     * déplacement) sont exclues sauf demande explicite.
     *
     * @return list<array{id: int, name: string, x: int, y: int, z: int, endTime: int, rotation: int}>
     */
    public function listByPlan(string $plan): array
    {
        $sql = 'SELECT me.id, me.name, me.endTime, me.rotation, c.x, c.y, c.z
                FROM map_elements me
                JOIN coords c ON c.id = me.coords_id
                WHERE c.plan = ?
                ORDER BY me.name, c.x, c.y, c.z';

        $rows = [];
        $res = (new Db())->exe($sql, [$plan]);
        while ($row = $res->fetch_object()) {
            $rows[] = [
                'id' => (int) $row->id, 'name' => (string) $row->name,
                'x' => (int) $row->x, 'y' => (int) $row->y, 'z' => (int) $row->z,
                'endTime' => (int) $row->endTime, 'rotation' => (int) $row->rotation,
            ];
        }

        return $rows;
    }

    /**
     * Pose un élément sur une case (upsert : reposer prolonge).
     *
     * $durationTurns s'écrit en TOURS, comme les durées d'effet, et se
     * vit en temps réel : un élément n'appartient à aucun joueur, donc
     * aucun tour ne le décrémente — c'est le cron horaire qui l'efface.
     * La conversion passe par le tour de référence (18 h). null =
     * permanent (endTime 0, jamais purgé).
     */
    public function place(string $name, int $x, int $y, int $z, string $plan, ?int $durationTurns, int $rotation = 0): void
    {
        if (!in_array($rotation, TiledMapService::ROTATIONS, true)) {
            throw new RuntimeException('Rotation invalide : 0, 90, 180 ou 270.');
        }
        if (!in_array($name, $this->placeableNames(), true)) {
            throw new RuntimeException(
                "Élément « {$name} » inconnu — il faut une image dans img/elements."
            );
        }

        $db = new Db();
        $coordsId = $db->exe(
            'SELECT id FROM coords WHERE x = ? AND y = ? AND z = ? AND plan = ?',
            [$x, $y, $z, $plan]
        )->fetch_object()->id ?? null;
        if ($coordsId === null) {
            throw new RuntimeException(
                "Case ({$x},{$y},{$z}) inexistante sur le plan « {$plan} » (aucune entrée coords)."
            );
        }

        if (!Element::put($name, (int) $coordsId, $durationTurns ?? Element::DURATION_INFINITE, $rotation)) {
            throw new RuntimeException(
                "Case ({$x},{$y},{$z}) : pas de sol, ou un autre élément l'occupe déjà — une case n'en porte qu'un."
            );
        }
    }

    /**
     * Lays a mark (map_marks): a footstep, the flag. No effect, so several
     * share a cell and one sits on water. Never purges the cached boards —
     * the step that leaves a footstep already purges its two cells.
     */
    public function putMark(string $name, int $coordsId, int $turns, ?int $playerId = null): void
    {
        // REPLACE, not an update: a mark laid again gets a new id, so the newest have the highest ids
        (new Db())->exe(
            'REPLACE INTO map_marks (`name`, `coords_id`, `endTime`, `player_id`) VALUE (?, ?, ?, ?)',
            [$name, $coordsId, time() + ($turns * TurnScheduleService::referenceTurnSeconds()), $playerId]
        );
    }

    /**
     * Erase the walker's footsteps on the plan, all but the $kept newest: on
     * a plan with free moves, a walker would otherwise cover it in them.
     */
    public function keepLastFootsteps(int $playerId, string $plan, int $kept): void
    {
        $db = new Db();
        $old = $db->exe(
            'SELECT m.id, m.coords_id FROM map_marks m JOIN coords c ON c.id = m.coords_id
             WHERE m.player_id = ? AND c.plan = ? ORDER BY m.id DESC LIMIT 1000000 OFFSET ' . max(0, $kept),
            [$playerId, $plan]
        )->fetch_all(MYSQLI_ASSOC);
        if ($old === []) {
            return;
        }
        $ids = array_map('intval', array_column($old, 'id'));
        $db->exe('DELETE FROM map_marks WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        BoardChanges::cellId(...array_map('intval', array_column($old, 'coords_id')));
    }

    public function remove(int $id): void
    {
        $this->removeMany([$id]);
    }

    /** @param list<int> $ids */
    public function removeMany(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return 0;
        }

        $db = new Db();
        $in = 'WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $cells = array_column($db->exe('SELECT DISTINCT coords_id FROM map_elements ' . $in, $ids)->fetch_all(MYSQLI_ASSOC), 'coords_id');
        $removed = (int) $db->exe('DELETE FROM map_elements ' . $in, $ids, false, true);
        BoardChanges::cellId(...array_map('intval', $cells));

        return $removed;
    }

    /**
     * Purge des éléments et des marques expirés — le travail du cron
     * horaire delete_elements, déclenchable à la main depuis le panneau
     * (tous plans confondus, comme le cron). endTime 0 (permanent) survit.
     */
    public function purgeExpired(): int
    {
        $db = new Db();
        $purged = 0;
        $cells = [];
        $now = time();
        foreach (['map_elements', 'map_marks'] as $table) {
            $expired = 'FROM ' . $table . ' WHERE endTime != 0 AND endTime <= ?';
            $cells = array_merge($cells, array_column($db->exe('SELECT DISTINCT coords_id ' . $expired, [$now])->fetch_all(MYSQLI_ASSOC), 'coords_id'));
            $purged += (int) $db->exe('DELETE ' . $expired, [$now], false, true);
        }
        BoardChanges::cellId(...array_map('intval', array_unique($cells)));

        return $purged;
    }

    /**
     * Delete an element type: its images in img/elements and its settings.
     * Refused while it is placed somewhere: the board would draw nothing there.
     *
     * @return int the images deleted
     * @throws RuntimeException when the name is not an element name, or the element is still placed
     */
    public function deleteType(string $element): int
    {
        if (preg_match('/^[a-z0-9_]+$/i', $element) !== 1) {
            throw new RuntimeException("Nom d'élément invalide : « {$element} ».");
        }
        $placed = (int) ((new Db())->exe('SELECT COUNT(*) AS n FROM map_elements WHERE name = ?', $element)->fetch_object()->n ?? 0);
        if ($placed > 0) {
            throw new RuntimeException("« {$element} » est encore posé sur {$placed} case(s) : retirez-les d'abord (Éléments posés).");
        }

        $deleted = 0;
        foreach (TileCatalogService::IMAGE_EXTENSIONS as $extension) {
            $file = $this->root() . '/img/elements/' . $element . '.' . $extension;
            if (is_file($file) && unlink($file)) {
                $deleted++;
            }
        }
        (new Db())->exe('DELETE FROM element_types WHERE name = ?', $element);
        self::clearCache();
        BoardChanges::world();

        return $deleted;
    }

    private function root(): string
    {
        return ($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__, 2);
    }
}
