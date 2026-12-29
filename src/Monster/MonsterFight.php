<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use App\Service\ActionExecutorService;
use App\Service\ActionService;
use Classes\Player;

/** A monster's attacks, through the same engine as the players', and what its target reads of them. */
final class MonsterFight
{
    private MonsterVoice $voice;

    public function __construct(
        private readonly MonsterRepository $monsters = new MonsterRepository(),
        private readonly MonsterRules $rules = new MonsterRules(),
    ) {
        $this->voice = new MonsterVoice($this->monsters);
    }

    /**
     * Strike while it has actions, the target is within its range and the limits
     * allow it. At contact it strikes once: it keeps the rest to answer what comes next.
     *
     * @param bool $atContact the player just came within its reach or hit it: no waiting time
     * @return string|null what the target reads, null when it did not attack
     */
    public function attack(Monster $monster, Player $self, int $time, bool $atContact = false): ?string
    {
        if ($this->isHeldByFire($monster)) {
            if (!$atContact && $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY) <= $this->rules->get(MonsterRules::PROWL)) {
                $this->voice->tellTarget($monster, 'rôde, tenu à distance par le feu.');
            }

            return null;
        }
        $action = (new ActionService())->getActionByName($monster->attackAction);
        [$tries, $hits, $damage] = [0, 0, 0];
        while ($action !== null && $self->getRemaining('a') > 0 && !($atContact && $tries > 0)) {
            $target = PlayerFactory::legacy((int) $monster->targetId);
            $coords = $target->getCoords();
            if ($coords === null || $coords->plan !== $monster->plan || (int) $coords->z !== $monster->z
                || $monster->distanceTo((int) $coords->x, (int) $coords->y) > $monster->attackRange || !$this->mayAttack($monster, $time, $atContact)) {
                break;
            }
            $actionsBefore = $self->getRemaining('a');
            $target->get_data();
            $target->get_caracs();
            $pvBefore = $target->getRemaining('pv');
            $self->getCoords();
            $executor = new ActionExecutorService($action, $self, $target);
            $results = $executor->executeAction();
            if ($results->isBlocked() || $self->getRemaining('a') >= $actionsBefore) {
                break;
            }
            $tries++;
            $lost = $pvBefore - $executor->getFinalTargetPv();
            $hits += (int) ($lost > 0);
            $damage += $lost;
            $this->monsters->recordAttack((int) $target->id, $monster->id, $time);
            if ($executor->getDeathReports() !== []) {
                $text = $this->tellAttacks($monster, $tries, $hits, $damage);
                $monster->calm(State::Returning);

                return $text;
            }
        }

        return $this->tellAttacks($monster, $tries, $hits, $damage);
    }

    /** What the target reads of one that did not strike: it is there, within reach. */
    public function lurk(Monster $monster): ?string
    {
        return $this->isReady($monster) ? $this->voice->lurks($monster) : null;
    }

    /** Hunting, with its target within reach */
    public function isReady(Monster $monster): bool
    {
        return $monster->state === State::Hunting
            && $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY) <= $monster->attackRange
            && !$this->isHeldByFire($monster);
    }

    private function isHeldByFire(Monster $monster): bool
    {
        return $monster->fearsFire && !$monster->provoked
            && (new MonsterFires())->isProtected((int) $monster->targetId, $monster->plan, $monster->z, (int) $monster->lastX, (int) $monster->lastY);
    }

    /** One line for the whole turn, in the victim's journal and for those who see them. */
    private function tellAttacks(Monster $monster, int $tries, int $hits, int $damage): ?string
    {
        if ($tries === 0) {
            return null;
        }

        return $this->voice->tellTarget($monster, $hits === 0
            ? 'vous attaque' . ($tries > 1 ? ' ' . $tries . ' fois' : '') . ' et vous manque.'
            : 'vous ' . $monster->attackText . ($tries > 1 ? ' (' . $hits . ' coup' . ($hits > 1 ? 's' : '') . ' sur ' . $tries . ')' : '') . ' : -' . $damage . ' PV.');
    }

    /** The waiting time after spotting, then the limits on attackers and attacks; a player who attacked it has neither. */
    private function mayAttack(Monster $monster, int $time, bool $atContact): bool
    {
        if ($monster->provoked) {
            return true;
        }
        if (!$atContact && $time - (int) $monster->spottedAt < $this->rules->seconds(MonsterRules::ATTACK_DELAY)) {
            return false;
        }
        $taken = $this->monsters->attacksOn((int) $monster->targetId, $time - $this->rules->seconds(MonsterRules::LIMIT_WINDOW));

        return $taken['attacks'] < $this->rules->get(MonsterRules::MAX_ATTACKS)
            && (in_array($monster->id, $taken['attackers'], true) || count($taken['attackers']) < $this->rules->get(MonsterRules::MAX_ATTACKERS));
    }
}
