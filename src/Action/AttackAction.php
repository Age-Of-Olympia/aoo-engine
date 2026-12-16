<?php

namespace App\Action;

use App\Entity\Action;

abstract class AttackAction extends Action
{
    // Adrenaline + object-effect used to be added here in code; they now live as
    // outcomes owned by the "attack" type (action_outcomes.type_key)
    // and are applied by the executor via ActionTypeOutcomeResolver. XP and
    // log messages are likewise data now (action_type_xp / action_type_logs).

    public function activateAntiBerserk(): bool {
        return true;
    }
}
