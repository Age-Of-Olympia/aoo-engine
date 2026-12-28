<?php

namespace Tests\Various;

use App\Database\QueryCounter;
use App\Entity\Race;
use App\Factory\EntityManagerFactory;
use App\Service\RaceService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** What each step asks of the types is read without their entities, and must say the same. */
#[Group('database')]
class RaceFlagsTest extends LegacyPlayerFixtureTestCase
{
    public function testTheFlagsReadAloneAgreeWithTheEntities(): void
    {
        $races = new RaceService();
        $structures = $races->getRacesByKind('structure');
        $names = static fn (callable $test): array => array_values(array_map(static fn (Race $race): string => $race->getName(), array_filter($structures, $test)));

        $this->assertNotSame([], $structures);
        $this->assertSame($names(static fn (Race $race): bool => !$race->blocksPassage()), $races->getPassableStructureNames());
        $this->assertSame($names(static fn (Race $race): bool => $race->isDoor() && $race->isLockable()), $races->getDoorRaceNames());

        $folders = $races->getImageDirMap();
        $colors = $races->getBgColorMap();
        foreach ($races->getAllRaces() as $race) {
            $this->assertSame([$race->imageDir(), $race->getBgColor()], [$folders[$race->getName()], $colors[$race->getName()]], $race->getName());
        }
    }

    /** A refused step undoes what its triggers did: nothing read meanwhile may be kept. */
    public function testARollbackMakesEveryKeptReadStale(): void
    {
        $connection = EntityManagerFactory::getEntityManager()->getConnection();
        $connection->beginTransaction();
        $writes = QueryCounter::writesTo('players_bonus');
        $connection->rollBack();

        $this->assertGreaterThan($writes, QueryCounter::writesTo('players_bonus'));
    }
}
