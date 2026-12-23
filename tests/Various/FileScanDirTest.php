<?php

namespace Tests\Various;

use Classes\File;
use PHPUnit\Framework\TestCase;

/** img/ is not in git: a server may lack a folder the map editor lists. */
class FileScanDirTest extends TestCase
{
    public function testAMissingFolderHasNothingToList(): void
    {
        $this->assertSame([], File::scan_dir('img/no_such_folder/'));
    }

    public function testAFolderListsItsFilesWithoutTheirExtensionWhenAsked(): void
    {
        $this->assertContains('FileScanDirTest.php', File::scan_dir(__DIR__));
        $this->assertContains('FileScanDirTest', File::scan_dir(__DIR__, '.php'));
    }
}
