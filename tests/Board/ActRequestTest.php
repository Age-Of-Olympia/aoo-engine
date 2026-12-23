<?php

namespace Tests\Board;

use App\Board\ActRequest;
use PHPUnit\Framework\TestCase;

/** The new board's action request: what it accepts, and how the action reads it. */
class ActRequestTest extends TestCase
{
    public function testAWellFormedBodyGivesTheTargetsCellAndTheActionsInput(): void
    {
        $request = ActRequest::from((array) json_decode('{"action":"melee","targetId":7,"seenAt":{"x":1,"y":-2,"z":0},"text":"Hop"}', true));

        $this->assertNotNull($request);
        $this->assertSame(['melee', 7], [$request->action, $request->targetId]);
        $this->assertEquals((object) ['x' => 1, 'y' => -2, 'z' => 0, 'plan' => 'gaia'], $request->seenAt('gaia'));
        $input = $request->input('gaia');
        $this->assertSame('Hop', $input['text'], 'what the action reads comes along');
        $this->assertSame([1, -2, 0, 'gaia'], [$input['coordsX'], $input['coordsY'], $input['coordsZ'], $input['coordsPlan']], 'as action.php posted the cell');
    }

    public function testWithoutTargetNorCellTheActionIsOnOneself(): void
    {
        $request = ActRequest::from((array) json_decode('{"action":"equiper","itemId":8,"instanceId":322}', true));

        $this->assertNotNull($request);
        $this->assertNull($request->targetId);
        $this->assertNull($request->seenAt('gaia'));
        $this->assertSame(['action' => 'equiper', 'itemId' => 8, 'instanceId' => 322], $request->input('gaia'), 'no cell is made up');
    }

    public function testAnythingElseIsRefused(): void
    {
        foreach ([
            'not json',
            '{"targetId":7,"seenAt":{"x":1,"y":2,"z":0}}',
            '{"action":"melee","seenAt":{"x":1,"y":2,"z":0}}',
            '{"action":"melee","targetId":"7","seenAt":{"x":1,"y":2,"z":0}}',
            '{"action":"melee","targetId":7}',
            '{"action":"melee","targetId":7,"seenAt":{"x":1,"y":"2","z":0}}',
        ] as $json) {
            $this->assertNull(ActRequest::from((array) json_decode($json, true)), $json);
        }
    }
}
