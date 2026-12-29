<?php

namespace App\Enum;

enum EquipResult: string {
    case Equip = "equip";
    case Unequip = "unequip";
    case Cursed = "cursed";
    case OtherRace = "otherRace";
    case DoNothing = "doNothing";
    case NoRoom = "noRoom";
    case NoAction = "noAction";
    case BagFull = "bagFull";
}