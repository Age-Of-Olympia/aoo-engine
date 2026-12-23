<?php

namespace App\Board;

/** A request the board does not answer: its HTTP status, and the reason the page may show. */
final class RequestRefused extends \RuntimeException
{
    public function __construct(public readonly int $status, string $reason)
    {
        parent::__construct($reason);
    }

    public static function invalid(): self
    {
        return new self(400, 'Invalid request');
    }
}
