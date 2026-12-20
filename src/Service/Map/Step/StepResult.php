<?php

namespace App\Service\Map\Step;

use App\Action\DeathReport;
use App\Action\RuleMessage;

/** What a step did, for the board to show: no HTML, each client draws it its own way. */
final readonly class StepResult
{
    /**
     * @param list<RuleMessage> $notices what the ground or a fall tells the player
     * @param list<RuleMessage> $biomeNotices the biomes entered and left
     * @param list<DeathReport> $deathReports who died of it (digging can kill)
     */
    private function __construct(
        public StepStatus $status,
        public string $message = '',
        public ?StepQuestion $question = null,
        public bool $paid = false,
        public array $notices = [],
        public array $biomeNotices = [],
        public array $deathReports = [],
        public bool $dugBareHanded = false,
    ) {
    }

    public static function invalid(string $message): self
    {
        return new self(StepStatus::Invalid, $message);
    }

    /**
     * @param bool              $paid         the attempt cost something (a dig that failed)
     * @param list<DeathReport> $deathReports
     */
    public static function refused(string $message, bool $paid = false, array $deathReports = []): self
    {
        return new self(StepStatus::Refused, $message, paid: $paid, deathReports: $deathReports);
    }

    public static function asks(StepQuestion $question): self
    {
        return new self(StepStatus::Asks, question: $question);
    }

    /**
     * @param list<RuleMessage> $notices
     * @param list<RuleMessage> $biomeNotices
     * @param list<DeathReport> $deathReports
     */
    public static function moved(array $notices, array $biomeNotices, array $deathReports = [], bool $dugBareHanded = false): self
    {
        return new self(StepStatus::Moved, notices: $notices, biomeNotices: $biomeNotices, deathReports: $deathReports, dugBareHanded: $dugBareHanded);
    }

    /** @param list<DeathReport> $deathReports */
    public static function died(array $deathReports = []): self
    {
        return new self(StepStatus::Died, deathReports: $deathReports);
    }
}
