<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\PlayerEffectService;
use Classes\Log;
use Classes\Player;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Leaving and entering biomes, when a character changes cell. It stands in
 * every biome covering its cell: those gone from the new cell are left,
 * those new to it are entered, each saying its message. Diving into a lake
 * enters the lake without leaving the cave around it.
 *
 * Effects do not add up: the topmost biome that sets one decides, "none"
 * included. When another biome starts deciding, its effect replaces the
 * former one, unless that one is left to run out.
 *
 * Called by {@see CharacterMoveService} only: every move goes through it.
 *
 * Each biome crossed says one HTML line, its name first and coloured by
 * the way: the character reads it after the move, and its log keeps it.
 *
 * @phpstan-type Biome array{id: int, name: string, enter_message: string, exit_message: string, enter_effect: ?string, turns: ?int, value: int, ends_on_exit: bool}
 */
final class BiomeCrossingService
{
    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * @param ?int $left coords id of the cell left (null: the character appears)
     * @param ?int $reached coords id of the cell reached (null: off the board)
     * @return list<string> what the character reads after the move, as HTML lines
     */
    public function cross(int $characterId, ?int $left, ?int $reached): array
    {
        if (!Modules::on(Module::BiomesCrossing, $characterId) || $left === $reached) {
            return [];
        }
        $biomes = $this->biomesAt(array_values(array_filter([$left, $reached], static fn (?int $id): bool => $id !== null)));
        $before = $biomes[$left] ?? [];
        $after = $biomes[$reached] ?? [];
        $exited = array_diff_key($before, $after);
        $entered = array_diff_key($after, $before);
        if ($exited === [] && $entered === []) {
            return [];
        }

        $character = PlayerFactory::legacy($characterId);
        $character->get_data();
        $effectSaid = $this->changeEffect($character, $before, $after);

        // Out from the innermost biome, then in from the outermost
        $lines = [];
        foreach ($exited as $id => $biome) {
            $lines[] = self::line(false, $biome['name'], [self::text($biome['exit_message']), ...$effectSaid[$id] ?? []]);
        }
        foreach (array_reverse($entered, true) as $id => $biome) {
            $lines[] = self::line(true, $biome['name'], [self::text($biome['enter_message']), ...$effectSaid[$id] ?? []]);
        }
        $lines = array_values(array_filter($lines));
        foreach ($lines as $line) {
            Log::put($character, $character, $line, 'biome');
        }

        return $lines;
    }

    /**
     * Once the module is off for a character, nothing sees it leave: end the
     * effects it wears until it leaves a biome it stands in. One with a
     * duration runs out by itself.
     */
    public function endStrandedEffects(): void
    {
        $worn = $this->db->fetchAllAssociative(
            'SELECT DISTINCT pe.player_id, pe.name, COALESCE(b.enter_effect, t.enter_effect) AS biome_effect
             FROM players_effects pe
             JOIN players p ON p.id = pe.player_id
             JOIN coords c ON c.id = p.coords_id
             JOIN plans pl ON pl.slug = c.plan
             JOIN biome_cells bc ON bc.plan_id = pl.id AND bc.x = c.x AND bc.y = c.y
             JOIN biomes b ON b.id = bc.biome_id
             JOIN biome_types t ON t.id = b.biome_type_id
             WHERE pe.endTime < 0
               AND IF(b.enter_effect IS NULL, t.enter_effect_ends_on_exit, COALESCE(b.enter_effect_ends_on_exit, 1)) = 1'
        );
        $effects = new PlayerEffectService();
        foreach ($worn as $row) {
            // Names compared in PHP: the two tables differ in collation
            if ($row['name'] === $row['biome_effect'] && !Modules::on(Module::BiomesCrossing, (int) $row['player_id'])) {
                $effects->removeEffectByPlayerId((int) $row['player_id'], (string) $row['name']);
            }
        }
    }

