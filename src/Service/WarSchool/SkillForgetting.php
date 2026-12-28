<?php

namespace App\Service\WarSchool;

use Classes\Player;

/**
 * Forgetting a skill one has: a spell or technique, or a passive. What one
 * does not have is left alone; a spell lent by a worn item is not learned,
 * so it is not forgotten either.
 */
final class SkillForgetting
{
    public const SPELL = 'spell';
    public const PASSIVE = 'passive';

    /** True when the skill was had, and is forgotten. */
    public static function forget(Player $player, string $kind, string $name): bool
    {
        // Learned skills only: have_spell() also knows the basic actions and the borrowed spells
        if ($kind === self::SPELL && in_array($name, $player->get_spells(), true) && !SkillPrerequisiteService::isInnate($name)) {
            $player->end_spell($name);

            return true;
        }
        if ($kind === self::PASSIVE && $player->have_action_passive($name)) {
            $player->end_action_passive($name);

            return true;
        }

        return false;
    }
}
