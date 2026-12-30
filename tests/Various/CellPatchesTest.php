<?php

namespace Tests\Various;

use App\Service\Map\BiomeCellService;
use App\Service\Map\CellPatches;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CellPatchesTest extends TestCase
{
    /** @param list<string> $rows from the north, "." for no kind, the outer row and column empty */
    private static function grid(array $rows): CellPatches
    {
        return new CellPatches(array_map('intval', str_split(str_replace('.', '0', implode('', array_reverse($rows))))), strlen($rows[0]));
    }

    /** @param list<string> $rows */
    #[DataProvider('shapes')]
    public function testAnOutlineCoversExactlyItsCells(array $rows, int $patches): void
    {
        $width = strlen($rows[0]);
        $grid = self::grid($rows);
        $this->assertCount($patches, $grid->patches());
        foreach ($grid->patches() as $patch) {
            $outline = array_map(static fn (int $corner): array => [$corner % $width, intdiv($corner, $width)], $grid->outline($patch));
            $expected = array_map(static fn (int $at): array => [$at % $width, intdiv($at, $width)], $patch);
            sort($expected);
            $this->assertSame($expected, BiomeCellService::cellsInside($outline));
        }
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function shapes(): iterable
    {
        yield 'a square' => [['....', '.11.', '.11.', '....'], 1];
        yield 'a ring around another kind' => [['.....', '.111.', '.121.', '.111.', '.....'], 2];
        yield 'two holes, one behind the other' => [['.......', '.11111.', '.1.1.1.', '.11111.', '.......'], 1];
        yield 'holes that meet by a corner' => [['......', '.1111.', '.1.11.', '.11.1.', '.1111.', '......'], 1];
        yield 'patches that meet by a corner' => [['....', '.1..', '..1.', '....'], 2];
        yield 'a patch pinched at a corner' => [['.....', '.11..', '.1.1.', '.111.', '.....'], 1];
    }

    public function testGroupsApartMakeOneOutline(): void
    {
        // One group below the leftmost ones
        $rows = ['.........', '.1...1.1.', '...1.....', '.11...11.', '.11.1.1..', '...1.....', '.........'];
        $cells = array_keys(array_filter(self::grid($rows)->cells()));
        $outline = array_map(static fn (int $corner): array => [$corner % 9, intdiv($corner, 9)], self::grid($rows)->outline($cells));
        $expected = array_map(static fn (int $at): array => [$at % 9, intdiv($at, 9)], $cells);
        sort($expected);

        $this->assertSame($expected, BiomeCellService::cellsInside($outline));
    }

    public function testABorderMovesOntoTheCliffNextToIt(): void
    {
        $grid = self::grid(['........', '.111222.', '.111222.', '.111222.', '........']);
        // The cliff stands one cell inside the second kind, on column 5
        $grid->snapTo([13 => true, 21 => true, 29 => true], []);

        $this->assertSame([1, 1, 1, 1], array_slice($grid->cells(), 17, 4), 'the first kind goes up to the cliff');
        $this->assertSame(2, $grid->cells()[22]);
    }

    public function testARimIsTakenFromInsideAndNotAroundAPeak(): void
    {
        $grid = self::grid(['..........', '.31111111.', '.31111111.', '.31111251.', '.31111111.', '.31111111.', '..........']);
        $grid->rim(1, 4, 2, []);

        $this->assertSame(array_map('intval', str_split('0344111110')), array_slice($grid->cells(), 10, 10));
        $this->assertSame(array_map('intval', str_split('0344112510')), array_slice($grid->cells(), 30, 10));
    }

    public function testASmallPatchJoinsItsNeighbourAndALoneOneStays(): void
    {
        $grid = self::grid(['.......', '.1111..', '.1211..', '.1111..', '.....3.', '.......']);
        $grid->absorb([1 => 3, 2 => 3, 3 => 3]);

        $this->assertEquals([1 => 12, 3 => 1], array_count_values(array_filter($grid->cells())));
    }

    public function testALoneCellGoesAndADiagonalLineStays(): void
    {
        $grid = self::grid(['........', '.111111.', '.121111.', '.111121.', '.111211.', '.111111.', '........']);
        $grid->dropSmall(2);

        $this->assertSame([20, 29], array_keys($grid->cells(), 2, true));
    }

    public function testSmoothingSparesTheFixedKinds(): void
    {
        $rows = ['.....', '.111.', '.121.', '.111.', '.....'];
        $river = self::grid($rows);
        $river->smooth([2 => true]);
        $speck = self::grid($rows);
        $speck->smooth([]);

        $this->assertContains(2, $river->cells());
        $this->assertNotContains(2, $speck->cells());
    }
}
