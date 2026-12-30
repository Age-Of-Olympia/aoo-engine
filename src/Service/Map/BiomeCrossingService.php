<?php

namespace App\Service\Map;

use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Discovery\PlaceBook;
use App\Enum\TextStyle;
use App\Factory\EntityManagerFactory;
use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\PlayerEffectService;
use App\View\RuleMessageView;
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
 * The patches of a transition are not entered nor left: the biomes under
 * them are, once, at their border.
 *
 * Effects do not add up: the topmost biome that sets one decides, "none"
 * included. When another biome starts deciding, its effect replaces the
 * former one, unless that one is left to run out.
 *
 * Called by {@see CharacterMoveService} only: every move goes through it.
 *
 * Each biome crossed writes one line in the character's log, its name
 * first and styled by the way. After the move, the banner shows only the
 * effects that changed, under the name of the top biome reached.
 *
 * @phpstan-type Biome array{key: string, name: string, enter_message: string, exit_message: string, enter_effect: ?string, turns: ?int, value: int, ends_on_exit: bool}
 */
final class BiomeCrossingService
{
    private Connection $db;

    /** @var array<int, Biome>|null read once, on the first level that names one */
    private ?array $levelTypes = null;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * @param ?int $left coords id of the cell left (null: the character appears)
     * @param ?int $reached coords id of the cell reached (null: off the board)
     * @return list<RuleMessage> what the character reads after the move
     */
    public function cross(int $characterId, ?int $left, ?int $reached): array
    {
        if ($left === $reached || !$this->crossingOn($characterId, $left, $reached)) {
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

        if ($reached !== null && $entered !== []) {
            (new PlaceBook($this->db))->enter($characterId, $reached, array_column($entered, 'name'));
        }

        // Out from the innermost biome, then in from the outermost
        $lines = [];
        foreach ($exited as $key => $biome) {
            $lines[] = self::line(new MessagePart($biome['name'], style: TextStyle::BiomeLeft), $biome['exit_message'], $effectSaid[$key] ?? []);
        }
        foreach (array_reverse($entered, true) as $key => $biome) {
            $lines[] = self::line(new MessagePart($biome['name'], style: TextStyle::BiomeEntered), $biome['enter_message'], $effectSaid[$key] ?? []);
        }
        $view = new RuleMessageView();
        foreach (array_filter($lines) as $line) {
            Log::put($character, $character, $view->render($line), 'biome');
        }

        // The banner tells only what changed for the character, under the name of
        // the top biome reached; a line from another biome names it. The biome's own
        // text stays in the log
        $names = array_column([...$before, ...$after], 'name', 'key');
        $top = array_key_first($after);
        $changes = [];
        foreach ($effectSaid as $key => $said) {
            $change = RuleMessage::join($said);
            if ($change->sentence !== '') {
                $changes[] = $key === $top ? $change : $change->under(new MessagePart($names[$key], style: TextStyle::Bold));
            }
        }

        return $changes;
    }

    /**
     * Once the module is off for a character, nothing sees it leave: end the
     * effects it wears until it leaves a biome it stands in. One with a
     * duration runs out by itself.
     */
    /** On for this character on the plan of the cell left or of the cell reached (a passage can change plan) */
    private function crossingOn(int $characterId, ?int $left, ?int $reached): bool
    {
        $ids = array_values(array_filter([$left, $reached], static fn (?int $id): bool => $id !== null));
        $plans = $ids === [] ? [] : $this->db->fetchFirstColumn(
            'SELECT DISTINCT plan FROM coords WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
        foreach ($plans === [] ? [null] : $plans as $plan) {
            if (Modules::on(Module::BiomesCrossing, $characterId, $plan === null ? null : (string) $plan)) {
                return true;
            }
        }

        return false;
    }

    public function endStrandedEffects(): void
    {
        $worn = $this->db->fetchAllAssociative(
            'SELECT pe.player_id, pe.name, p.coords_id, c.plan FROM players_effects pe JOIN players p ON p.id = pe.player_id
             JOIN coords c ON c.id = p.coords_id
             WHERE pe.endTime < 0'
        );
        $biomes = $this->biomesAt(array_values(array_unique(array_map('intval', array_column($worn, 'coords_id')))));
        $effects = new PlayerEffectService();
        foreach ($worn as $row) {
            foreach ($biomes[(int) $row['coords_id']] ?? [] as $biome) {
                if ($biome['enter_effect'] === $row['name'] && $biome['ends_on_exit']
                    && !Modules::on(Module::BiomesCrossing, (int) $row['player_id'], (string) $row['plan'])) {
                    $effects->removeEffectByPlayerId((int) $row['player_id'], (string) $row['name']);
                }
            }
        }
    }

    /**
     * End the effect of the biome that decided, put on the one of the biome
     * that now decides. A biome uncovered by the exit of the one above puts
     * its effect back only if its own exit would end it: one left to run
     * out started on entry and is still running.
     *
     * @param array<string, Biome> $before the biomes of the cell left, the top one first
     * @param array<string, Biome> $after the same for the cell reached
     * @return array<string, list<RuleMessage>> what each biome crossed adds to its line
     */
    private function changeEffect(Player $character, array $before, array $after): array
    {
        $old = self::effectSource($before);
        $new = self::effectSource($after);
        if (($old['key'] ?? null) === ($new['key'] ?? null)) {
            return [];
        }

        $effects = $character->effectService;
        $said = [];
        $ended = [];
        $oldEffect = (string) ($old['enter_effect'] ?? '');
        if ($old !== null && $oldEffect !== '' && $old['ends_on_exit'] && $character->have_effect($oldEffect)) {
            $character->end_effect($oldEffect);
            if (isset($after[$old['key']])) {
                // Still inside it: the biome entered above it tells the end
                $ended[] = $oldEffect;
            } else {
                $said[$old['key']][] = $effects->endNotice([$oldEffect]);
            }
        }
        if ($new === null) {
            return $said;
        }

        $isEntry = !isset($before[$new['key']]);
        // An uncovered biome says nothing itself: the line of the one that hid it does
        $speaker = $isEntry || $old === null ? $new['key'] : $old['key'];
        $effect = (string) $new['enter_effect'];
        // An effect removed from the catalog since would stop the move (add_effect exits on an unknown name)
        if ($effect !== '' && $effects->exists($effect) && ($isEntry || $new['ends_on_exit'])) {
            $duration = $new['turns'] ?? PlayerEffectService::DURATION_INFINITE;
            $ended = [...array_diff($ended, [$effect]), ...$character->add_effect($effect, $duration, $new['value'])];
            $untilExit = 'jusqu\'à la sortie du biome' . ($isEntry ? '' : ' ' . $new['name']);
            $until = $new['turns'] === null && $new['ends_on_exit'] ? $untilExit : '';
            $said[$speaker][] = $effects->landingNotice($effect, $duration, $new['value'], $ended, $until);
        } else {
            $said[$speaker][] = $effects->endNotice($ended);
        }

        return $said;
    }

    /**
     * The topmost biome that sets an effect, "none" included.
     *
     * @param array<string, Biome> $biomes the top one first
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
     * One line per biome crossed: its name, the admin's message, what
     * happens to the effects; null when it says nothing.
     *
     * @param list<RuleMessage> $effects
     */
    private static function line(MessagePart $biome, string $message, array $effects): ?RuleMessage
    {
        // The admin's text is a value: braces in it are no placeholder
        $said = RuleMessage::join([new RuleMessage($message === '' ? '' : '{texte}', ['texte' => $message]), ...$effects]);

        return $said->sentence === '' ? null : $said->under($biome);
    }

    /**
     * The biomes of each of these cells on its level, the top one first. A
     * drawn biome's own settings replace its type's where set; the type its
     * type names on that level (a cavern under a forest) comes just above it.
     *
     * @param list<int> $coordsIds
     * @return array<int, array<string, Biome>> coords id => biome or level key => biome
     */
    private function biomesAt(array $coordsIds): array
    {
        if ($coordsIds === []) {
            return [];
        }
        $biomes = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT c.id AS coords_id, b.id, b.name,
                    COALESCE(b.enter_message, t.enter_message, \'\') AS enter_message,
                    COALESCE(b.exit_message, t.exit_message, \'\') AS exit_message,
                    COALESCE(b.enter_effect, t.enter_effect) AS enter_effect,
                    IF(b.enter_effect IS NULL, t.enter_effect_turns, b.enter_effect_turns) AS turns,
                    IF(b.enter_effect IS NULL, t.enter_effect_value, COALESCE(b.enter_effect_value, 1)) AS value,
                    IF(b.enter_effect IS NULL, t.enter_effect_ends_on_exit, COALESCE(b.enter_effect_ends_on_exit, 1)) AS ends_on_exit,
                    l.level_type_id
             FROM coords c
             JOIN plans p ON p.slug = c.plan
             JOIN biome_cells bc ON bc.plan_id = p.id AND bc.x = c.x AND bc.y = c.y
             JOIN biomes b ON b.id = bc.biome_id AND b.is_transition = 0 AND ' . BiomeCellService::onLevelSql('b', 'c.z') . '
             JOIN biome_types t ON t.id = b.biome_type_id
             LEFT JOIN biome_levels l ON l.biome_type_id = t.id AND ' . BiomeCellService::onLevelSql('l', 'c.z') . '
             WHERE c.id IN (?)
             ORDER BY b.stack_order DESC, b.id DESC',
            [$coordsIds],
            [ArrayParameterType::INTEGER]
        ) as $row) {
            $coordsId = (int) $row['coords_id'];
            if ($row['level_type_id'] !== null) {
                $level = $this->levelTypes()[(int) $row['level_type_id']];
                $biomes[$coordsId][$level['key']] ??= $level;
            }
            $key = BiomeCellService::biomeKey((int) $row['id']);
            $biomes[$coordsId][$key] = self::biome($key, $row);
        }

        return $biomes;
    }

    /** @return array<int, Biome> the types named by a level, as the biomes a character meets there */
    private function levelTypes(): array
    {
        if ($this->levelTypes === null) {
            $this->levelTypes = [];
            foreach ($this->db->fetchAllAssociative(
                'SELECT t.id, t.label AS name, t.enter_message, t.exit_message, t.enter_effect, t.enter_effect_turns AS turns,
                        t.enter_effect_value AS value, t.enter_effect_ends_on_exit AS ends_on_exit
                 FROM biome_types t WHERE t.id IN (SELECT level_type_id FROM biome_levels)'
            ) as $row) {
                $this->levelTypes[(int) $row['id']] = self::biome(BiomeCellService::levelKey((int) $row['id']), $row);
            }
        }

        return $this->levelTypes;
    }

    /**
     * @param array<string, mixed> $row
     * @return Biome
     */
    private static function biome(string $key, array $row): array
    {
        return [
            'key' => $key,
            'name' => (string) $row['name'],
            'enter_message' => (string) $row['enter_message'],
            'exit_message' => (string) $row['exit_message'],
            'enter_effect' => $row['enter_effect'] === null ? null : (string) $row['enter_effect'],
            'turns' => $row['turns'] === null ? null : (int) $row['turns'],
            'value' => max(1, (int) $row['value']),
            'ends_on_exit' => (bool) $row['ends_on_exit'],
        ];
    }
}
