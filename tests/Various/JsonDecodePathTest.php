<?php

namespace Tests\Various;

use Classes\Json;
use PHPUnit\Framework\TestCase;

class JsonDecodePathTest extends TestCase
{
    public function testANameCannotClimbOutOfDatas(): void
    {
        // datas/public/../../composer.json exists: only the guard refuses it.
        $this->assertFalse((new Json())->decode('..', '../composer'));
        $this->assertFalse((new Json())->decode('forum', '../../../composer'));
    }
}
