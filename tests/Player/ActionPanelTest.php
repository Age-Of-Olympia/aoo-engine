<?php

namespace Tests\Player;

use App\Factory\EntityManagerFactory;
use App\Service\Observe\EntityButtons;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/**
 * The actions panel: by colour, the starting actions first, and what the
 * display context refuses kept apart with its reason (EntityButtons::displayableActions).
 */
#[Group('entities-baseline')]
class ActionPanelTest extends LegacyPlayerFixtureTestCase
{
    private const SKILLS = ['armure', 'aveuglement', 'arcane_precise', 'attaque_violente'];

    /** @var list<array<string, mixed>> the skills' conditions as seeded, put back afterwards */
    private array $conditions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $known = $this->link->fetchFirstColumn("SELECT name FROM actions WHERE name IN ('" . implode("','", self::SKILLS) . "')");
        if (count($known) !== count(self::SKILLS)) {
            $this->markTestSkipped('Skills not seeded.');
        }
        $this->conditions = $this->link->fetchAllAssociative(
            "SELECT ac.id, ac.display_context, ac.parameters FROM action_conditions ac JOIN actions a ON a.id = ac.action_id
              WHERE a.name IN ('" . implode("','", self::SKILLS) . "')"
        );
        $this->link->executeStatement(
            "UPDATE action_conditions SET display_context = 1 WHERE conditionType IN ('RequiresDistance', 'RequiresWeaponType')
                AND id IN (" . implode(',', array_column($this->conditions, 'id')) . ')'
        );
        EntityManagerFactory::getEntityManager()->clear();
    }

    protected function tearDown(): void
    {
        foreach ($this->conditions as $condition) {
            $this->link->update('action_conditions', $condition, ['id' => $condition['id']]);
        }
        parent::tearDown();
    }

    /** @return array<string, array<string, mixed>> the panel by action name, in its order */
    private function panelAt(int $distance): array
    {
        $viewer = $this->createRealPlayer('GmPanel');
        $target = $this->createRealPlayer('GmPanel');
        $this->movePlayerTo((int) $viewer->id, 0, 0);
        $this->movePlayerTo((int) $target->id, 0, $distance);
        foreach (self::SKILLS as $skill) {
            $viewer->add_action($skill);
        }
        $viewer = new Player((int) $viewer->id);
        $target = new Player((int) $target->id);
        $viewer->get_data();
        $target->get_data();

        $panel = [];
        foreach (EntityButtons::displayableActions($viewer, $target) as $shown) {
            $panel[$shown['action']->getName()] = [...$shown, 'group' => EntityButtons::group($shown['action'])];
        }

        return $panel;
    }

    public function testTheActionsComeByColour(): void
    {
        $groups = array_column($this->panelAt(1), 'group');
        $order = ['neutral', 'offensive', 'curse', 'blessing', 'defensive'];
        $ranks = array_map(static fn (string $group): int|false => array_search($group, $order, true), $groups);
        $sorted = $ranks;
        sort($sorted);

        $this->assertSame($sorted, $ranks);
        $this->assertGreaterThanOrEqual(4, count(array_unique($groups)));
    }

    public function testOnlyWhatTheTargetsDistanceAllowsIsNotRefused(): void
    {
        $adjacent = $this->panelAt(1);
        $this->assertNull($adjacent['armure']['refusal']);
        $this->assertStringContainsString('trop proche', (string) $adjacent['arcane_precise']['refusal']);

        $far = $this->panelAt(3);
        $this->assertNull($far['arcane_precise']['refusal']);
        $this->assertStringContainsString('trop loin', (string) $far['armure']['refusal']);
    }

    public function testAnActionTheViewerCannotPayStaysAndSaysWhatLacks(): void
    {
        $this->link->executeStatement(
            "UPDATE action_conditions ac JOIN actions a ON a.id = ac.action_id
                SET ac.parameters = '{\"a\":1,\"pm\":9999}'
              WHERE a.name = 'armure' AND ac.conditionType = 'RequiresTraitValue'"
        );
        EntityManagerFactory::getEntityManager()->clear();

        $armour = $this->panelAt(1)['armure'];
        $this->assertNull($armour['refusal']);
        $this->assertStringContainsString('Pas assez de PM', (string) $armour['lacking']);
    }
}
