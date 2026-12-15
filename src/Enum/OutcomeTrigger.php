<?php

namespace App\Enum;

/**
 * When an outcome runs, given the action's roll (action_outcomes.runs_on).
 */
enum OutcomeTrigger: string
{
    case Success = 'success';
    case Failure = 'failure';
    case Always = 'always';

    public function matches(bool $success): bool
    {
        return match ($this) {
            self::Success => $success,
            self::Failure => !$success,
            self::Always => true,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Success => 'succès',
            self::Failure => 'échec',
            self::Always => 'toujours',
        };
    }
}
