<?php

namespace Tests\Various;

use App\Service\PlanConfigService;
use App\Service\PlanService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

/** "Déplacements gratuits" is plan config: edited, read by go.php, copied with the plan (tutorial instances). */
class PlanFreeMovesTest extends TestCase
{
    use LegacyBootstrapTrait;

    private const PREFIX = 'plan_test_free_';

    private ?Connection $conn = null;

    protected function setUp(): void
    {
        $this->conn = $this->bootstrapLegacyOrSkip();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        if ($this->conn !== null) {
            $this->cleanup();
        }
    }

    private function cleanup(): void
    {
        $this->conn->executeStatement("DELETE FROM plans WHERE slug LIKE '" . self::PREFIX . "%'");
        PlanService::forget();
        \App\Factory\EntityManagerFactory::getEntityManager()->clear();
    }

    public function testFreeMovesAreEditedReadAndCopiedWithThePlan(): void
    {
        $slug = self::PREFIX . 'demo';
        $this->conn->insert('plans', ['slug' => $slug, 'name' => $slug]);
        PlanService::forget($slug);
        $this->assertObjectNotHasProperty('free_moves', plans()->read($slug), 'off by default: a step costs a movement');

        $config = new PlanConfigService();
        $config->write($slug, $config->parse(['free_moves' => 'true']));
        $this->assertSame('true', $config->read($slug)['free_moves']);
        PlanService::forget($slug);
        $this->assertTrue(plans()->read($slug)->free_moves);

        $config->copy($slug, self::PREFIX . 'copie');
        PlanService::forget();
        $this->assertTrue(plans()->read(self::PREFIX . 'copie')->free_moves, 'a tutorial instance keeps its template\'s setting');
    }
}
