<?php

namespace App\Service\Map;

use App\Action\RuleMessage;

use App\Factory\EntityManagerFactory;
use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\PlayerService;
use Classes\Dice;
use Classes\Log;
use Classes\Player;
use Classes\View;
use Doctrine\DBAL\Connection;

/**
 * Falling from a height. Above the surface (z > 0), a cell with neither a
 * floor nor a material is empty: whoever goes there without flying falls
 * straight down to the first level with ground at that spot. It takes the
 * damage of the levels fallen (FallRulesService) less an Agility roll and
 * its Endurance, times what its effects make of it. Landing on a character
 * shares the blow: it takes its share (half by default), the faller the
 * rest; the faller then lands on the nearest free cell. The fall
 * hurts first: only a faller still alive meets the element of the cell it
 * lands on (lava, water…).
 */
final class FallService
{
    /** How the log tells a death of a fall: "X a succombé d'une chute." */
    public const DEATH_CAUSE = 'd\'une chute';

    private Connection $db;

    /** The Agility roll's dice; tests pass fixed ones */
    private ?Dice $dice;

    public function __construct(?Connection $db = null, ?Dice $dice = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->dice = $dice;
    }

    /** Whether going there makes one fall: an empty cell above the surface, with the module on */
    public function isEmpty(object $coords): bool
    {
        if (!Modules::on(Module::LevelFalls, null, (string) $coords->plan) || (int) $coords->z <= 0) {
            return false;
        }

        return !$this->hasFloor($coords) && !(new SolidGroundService($this->db))->isFull($coords);
    }

    /**
     * Where a fall from that empty cell ends: the first level below with
     * ground there, z 0 at the latest; null when what stops the fall is a
     * full cell (rock with no floor on top): nowhere to land.
     */
    public function landing(object $coords): ?object
    {
        for ($z = (int) $coords->z - 1; $z >= 0; $z--) {
            $cell = (object) ['x' => (int) $coords->x, 'y' => (int) $coords->y, 'z' => $z, 'plan' => (string) $coords->plan];
            if ((new SolidGroundService($this->db))->isFull($cell)) {
                return null;
            }
            if ($z === 0 || $this->hasFloor($cell)) {
                return $cell;
            }
        }

        return null;
    }

    /**
     * The empty cells around that one, where a step is a jump, and how many
     * levels down it lands: isEmpty() and landing() for the eight at once.
     *
     * @return list<array{int, int, int}> x, y, depth
     */
    public function landingsAround(object $here): array
    {
        [$plan, $x, $y, $z] = [(string) $here->plan, (int) $here->x, (int) $here->y, (int) $here->z];
        if ($z <= 0 || !Modules::on(Module::LevelFalls, null, $plan)) {
            return [];
        }
        $floors = array_flip($this->db->fetchFirstColumn(
            "SELECT DISTINCT CONCAT_WS(',', c.x, c.y, c.z) FROM coords c JOIN map_tiles t ON t.coords_id = c.id
             WHERE c.plan = ? AND c.z IN (" . implode(',', range(0, $z)) . ") AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?",
            [$plan, $x - 1, $x + 1, $y - 1, $y + 1]
        ));
        $materials = new MaterialService($this->db);
        $full = [];
        for ($level = 0; $level <= $z; $level++) {
            // From the surface up, a full cell is a painted one (SolidGroundService)
            foreach ($materials->paintedIn($plan, $level, ['xMin' => $x - 1, 'xMax' => $x + 1, 'yMin' => $y - 1, 'yMax' => $y + 1]) as $cell => $code) {
                $full[$cell . ',' . $level] = true;
            }
        }
        $landings = [];
        foreach ([[-1, -1], [0, -1], [1, -1], [-1, 0], [1, 0], [-1, 1], [0, 1], [1, 1]] as [$dx, $dy]) {
            $cell = ($x + $dx) . ',' . ($y + $dy);
            if (isset($floors["$cell,$z"]) || isset($full["$cell,$z"])) {
                continue;
            }
            $level = $z - 1;
            while ($level > 0 && !isset($floors["$cell,$level"]) && !isset($full["$cell,$level"])) {
                $level--;
            }
            // Stopped by a full cell: nowhere to land
            if (!isset($full["$cell,$level"])) {
                $landings[] = [$x + $dx, $y + $dy, $z - $level];
            }
        }

        return $landings;
    }

