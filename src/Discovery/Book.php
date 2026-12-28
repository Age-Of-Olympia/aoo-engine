<?php

namespace App\Discovery;

/** The books of discoveries, as `players_discoveries.book` names them. */
enum Book: string
{
    case Dishes = 'dishes';
    case Creatures = 'creatures';
    case Places = 'places';
}
