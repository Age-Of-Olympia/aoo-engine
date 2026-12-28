<?php

namespace Tests\Various;

use App\Service\Map\Footprint;
use App\Service\Map\KeptFootprints;
use PHPUnit\Framework\TestCase;

/** The guessed cut-outs kept between requests: read back as they were, and guessed again when what they come from changed. */
class KeptFootprintsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'footprints');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function testTheyAreGuessedOnceUntilTheStampChangesOrTheFileAges(): void
    {
        $guesses = 0;
        $guess = static function () use (&$guesses): array {
            $guesses++;

            return ['test_statue' => Footprint::fromOffsets([0 => [0, 0], 1 => [1, 0]])];
        };
        $kept = new KeptFootprints($this->file);

        // The file tempnam() made is empty: unreadable is as good as missing
        $kept->get('a', $guess);
        $again = $kept->get('a', $guess);
        $this->assertSame(1, $guesses);
        $this->assertSame([2, 1], [$again['test_statue']->width(), $again['test_statue']->height()]);

        $kept->get('b', $guess);
        $this->assertSame(2, $guesses, 'the maps changed');

        touch($this->file, time() - 7200);
        $kept->get('b', $guess);
        $this->assertSame(3, $guesses, 'too old');
    }
}
