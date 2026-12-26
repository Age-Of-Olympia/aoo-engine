<?php

namespace Tests\Action\Condition;

use App\Entity\Action;
use App\Action\Condition\ConditionObject;
use App\Action\Condition\RequiresFaithCondition;
use App\Action\Condition\RequiresGodAffiliationCondition;
use App\Action\Condition\TargetRaceCondition;
use App\Entity\ActionCondition;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * What the engine learns in order to speak about gods and altars.
 *
 * Three rules the catalogue could not express: aim at a NAMED type, ask about
 * a god on either side of the gesture, and charge faith points. Nothing here
 * knows what an altar is — that stays in the data.
 */
#[Group('action-condition')]
class GodAndFaithConditionsTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private function actor(array $data): Player
    {
        $actor = $this->createMock(Player::class);
        $actor->method('isSimulated')->willReturn(true);
        $actor->data = (object) $data;

        return $actor;
    }

    /** @param array<string, mixed> $params */
    private function condition(array $params): ActionCondition
    {
        $action = new Action('search');
        $action->setName('gm_test');

        return (new ActionCondition())->setParameters($params)->setAction($action);
    }

    public function testOnlyPositiveAffinitiesCountAsAffiliations(): void
    {
        $condition = new RequiresGodAffiliationCondition();
        foreach ([-1, 0, 1] as $score) {
            $actor = $this->actor(['godId'=>99, 'pantheon'=>[7=>['affinity'=>$score]]]);
            self::assertSame($score > 0, $condition->check($actor, null, $this->condition([]), new ConditionObject())->isSuccess());
            self::assertSame($score <= 0, $condition->check($actor, null, $this->condition(['state'=>'none']), new ConditionObject())->isSuccess());
        }
    }

    public function testNeutralAltarAndOtherDivinityUseAllAffiliations(): void
    {
        $condition = new RequiresGodAffiliationCondition();
        $actor = $this->actor(['pantheon'=>[7=>['affinity'=>1], 8=>['affinity'=>2]]]);
        foreach ([0,7,8,9] as $god) {
            $altar = $this->actor(['race'=>'altar','godId'=>$god]);
            foreach (['none'=>$god === 0, 'other'=>$god === 9] as $state=>$expected) {
                $rule = $this->condition(['side'=>'target','state'=>$state]);
                self::assertSame($expected, $condition->check($actor, $altar, $rule, new ConditionObject())->isSuccess());
            }
        }
        $temple = $this->actor(['race'=>'temenos', 'temenosGod'=>9]);
        $rule = $this->condition(['side'=>'target','state'=>'other']);
        self::assertTrue($condition->check($actor, $temple, $rule, new ConditionObject())->isSuccess());
    }

    /** A named type, where the category "structure" is not precise enough. */
    public function testAimingAtANamedType(): void
    {
        $condition = new TargetRaceCondition();
        $params = ['allowed' => ['altar']];

        $this->assertTrue($condition->check(
            $this->actor([]), $this->actor(['race' => 'altar']), $this->condition($params), new ConditionObject()
        )->isSuccess());

        $this->assertFalse($condition->check(
            $this->actor([]), $this->actor(['race' => 'palissade']), $this->condition($params), new ConditionObject()
        )->isSuccess());
    }

    /** The form yields text; a comma-separated list means the same thing. */
    public function testTheListIsReadFromTextToo(): void
    {
        $this->assertTrue((new TargetRaceCondition())->check(
            $this->actor([]),
            $this->actor(['race' => 'altar']),
            $this->condition(['allowed' => 'forge, altar']),
            new ConditionObject()
        )->isSuccess());
    }

    /** Naming nothing forbids nothing: a half-filled entry is not a wall. */
    public function testNamingNoTypeForbidsNothing(): void
    {
        $this->assertTrue((new TargetRaceCondition())->check(
            $this->actor([]), $this->actor(['race' => 'palissade']), $this->condition([]), new ConditionObject()
        )->isSuccess());
    }

    /** Faith is not a characteristic: it has its own price and its own purse. */
    public function testFaithIsCheckedAgainstWhatIsHeld(): void
    {
        $condition = new RequiresFaithCondition();
        $params = ['pf' => 50];

        $this->assertTrue($condition->check(
            $this->actor(['pf' => 50]), null, $this->condition($params), new ConditionObject()
        )->isSuccess(), 'juste assez suffit');

        $refused = $condition->check(
            $this->actor(['pf' => 49]), null, $this->condition($params), new ConditionObject()
        );

        $this->assertFalse($refused->isSuccess());
        $this->assertStringContainsString('50 points de foi', $refused->getConditionFailureMessages()[0]);
        $this->assertStringContainsString('49', $refused->getConditionFailureMessages()[0], 'dire ce qu\'on a');
    }

    /** The executor only queues what declares itself a debit. */
    public function testFaithDeclaresItselfADebit(): void
    {
        $this->assertTrue(
            (new RequiresFaithCondition())->toRemove(),
            'toRemove() false means checked-but-never-charged through the executor'
        );
    }

    /** And it is actually spent, through the only method that knows how. */
    public function testFaithIsSpentOnPayment(): void
    {
        $actor = $this->createMock(Player::class);
        $actor->data = (object) ['pf' => 80];
        $actor->expects($this->once())->method('put_pf')->with(-50);

        $messages = (new RequiresFaithCondition())
            ->applyCosts($actor, null, $this->condition(['pf' => 50]));

        $this->assertStringContainsString('50 points de foi', $messages[0]);
    }
}
