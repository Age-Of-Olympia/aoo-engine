<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/** What the map editor accepts as a trigger's setting: one the game cannot read would sit on the map unnoticed. */
final class TriggerParams
{
    /** A coordinate, or `-` to keep the player's */
    private const COORDINATE = '/^(-|-?\d+)$/';
    /** A term TriggerRequirements reads */
    private const CONDITION = '/^(item:[^:,]+(:\d+)?|spell:[^:,]+|rank:\d+)$/';

    /** What map_triggers.params holds */
    private const MAX_LENGTH = 255;

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @throws \InvalidArgumentException saying what is expected */
    public function check(string $trigger, string $params): void
    {
        if (mb_strlen($params) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('Paramètre trop long : ' . self::MAX_LENGTH . ' caractères au plus.');
        }
        match ($trigger) {
            'tp' => $this->checkTeleport($params),
            'need' => $this->checkConditions($params),
            'grow' => $this->checkPlant($params),
            'elevate' => is_numeric(strtok($params, ',')) || throw new \InvalidArgumentException('elevate : commencez par le niveau z d\'arrivée, par exemple « 1,3,2 ».'),
            default => null,
        };
    }

    private function checkTeleport(string $params): void
    {
        [$x, $y, $z, $plan, $condition] = array_map('trim', explode(',', $params, 5)) + ['', '', '', '', ''];
        foreach ([$x, $y, $z] as $coordinate) {
            if (!preg_match(self::COORDINATE, $coordinate)) {
                throw new \InvalidArgumentException('tp : indiquez l\'arrivée sous la forme x,y,z,plan, par exemple « 4,-2,0,olympia ».');
            }
        }
        if ($plan !== '-' && !plans()->exists($plan)) {
            throw new \InvalidArgumentException('tp : le plan « ' . $plan . ' » n\'existe pas.');
        }
        if ($condition !== '') {
            $this->checkConditions($condition);
        }
    }

    private function checkConditions(string $params): void
    {
        foreach (array_map('trim', explode(',', $params)) as $condition) {
            if (!preg_match(self::CONDITION, $condition)) {
                throw new \InvalidArgumentException('Condition illisible : « ' . $condition . ' ». Écrivez item:nom:nombre, spell:nom ou rank:nombre.');
            }
        }
    }

    private function checkPlant(string $params): void
    {
        if ($params === '') {
            throw new \InvalidArgumentException('grow : indiquez le nom de la plante, par exemple « adonis ».');
        }
        if ($this->db->fetchOne("SELECT 1 FROM races WHERE type_kind = 'plant' AND name = ?", [$params]) === false) {
            throw new \InvalidArgumentException('grow : « ' . $params . ' » n\'est pas une plante.');
        }
    }
}
