<?php

use App\Monster\MonsterSpawn;

// The monsters of each biome (admin › Biomes); nothing while the module is off
echo count((new MonsterSpawn())->spawnNight()) . ' monster(s) appeared, done';
