<?php

namespace App\Discovery;

use Classes\Player;

/** A book of discoveries, as the notebook shows it. */
interface Chapter
{
    /** @return list<Page> the pages that player has found */
    public function pages(Player $player): array;

    /** How many pages there are to find; null when the reader must not know */
    public function size(Player $player): ?int;
}
