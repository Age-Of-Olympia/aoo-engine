<?php

namespace Tests\Player;

use App\Service\ItemInstanceService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The exemplar's number and the item's come from the browser: they must agree, and belong to the player. */
#[Group('items')]
class ExemplarFromTheBrowserTest extends LegacyPlayerFixtureTestCase
{
    public function testTheExemplarMustBeThePlayersAndOfTheItemNamed(): void
    {
        $owner = $this->createRealPlayer('GmProprio');
        $other = $this->createRealPlayer('GmAutre');
        $wood = $this->itemOrSkip('bois');
        $stone = $this->itemOrSkip('pierre');
        $wood->add_item($owner, 1);
        $service = new ItemInstanceService();
        $instanceId = $service->promote((int) $owner->id, (int) $wood->id);

        $this->assertTrue($service->isExemplarOf($instanceId, (int) $owner->id, (int) $wood->id));
        $this->assertFalse($service->isExemplarOf($instanceId, (int) $other->id, (int) $wood->id), 'someone else\'s');
        $this->assertFalse($service->isExemplarOf($instanceId, (int) $owner->id, (int) $stone->id), 'another item');
    }
}
