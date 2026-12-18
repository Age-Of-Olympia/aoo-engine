<?php

namespace Tests\Action\Schema;

use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Entity\OutcomeInstruction;
use App\Service\Action\ActionTypeDiscovery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-schema')]
class ActionTypeDiscoveryTest extends TestCase
{
    public function testEveryFileOfTheFolderIsAType(): void
    {
        $map = ActionTypeDiscovery::typeMap(OutcomeInstruction::class);

        $this->assertSame(LifeLossOutcomeInstruction::class, $map['lifeloss']);
        $this->assertCount(count(glob(__DIR__ . '/../../../src/Action/OutcomeInstruction/*OutcomeInstruction.php')), $map);
    }

    public function testTheKeyIsTheLowercasedNameWithoutTheSuffix(): void
    {
        $this->assertSame('lifeloss', ActionTypeDiscovery::typeOf(new LifeLossOutcomeInstruction()));
        $this->assertSame('lifeloss', ActionTypeDiscovery::typeOf(LifeLossOutcomeInstruction::class));
    }
}