    /**
     * End the effect of the biome that decided, put on the one of the biome
     * that now decides. A biome uncovered by the exit of the one above puts
     * its effect back only if its own exit would end it: one left to run
     * out started on entry and is still running.
     *
     * @param array<int, Biome> $before the biomes of the cell left, the top one first
     * @param array<int, Biome> $after the same for the cell reached
     * @return array<int, list<string>> what each biome crossed adds to its line, as HTML sentences
     */
    private function changeEffect(Player $character, array $before, array $after): array
    {
        $old = self::effectSource($before);
        $new = self::effectSource($after);
        if (($old['id'] ?? null) === ($new['id'] ?? null)) {
            return [];
        }

        $effects = $character->effectService;
        $said = [];
        $ended = [];
        $oldEffect = (string) ($old['enter_effect'] ?? '');
        if ($old !== null && $oldEffect !== '' && $old['ends_on_exit'] && $character->have_effect($oldEffect)) {
            $character->end_effect($oldEffect);
            if (isset($after[$old['id']])) {
                // Still inside it: the biome entered above it tells the end
                $ended[] = $oldEffect;
            } else {
                $said[$old['id']][] = $effects->endHtml([$oldEffect]);
            }
        }
        if ($new === null) {
            return $said;
        }

        $isEntry = !isset($before[$new['id']]);
        // An uncovered biome says nothing itself: the line of the one that hid it does
        $speaker = $isEntry || $old === null ? $new['id'] : $old['id'];
        $effect = (string) $new['enter_effect'];
        // An effect removed from the catalog since would stop the move (add_effect exits on an unknown name)
        if ($effect !== '' && $effects->exists($effect) && ($isEntry || $new['ends_on_exit'])) {
            $duration = $new['turns'] ?? PlayerEffectService::DURATION_INFINITE;
            $ended = [...array_diff($ended, [$effect]), ...$character->add_effect($effect, $duration, $new['value'])];
            $untilExit = 'jusqu\'à la sortie du biome' . ($isEntry ? '' : ' ' . $new['name']);
            $until = $new['turns'] === null && $new['ends_on_exit'] ? $untilExit : '';
            $said[$speaker][] = $effects->landingNotice($effect, $duration, $new['value'], $ended, $until);
        } else {
            $said[$speaker][] = $effects->endHtml($ended);
        }

        return $said;
    }

    /**
     * The topmost biome that sets an effect, "none" included.
     *
     * @param array<int, Biome> $biomes the top one first
     * @return Biome|null
     */
    private static function effectSource(array $biomes): ?array
    {
        foreach ($biomes as $biome) {
            if ($biome['enter_effect'] !== null) {
                return $biome;
            }
        }

        return null;
    }

    /**
     * One HTML line per biome crossed: its name first, with the way's icon
     * and colour (css/modal.css), then what it says; null when it says nothing.
     *
     * @param list<string> $said HTML sentences, escaped where they were written
     */
    private static function line(bool $entering, string $biome, array $said): ?string
    {
        $said = array_filter($said, static fn (string $text): bool => $text !== '');
        if ($said === []) {
            return null;
        }

        return '<strong class="' . ($entering ? 'biome-in" title="Entrée"><span class="ra ra-footprint"></span> ' : 'biome-out" title="Sortie"><span class="ra ra-trail"></span> ')
            . self::text($biome) . '</strong> : ' . implode(' ', $said);
    }

    /** Plain text made safe inside the HTML line */
    private static function text(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
    }

    /**
     * The biomes of each of these cells, the top one first, their own
     * settings replacing their type's where set.
     *
     * @param list<int> $coordsIds
     * @return array<int, array<int, Biome>> coords id => biome id => biome
     */
    private function biomesAt(array $coordsIds): array
    {
        $biomes = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT c.id AS coords_id, b.id, b.name,
                    COALESCE(b.enter_message, t.enter_message, \'\') AS enter_message,
                    COALESCE(b.exit_message, t.exit_message, \'\') AS exit_message,
                    COALESCE(b.enter_effect, t.enter_effect) AS enter_effect,
                    IF(b.enter_effect IS NULL, t.enter_effect_turns, b.enter_effect_turns) AS turns,
                    IF(b.enter_effect IS NULL, t.enter_effect_value, COALESCE(b.enter_effect_value, 1)) AS value,
                    IF(b.enter_effect IS NULL, t.enter_effect_ends_on_exit, COALESCE(b.enter_effect_ends_on_exit, 1)) AS ends_on_exit
             FROM coords c
             JOIN plans p ON p.slug = c.plan
             JOIN biome_cells bc ON bc.plan_id = p.id AND bc.x = c.x AND bc.y = c.y
             JOIN biomes b ON b.id = bc.biome_id
             JOIN biome_types t ON t.id = b.biome_type_id
             WHERE c.id IN (?)
             ORDER BY b.stack_order DESC, b.id DESC',
            [$coordsIds],
            [ArrayParameterType::INTEGER]
        ) as $row) {
            $biomes[(int) $row['coords_id']][(int) $row['id']] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'enter_message' => (string) $row['enter_message'],
                'exit_message' => (string) $row['exit_message'],
                'enter_effect' => $row['enter_effect'] === null ? null : (string) $row['enter_effect'],
                'turns' => $row['turns'] === null ? null : (int) $row['turns'],
                'value' => max(1, (int) $row['value']),
                'ends_on_exit' => (bool) $row['ends_on_exit'],
            ];
        }

        return $biomes;
    }
}
