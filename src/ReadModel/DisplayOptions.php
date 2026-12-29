<?php

namespace App\ReadModel;


/** What a player may show or hide on the board. */
final class DisplayOptions
{
    /** The board's display options, by option name: the layers popover's entries */
    public const BOARD_OPTIONS = [
        'raceHint'         => 'Indice de race',
        'raceHintMax'      => 'Indice de race maximale',
        'showBlockedTiles' => 'Cases infranchissables',
        'hideGrid'         => 'Masquer la grille',
        'noMask'           => 'Désactiver les masques météo',
        'hideBoardCoords'  => 'Masquer les coordonnées du bord',
        'hideBuildingsLayer' => 'Masquer les bâtiments (cartes)',
        'hideStructureBorders' => 'Masquer la bordure des décors',
        'hideReachRadar'   => 'Masquer le radar de portée',
    ];

}