    /**
     * The character stands on an empty cell: it falls. Its log and the one
     * landed on keep what happened; it may die of it.
     *
     * @param bool $settleDeath false when the caller settles the faller's death itself (go.php)
     * @return list<RuleMessage> what the faller reads
     */
    public function fall(Player $faller, bool $settleDeath = true): array
    {
        $faller->getCoords();
        $from = clone $faller->coords;
        $landing = $this->landing($from);
        if ($landing === null || $faller->effectService->grantsFlight($faller->getEffects())) {
            return [];
        }

        $faller->get_caracs();
        $levels = (int) $from->z - (int) $landing->z;
        $rules = new FallRulesService();
        // Agility softens the landing, Endurance takes the blow; only the total of the roll is told
        $agility = array_sum(($this->dice ?? new Dice(3))->roll((int) $faller->caracs->agi));
        $endurance = (int) $faller->caracs->e;
        $damage = (int) ceil(max(0, $rules->damage($levels) - $agility - $endurance)
            * $faller->effectService->fallDamageFactor($faller->getEffects()));

        // Landing on a character shares the blow: it takes its share, the faller that much less
        $landedOn = $this->characterOn($landing);
        $hurt = $landedOn === null ? 0 : (int) ceil($damage * $rules->get(FallRulesService::LANDED_ON) / 100);
        $damage -= $hurt;
        $arrival = clone $landing;
        if (!View::is_free($landing)) {
            // ponytail: the nearest free cell of an upper floor may be empty too; the faller then stands there
            $arrival = View::get_coords_from_id(View::get_free_coords_id_arround($arrival));
        }

        $told = [new RuleMessage(self::levelsText($levels) . ' : ' . $rules->damage($levels) . ' dégâts, moins ' . ($agility + $endurance)
            . ' (jet d\'Agilité ' . $agility . ', Endurance ' . $endurance . ')'
            . ($hurt > 0 ? ', dont ' . $hurt . ' pour celui qui amortit votre chute' : '')
            . ($damage > 0 ? ' : vous perdez ' . $damage . ' PV.' : ' : vous vous relevez sans une égratignure.'))];
        Log::put($faller, $faller, $faller->data->name . ' tombe ' . self::levelsText($levels, false) . ' et perd ' . $damage . ' PV.', 'fall');
        if ($damage > 0) {
            $faller->putBonus(['pv' => -$damage]);
            $faller->get_caracs();
        }
        // The fall hurts first; a faller killed by it does not meet the element down there,
        // but lies down there all the same: its death drops what it carried where it landed
        if ($faller->getRemaining('pv') > 0) {
            $faller->go($arrival, BiomeEvents::Cross, $faller->data->name . ' a chuté jusqu\'en ' . $arrival->x . ',' . $arrival->y . ',' . $arrival->z);
        } else {
            (new CharacterMoveService())->move((int) $faller->id, (int) View::get_coords_id($arrival), BiomeEvents::None);
            $faller->refresh_data();
            $faller->getCoords(true);
        }

        if ($landedOn !== null) {
            $victim = PlayerFactory::legacy($landedOn);
            $victim->get_data();
            $told[] = new RuleMessage('Vous tombez sur ' . $victim->data->name . ($hurt > 0 ? ', qui perd ' . $hurt . ' PV.' : '.'));
            Log::put($faller, $victim, $faller->data->name . ' tombe sur ' . $victim->data->name . ', qui perd ' . $hurt . ' PV.', 'fall');
            if ($hurt > 0) {
                $victim->putBonus(['pv' => -$hurt]);
                $victim->get_caracs();
                PlayerService::processSelfDeath($victim, 'écrasé par ' . $faller->data->name);
            }
        }

        $faller->get_caracs();
        if ($settleDeath) {
            PlayerService::processSelfDeath($faller, self::DEATH_CAUSE);
        }

        return $told;
    }

    /** "Vous tombez de 2 niveaux", or "de 2 niveaux" for a log line */
    private static function levelsText(int $levels, bool $you = true): string
    {
        $height = 'de ' . $levels . ' niveau' . ($levels > 1 ? 'x' : '');

        return $you ? 'Vous tombez ' . $height : $height;
    }

    /** The character standing on that cell, if any (a structure is not one) */
    private function characterOn(object $cell): ?int
    {
        $id = $this->db->fetchOne(
            "SELECT p.id FROM players p JOIN coords c ON c.id = p.coords_id
             WHERE c.plan = ? AND c.x = ? AND c.y = ? AND c.z = ? AND (p.player_type IN ('real', 'npc', 'tutorial') OR p.player_type IS NULL)
             LIMIT 1",
            [$cell->plan, $cell->x, $cell->y, $cell->z]
        );

        return $id === false ? null : (int) $id;
    }

    private function hasFloor(object $cell): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM coords c JOIN map_tiles t ON t.coords_id = c.id WHERE c.plan = ? AND c.x = ? AND c.y = ? AND c.z = ?',
            [$cell->plan, $cell->x, $cell->y, $cell->z]
        ) !== false;
    }
}
