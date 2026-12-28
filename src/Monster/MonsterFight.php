<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use App\Service\ActionExecutorService;
use App\Service\ActionService;
use Classes\Log;
use Classes\Player;

/** A monster's attacks, through the same engine as the players', and what its target reads of them. */
final class MonsterFight
{
    public function __construct(
        private readonly MonsterRepository $monsters = new MonsterRepository(),
        private readonly MonsterRules $rules = new MonsterRules(),
    ) {
    }

    /**
     * Bite while it has actions, the target is beside it and the limits allow
     * it. At contact it bites once: it keeps the rest to answer what comes next.
     *
     * @param bool $atContact the player just came within its reach or hit it: no waiting time
     * @return string|null what the target reads, null when it did not attack
     */
    public function attack(Monster $monster, Player $self, int $time, bool $atContact = false): ?string
    {
        $action = (new ActionService())->getActionByName($monster->attackAction);
        [$tries, $hits, $damage] = [0, 0, 0];
        while ($action !== null && $self->getRemaining('a') > 0 && !($atContact && $tries > 0)) {
            $target = PlayerFactory::legacy((int) $monster->targetId);
            $coords = $target->getCoords();
            if ($coords === null || $coords->plan !== $monster->plan || (int) $coords->z !== $monster->z
                || $monster->distanceTo((int) $coords->x, (int) $coords->y) > 1 || !$this->mayAttack($monster, $time, $atContact)) {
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

    /** One line for the whole turn, in the victim's journal and for those who see them. */
    private function tellAttacks(Monster $monster, int $tries, int $hits, int $damage): ?string
    {
        if ($tries === 0) {
            return null;
        }

        return $this->tell($monster, $hits === 0
            ? 'vous attaque' . ($tries > 1 ? ' ' . $tries . ' fois' : '') . ' et vous manque.'
            : 'vous ' . $monster->attackText . ($tries > 1 ? ' (' . $hits . ' coup' . ($hits > 1 ? 's' : '') . ' sur ' . $tries . ')' : '') . ' : -' . $damage . ' PV.');
    }

    /** A line about its target, in the target's journal */
    public function tell(Monster $monster, string $what, string $withOthers = ''): string
    {
        $self = PlayerFactory::legacy($monster->id);
        $self->get_data();
        $text = $self->data->name . $withOthers . ' ' . $what;
        Log::put(PlayerFactory::legacy((int) $monster->targetId), $self, $text, MonsterSenses::LOG_TYPE);

        return $text;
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
