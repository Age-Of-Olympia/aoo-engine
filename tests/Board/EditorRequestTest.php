<?php

namespace Tests\Board;

use App\Board\EditorRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** The map editor's requests: the cells they name, on the map the page shows. */
#[Group('database')]
class EditorRequestTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_editor_request';
    private const HERE = ['plan' => self::PLAN, 'z' => 1];

    protected function tearDown(): void
    {
        $this->purgePlan($this->link, self::PLAN);
        parent::tearDown();
    }

    /** @param array<string, mixed> $body */
    private function request(array $body): EditorRequest
    {
        return new EditorRequest($body, $this->createRealPlayer('Editeur'), (object) (self::HERE + ['x' => 0, 'y' => 0]));
    }

    /** @param array<string, mixed> $shown */
    #[DataProvider('elsewhere')]
    public function testNothingIsReadFromAPageThatShowsAnotherMap(array $shown): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->request($shown + ['x' => 3, 'y' => 4])->cell();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function elsewhere(): iterable
    {
        yield 'another plan' => [['shown' => ['plan' => 'gaia', 'z' => 1]]];
        yield 'another level' => [['shown' => ['plan' => self::PLAN, 'z' => 0]]];
        yield 'nothing said' => [[]];
    }

    public function testAZoneAndAListNameTheirCellsInOrder(): void
    {
        $at = fn (array $ids): array => array_map(fn (int $id): string => implode(',', (array) $this->link->fetchNumeric('SELECT x, y, z FROM coords WHERE id = ? AND plan = ?', [$id, self::PLAN])), $ids);

        $this->assertSame(['1,-1,1', '1,0,1', '2,-1,1', '2,0,1'], $at($this->request(['shown' => self::HERE, 'from' => [2, 0], 'to' => [1, -1]])->cells()));
        $this->assertSame(['5,5,1', '-3,2,1'], $at($this->request(['shown' => self::HERE, 'cells' => [[5, 5], [-3, 2], [5, 5]]])->cells()), 'each once');
        $this->expectException(\InvalidArgumentException::class);
        $this->request(['shown' => self::HERE, 'from' => [0, 0], 'to' => [100, 100]])->cells();
    }
}
