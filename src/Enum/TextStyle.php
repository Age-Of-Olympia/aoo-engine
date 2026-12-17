<?php

namespace App\Enum;

/** How a value stands out in a RuleMessage; RuleMessageView picks the tag. */
enum TextStyle
{
    case Plain;
    case Bold;
    case Italic;
    case Underlined;
    /** The name of a biome the character enters, or leaves */
    case BiomeEntered;
    case BiomeLeft;
}
