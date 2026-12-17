<?php

namespace App\Interface;

/**
 * Marks a condition that reads the board or who owns what on it. The action
 * simulator has neither: the executor takes such a condition as met.
 */
interface NeedsTheBoardInterface
{
}
