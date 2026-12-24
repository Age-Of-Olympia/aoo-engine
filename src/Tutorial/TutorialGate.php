<?php

namespace App\Tutorial;

use App\Service\AdminAuthorizationService;
use Classes\Db;
use Classes\Player;

/**
 * What the tutorial asks of the board's page before one plays. The current
 * page (index.php) is its front door: it starts one, and holds back who has
 * neither finished nor skipped it. A tutorial already begun goes on with
 * either board.
 */
final readonly class TutorialGate
{
    private bool $enabled;
    /** @var array<string, mixed>|null the session left unfinished, if any */
    private ?array $unfinished;
    private bool $completed;

    public function __construct(private Player $player, private bool $running)
    {
        $sessions = new TutorialSessionManager(new Db());
        $mainId = TutorialHelper::getMainPlayerId();
        $this->enabled = TutorialFeatureFlag::isEnabledForPlayer((int) $player->id);
        $this->unfinished = $this->enabled || $running ? $sessions->getActiveSession($mainId) : null;
        $this->completed = $sessions->hasCompletedBefore($mainId);
    }

    public static function of(Player $player): self
    {
        return new self($player, TutorialHelper::isInTutorial());
    }

    /** Something to start or to choose first, that only the front door offers. */
    public function mustPassFrontDoor(): bool
    {
        if ($this->running) {
            return false;
        }
        $brandNew = $this->enabled && !$this->completed && $this->unfinished === null;
        $heldBack = $this->player->have_option('invisibleMode') && !AdminAuthorizationService::isAdmin();

        return !empty($_SESSION['auto_start_tutorial']) || $brandNew || $heldBack;
    }

    /** One runs, or may be resumed: the page needs the tutorial's scripts (Ui) and values(). */
    public function concerns(): bool
    {
        return $this->running || $this->unfinished !== null;
    }

    /** What js/tutorial reads of the page. */
    public function values(): string
    {
        $values = [
            'TUTORIAL_SKIP_REWARD_XP' => TutorialFeatureFlag::skipRewardXp(),
            'TUTORIAL_TOTAL_XP' => (new TutorialStepRepository())->getTotalXp($this->unfinished['version'] ?? '1.0.0'),
            'TUTORIAL_IS_REPLAY' => $this->completed,
            'TUTORIAL_NO_SESSION' => $this->unfinished === null,
            'TUTORIAL_IN_PROGRESS' => $this->running,
        ];

        return '<script>Object.assign(window, ' . json_encode($values, JSON_THROW_ON_ERROR) . ');</script>';
    }
}
