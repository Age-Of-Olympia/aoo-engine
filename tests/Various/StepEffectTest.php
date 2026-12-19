<?php

namespace Tests\Various;

use App\Service\PlantsService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** A plant whose type gives a status on stepping hands it to whoever walks onto its cell. */
#[Group('database')]
class StepEffectTest extends LegacyPlayerFixtureTestCase
{
    public function testABrambleGivesItsStatusOnItsCellOnly(): void
    {
        if ($this->link->fetchOne("SELECT 1 FROM races WHERE name = 'ronce' AND step_effect = 'ronce'") === false) {
            $this->markTestSkipped('type « ronce » absent du catalogue de test');
        }
        $cell = $this->coordsIdOn('gaia', 9871, 9871);
        $next = $this->coordsIdOn('gaia', 9872, 9871);
        $this->trackEntityId(PlantsService::plantAt('ronce', $cell));

        $this->assertSame([['effect' => 'ronce', 'duration' => 1, 'value' => 1, 'label' => 'Ronces']], PlantsService::stepEffectsAt($cell));
        $this->assertSame([], PlantsService::stepEffectsAt($next), 'nothing gives a status beside it');
    }
}
