<?php

namespace App\Discovery;

/** A page as its reader sees it. */
final class Page
{
    /**
     * @param string $image address of its picture
     * @param list<string> $lines what was learnt, one fact per line
     * @param array<string, string> $pinned label => address of the small pictures pinned beside it
     * @param bool $isSketch known by sight only: its picture is a quick drawing
     */
    public function __construct(
        public readonly string $title,
        public readonly string $image,
        public readonly string $text = '',
        public readonly array $lines = [],
        public readonly array $pinned = [],
        public readonly bool $isSketch = false,
    ) {
    }
}
