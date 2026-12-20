<?php

namespace App\Service\Map\Step;

/** What a step did, for the board to show: no HTML, each client draws it its own way. */
final readonly class StepResult
{
    /**
     * @param list<string> $notices what the ground or a fall tells the player, HTML
     * @param list<string> $biomeNotices the biomes entered and left, HTML
     */
    private function __construct(
        public StepStatus $status,
        public string $message = '',
        public ?StepQuestion $question = null,
        public bool $paid = false,
        public array $notices = [],
        public array $biomeNotices = [],
        public string $deathReport = '',
        public bool $dugBareHanded = false,
    ) {
    }

    public static function invalid(string $message): self
    {
        return new self(StepStatus::Invalid, $message);
    }

    /** @param bool $paid the attempt cost something (a dig that failed) */
    public static function refused(string $message, bool $paid = false, string $deathReport = ''): self
    {
        return new self(StepStatus::Refused, $message, paid: $paid, deathReport: $deathReport);
    }

    public static function asks(StepQuestion $question): self
    {
        return new self(StepStatus::Asks, question: $question);
    }

    /**
     * @param list<string> $notices
     * @param list<string> $biomeNotices
     */
    public static function moved(array $notices, array $biomeNotices, string $deathReport = '', bool $dugBareHanded = false): self
    {
        return new self(StepStatus::Moved, notices: $notices, biomeNotices: $biomeNotices, deathReport: $deathReport, dugBareHanded: $dugBareHanded);
    }

    public static function died(string $deathReport = ''): self
    {
        return new self(StepStatus::Died, deathReport: $deathReport);
    }
}
