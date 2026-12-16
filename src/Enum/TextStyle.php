<?php

namespace App\Enum;

/** How a value stands out in a RuleMessage; RuleMessageView picks the tag. */
enum TextStyle
{
    case Plain;
    case Bold;
    case Italic;
    case Underlined;
}
