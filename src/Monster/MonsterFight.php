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
     * allow it. At contact it strikes once. An answer to a blow costs none of its actions.
     *
     * @param bool $atContact the player just came within its reach or hit it: no waiting time
     * @param bool $answers it was just hit: no fire keeps it from answering
     * @return string|null what the target reads, null when it did not attack
     */
    public function attack(Monster $monster, Player $self, int $time, bool $atContact = false, bool $answers = false): ?string
    {
        if (!$answers && $this->isHeldByFire($monster)) {
            if ($this->prowls($monster, $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY))) {
                (new MonsterFires())->burnDown($monster);
            }

            return null;
        }
        $action = (new ActionService())->getActionByName($monster->attackAction);
        [$tries, $hits, $damage, $hardest] = [0, 0, 0, 0];
        if ($answers) {
            if (!$this->canStrikeBack($monster)) {
                return null;
            }
            // The action engine charges one: this one is not its own
            $self->putBonus(['a' => 1]);
        }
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
            // On its own turn the player may be away: it never finishes them off
            if (!$atContact && $pvBefore <= max(Judgement::blow(Fighter::of($self), Fighter::of($target)), $hardest)) {
                $text = $this->tellAttacks($monster, $tries, $hits, $damage);
                $gone = $this->voice->leavesForDead($monster);
                $monster->calm(State::Returning);

                return $text ?? $gone;
            }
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
            $hardest = max($hardest, $lost);
            $this->monsters->recordAttack((int) $target->id, $monster->id, $time, $answers);
            if ($executor->getDeathReports() !== []) {
                // Its death is written already: the blow comes before it
                $text = $this->tellAttacks($monster, $tries, $hits, $damage, $time - 1);
                $monster->calm(State::Returning);

                return $text;
            }
        }

        if ($answers && $tries === 0) {
            $self->putBonus(['a' => -1]);
        }

        return $this->tellAttacks($monster, $tries, $hits, $damage);
    }

    /** It answers so many blows during each turn of whoever strikes it, even with no action left. */
    public function canStrikeBack(Monster $monster): bool
    {
        return $this->monsters->strikeBacksUsed($monster) < $monster->strikeBacks;
    }

    /** What the target reads of one that did not strike: it is there, within reach. */
    public function lurk(Monster $monster): ?string
    {
        // Where the target is now, which it may not have seen
        $coords = PlayerFactory::legacy((int) $monster->targetId)->getCoords();
        if ($coords === null || $coords->plan !== $monster->plan) {
            return null;
        }
        $distance = $monster->distanceTo((int) $coords->x, (int) $coords->y);
        if ($this->isHeldByFire($monster)) {
            return $this->prowls($monster, $distance) ? $this->heldByFire($monster) : null;
        }

        return $distance <= $monster->attackRange && $this->isWithinReach($monster) ? $this->voice->lurks($monster, $this->isProtectedByFire($monster)) : null;
    }

    /** Half a respite between two of these lines: a rest beside a fire reads one or two. */
    public function heldByFire(Monster $monster): ?string
    {
        return $this->voice->heldByFire($monster, time() - intdiv($this->rules->seconds(MonsterRules::RESPITE), 2));
    }

    /** Hunting, its target within reach. Whether it has a blow left is not to be told. */
    public function isWithinReach(Monster $monster): bool
    {
        return $monster->state === State::Hunting
            && $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY) <= $monster->attackRange;
    }

    public function isHeldByFire(Monster $monster): bool
    {
        $fires = new MonsterFires();

        return MonsterFires::hold($monster, $fires->mindedBy($monster));
    }

    /** Held off by a fire, and close enough to its limit to be the reason of a quiet night */
    private function prowls(Monster $monster, int $distance): bool
    {
        return $distance <= $this->rules->get(MonsterRules::FIRE_DISTANCE) + $this->rules->get(MonsterRules::PROWL);
    }

    private function isProtectedByFire(Monster $monster): bool
    {
        return (new MonsterFires())->isProtected((int) $monster->targetId, $monster->plan, $monster->z, (int) $monster->lastX, (int) $monster->lastY);
    }

    /** One line for the whole turn, in the victim's journal, and one for whoever sees the monster. */
    private function tellAttacks(Monster $monster, int $tries, int $hits, int $damage, ?int $at = null): ?string
    {
        if ($tries === 0) {
            return null;
        }
        $this->voice->showsAttack($monster, $tries, $hits, $damage, $at);

        return $this->voice->tellTarget($monster, $hits === 0
            ? 'vous attaque' . ($tries > 1 ? ' ' . $tries . ' fois' : '') . $this->voice->from($monster) . ' et vous manque.'
            : 'vous ' . $monster->attackText . $this->voice->from($monster) . MonsterVoice::blows($tries, $hits, $damage), at: $at);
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
