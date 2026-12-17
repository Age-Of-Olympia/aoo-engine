<?php

namespace Tests\Tutorial;

use App\Service\TutorialStepSaveService;
use App\Service\TutorialStepValidationService;
use App\Tutorial\TutorialStepRepository;
use Classes\Db;
use PHPUnit\Framework\Attributes\Group;
use Tests\Tutorial\Mock\TutorialIntegrationTestCase;

#[Group('tutorial')]
class TutorialRewardTest extends TutorialIntegrationTestCase
{
    private const VERSION = '9.9.9';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../config/db_constants.php';
        require_once __DIR__ . '/../../config/functions.php';
        $GLOBALS['link'] = $this->conn;
    }

    public function testTheRewardFollowsTheActiveSteps(): void
    {
        $steps = new TutorialStepRepository();
        $this->assertSame(0, $steps->getTotalXp(self::VERSION));

        $first = $this->seedStep('a', 10);
        $this->seedStep('b', 25);
        $this->seedStep('c', 100, isActive: false);
        $this->assertSame(35, $steps->getTotalXp(self::VERSION));

        $this->conn->executeStatement('UPDATE tutorial_steps SET xp_reward = 40 WHERE id = ?', [$first]);
        $this->assertSame(65, $steps->getTotalXp(self::VERSION));
    }

    public function testSavingAStepKeepsTheMarginOfItsHighlights(): void
    {
        $step = $this->seedStep('a', 10);
        $this->conn->executeStatement(
            "INSERT INTO tutorial_step_highlights (step_id, selector, padding) VALUES (?, '#avatar', 50), (?, '#gone', 20)",
            [$step, $step]
        );

        $validator = new TutorialStepValidationService();
        (new TutorialStepSaveService(new Db(), $validator))->saveStep([
            'version' => self::VERSION, 'step_id' => 'a', 'step_number' => '1', 'step_type' => 'info',
            'title' => 'A', 'text' => 'A', 'xp_reward' => '10', 'is_active' => '1',
            'highlights' => ['#avatar', '#new'],
        ], $step);

        $this->assertEquals(
            ['#avatar' => 50, '#new' => 0],
            $this->conn->fetchAllKeyValue('SELECT selector, padding FROM tutorial_step_highlights WHERE step_id = ?', [$step])
        );
    }

    private function seedStep(string $stepId, int $xp, bool $isActive = true): int
    {
        $this->conn->insert('tutorial_steps', [
            'version' => self::VERSION, 'step_id' => $stepId, 'step_number' => ord($stepId), 'step_type' => 'info',
            'title' => $stepId, 'text' => $stepId, 'xp_reward' => $xp, 'is_active' => (int) $isActive,
        ]);

        return (int) $this->conn->lastInsertId();
    }
}
