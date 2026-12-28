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
     * @param array<int, mixed> $monsterPaths the cells the monsters in sight walked, for the board to draw
     * @param bool $fishBites the page asks whether to fish (fish.php)
     */
    private function __construct(
        public StepStatus $status,
        public string $message = '',
        public ?StepQuestion $question = null,
        public array $notices = [],
        public array $biomeNotices = [],
        public array $deathReports = [],
        public bool $dugBareHanded = false,
        public bool $fishBites = false,
        public array $monsterPaths = [],
    ) {
    }

    public static function invalid(string $message): self
    {
        return new self(StepStatus::Invalid, $message);
    }

    public static function refused(string $message): self
    {
        return new self(StepStatus::Refused, $message);
    }

    public static function asks(StepQuestion $question): self
    {
        return new self(StepStatus::Asks, question: $question);
    }

    /**
     * @param list<RuleMessage> $notices
     * @param list<RuleMessage> $biomeNotices
     * @param list<DeathReport> $deathReports
     * @param array<int, mixed> $monsterPaths
     */
    public static function moved(array $notices, array $biomeNotices, array $deathReports = [], bool $dugBareHanded = false, bool $fishBites = false, array $monsterPaths = []): self
    {
        return new self(StepStatus::Moved, notices: $notices, biomeNotices: $biomeNotices, deathReports: $deathReports, dugBareHanded: $dugBareHanded, fishBites: $fishBites, monsterPaths: $monsterPaths);
    }

    /** @param list<DeathReport> $deathReports */
    public static function died(array $deathReports = []): self
    {
        return new self(StepStatus::Died, deathReports: $deathReports);
    }
}
