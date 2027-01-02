<?php

namespace Tests\Action\WarSchool;

use App\Entity\Action;
use App\Entity\ActionPassive;
use App\Service\WarSchool\SkillBuild;
use PHPUnit\Framework\TestCase;

final class SkillBuildTest extends TestCase
{
    private function skill(string $name, string $tree, int $level = 1): Action
    {
        $skill = new Action('technique');
        $skill->setName($name);
        $skill->setDisplayName($name);
        $skill->setText('');
        $skill->setCategory($tree);
        $skill->setLevel($level);
        return $skill;
    }

    /** @param list<Action|ActionPassive> $skills
     *  @param array<string,string> $owned
     */
    private function build(array $skills, int $limit = 15, array $owned = []): SkillBuild
    {
        $catalog = [];
        foreach ($skills as $skill) {
            if ($skill instanceof Action) {
                $catalog[$skill->getName()] = ['level' => $skill->getLevel(), 'category' => $skill->getCategory()];
            }
        }
        return new SkillBuild($skills, $owned, $catalog, [], 'humain', $limit);
    }

    public function testReplayChecksRaceRequirementsAndIncompatibilitiesInBothDirections(): void
    {
        $a = $this->skill('a', 'melee');
        $a->setPrerequisites('{"forbidden":["b"]}');
        $b = $this->skill('b', 'melee');
        $c = $this->skill('c', 'melee');
        $c->setRace('elfe');
        $d = $this->skill('d', 'melee');
        $d->setPrerequisites('{"need":["b"]}');
        $skills = [$a, $b, $c, $d];
        self::assertSame(['a'], $this->build($skills)->simulate(['a','b','c','d','a','unknown'])['choices']);
        self::assertSame(['b','d'], $this->build($skills)->simulate(['b','a','d'])['choices']);
    }

    public function testExistingSkillsAndSecondaryLevelsCountTowardsLimit(): void
    {
        $skills = [$this->skill('a','survival'), $this->skill('b','survival',2), $this->skill('c','survival',3)];
        $result = $this->build($skills, 2, ['a'=>'sort'])->simulate(['a','b','c']);
        self::assertSame(['b'], $result['choices']);
        self::assertSame(2, $result['count']);
        self::assertSame([], $this->build($skills)->simulate(['b','c'])['choices']);
    }

    public function testSpellsNeedMatchingSlotsAndIgnoreCompetenceLimit(): void
    {
        $passive = new ActionPassive();
        $passive->setName('slot');
        $passive->setDisplayName('Slot');
        $passive->setCategory('magic');
        $passive->setLevel(1);
        $passive->setType('spell-slot');
        $passive->setText('');
        $passive->setValue(1);
        $skills = [$passive, $this->skill('a','spell-off'), $this->skill('b','spell-off'), $this->skill('c','spell-off',2)];
        $result = $this->build($skills, 1)->simulate(['slot','c','a','b']);
        self::assertSame(['slot','a'], $result['choices']);
        self::assertSame('1/1', $result['slots'][1]);
        self::assertSame(1, $result['count']);
        self::assertSame([], $this->build($skills)->simulate(['a'])['choices']);
    }

    public function testProfileRevisitsLockedPrioritiesAndCanBeReplayed(): void
    {
        $restricted = $this->skill('restricted', 'melee');
        $restricted->setRace('elfe');
        $first = $this->skill('first', 'melee');
        $first->setPrerequisites('{"forbidden":["excluded"]}');
        $skills = [
            $restricted, $first, $this->skill('excluded', 'melee'),
            $this->skill('second', 'melee'), $this->skill('advanced', 'melee', 2),
            $this->skill('extra', 'survival'), $this->skill('other', 'distance'),
        ];
        $result = $this->build($skills, 4)->simulateProfile(
            ['advanced', 'restricted', 'first', 'excluded', 'missing'], ['melee']
        );
        self::assertSame(['first', 'second', 'advanced', 'extra'], $result['choices']);
        self::assertSame($result, $this->build($skills, 4)->simulate($result['choices']));
    }

    public function testProfileFillsSpellSlotsAfterReachingSkillLimit(): void
    {
        $slot = new ActionPassive();
        $slot->setName('slot');
        $slot->setDisplayName('Slot');
        $slot->setCategory('magic');
        $slot->setLevel(1);
        $slot->setType('spell-slot');
        $slot->setText('');
        $slot->setValue(1);
        $skills = [$slot, $this->skill('attack', 'spell-off'), $this->skill('heal', 'spell-support')];
        $result = $this->build($skills, 1)->simulateProfile(['heal', 'slot'], ['magic']);
        self::assertSame(['slot', 'heal'], $result['choices']);
        self::assertSame('1/1', $result['slots'][1]);
    }

    public function testOnlyOnePrimaryTreeCanReachLevelFour(): void
    {
        $skills = $choices = [];
        foreach (['melee', 'distance'] as $tree) {
            foreach ([1,1,2,2,3,3,4] as $i => $level) {
                $skills[] = $this->skill($tree . $i, $tree . '-off', $level);
                $choices[] = $tree . $i;
            }
        }
        $result = $this->build($skills)->simulate($choices);
        self::assertSame(['distance6'], $result['removed']);
        self::assertSame(13, $result['count']);
    }
}
