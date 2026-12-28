<?php

use App\Monster\MonsterTurns;

// The monsters whose turn has come; nothing while the module is off
echo (new MonsterTurns())->playDue() . ' monster(s) played, done';
