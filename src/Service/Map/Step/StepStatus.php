<?php

namespace App\Service\Map\Step;

enum StepStatus: string
{
    /** The request makes no sense: not two numbers, or not next to the character. */
    case Invalid = 'invalid';
    /** The game says no; nothing changed unless `paid` says so. */
    case Refused = 'refused';
    /** A question to answer before the step goes on; nothing changed. */
    case Asks = 'asks';
    case Moved = 'moved';
    /** The step killed the character: the death screen is armed. */
    case Died = 'died';
}
