<?php

namespace Tests\Various;

use App\Service\EffectService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

/**
 * DB-backed EffectService (effects / effect_controls), the replacement for
 * the EFFECTS_* / ELE_* constants of config/constants.php.
 *
 * Pins the invariants those constants carried, on the migration seed:
 *  - the master-list contract: exists() knows a seeded effect, refuses an
 *    unknown one; getIcon() falls back on FALLBACK_ICON;
 *  - the five ephemeral stances (ex-EFFECTS_HIDDEN);
 *  - the buff/debuff carac maps (ex-ELE_DEBUFFS / ELE_BUFFS);
 *  - the elemental cycle and its COMPUTED inverse (ex-ELE_CONTROLS /
 *    ELE_IS_CONTROLED);
 *  - mark_turns: what an effect adds to the footsteps of its bearer.
 *
 * Skips cleanly when the DB is unreachable (same convention as
 * FactionServiceTest).
 */
class EffectServiceTest extends TestCase
{
    use LegacyBootstrapTrait;

    private EffectService $service;

    protected function setUp(): void
    {
        $this->bootstrapLegacyOrSkip('effects');
        EffectService::clearCache();
        $this->service = new EffectService();
    }

    public function testDistanceExemptionsDependOnWeaponAndComponent(): void
    {
        $actor = new \Tests\Action\Mock\PlayerMock();
        $actor->effects = ['position_allongee' => 1];
        $actor->emplacements = (object) ['main1' => (object) ['data' => (object) ['subtype' => 'tir']]];

        self::assertSame(0, \App\Action\Condition\DistanceComputeCondition::distanceMalusForActor(4, $actor));
        self::assertFalse($this->service->removesDistanceMalus($actor->getEffects(), 'tir', 'dmg'));

        $actor->emplacements->main1->data->subtype = 'jet';
        self::assertSame(5, \App\Action\Condition\DistanceComputeCondition::distanceMalusForActor(4, $actor));

        $effect = new \App\Entity\Effect('distance_test');
        $effect->setRemoveMalusDistance(['tir' => ['dmg'], 'jet' => ['touche', 'dmg', 'inconnu']]);
        $service = $this->createPartialMock(EffectService::class, ['getEffectByName']);
        $service->method('getEffectByName')->willReturn($effect);

        self::assertFalse($service->removesDistanceMalus($actor->getEffects(), 'tir', 'touche'));
        self::assertTrue($service->removesDistanceMalus($actor->getEffects(), 'tir', 'dmg'));
        self::assertTrue($service->removesDistanceMalus($actor->getEffects(), 'jet', 'touche'));
        self::assertTrue($service->removesDistanceMalus($actor->getEffects(), 'jet', 'dmg'));
        self::assertSame(['tir' => ['dmg'], 'jet' => ['touche', 'dmg']], $effect->getRemoveMalusDistance());
    }

    public function testTheCatalogIsTheExistenceValidator(): void
    {
        $this->assertTrue($this->service->exists('feu'));
        $this->assertFalse($this->service->exists('effet_inconnu'));

        $this->assertSame('ra-small-fire', $this->service->getIcon('feu'));
        $this->assertSame(EffectService::FALLBACK_ICON, $this->service->getIcon('effet_inconnu'));
    }

    public function testTheFiveCombatStancesAreHidden(): void
    {
        $this->assertEqualsCanonicalizing(
            ['parade', 'dissipation', 'dedoublement', 'cle_de_bras', 'pas_de_cote'],
            $this->service->getHiddenNames()
        );
        $this->assertTrue($this->service->isHidden('parade'));
        $this->assertFalse($this->service->isHidden('feu'));
    }

    public function testCaracModifierMapsMatchTheOldConstants(): void
    {
        $mods = $this->service->getCaracMods();
        $this->assertSame(['e' => -1], $mods['feu']);
        $this->assertSame(['mvt' => -1], $mods['eau']);
        $this->assertSame(['mvt' => -1], $mods['styx']);
        $this->assertSame(['p' => -1], $mods['aveuglement']);
        $this->assertSame(['p' => 1], $mods['acuite_visuelle']);
    }

    public function testTheElementalCycleInverseIsComputed(): void
    {
        // Le cycle : eau→feu→diamant→ronce→boue→eau. Des listes — un
        // effet peut en annuler plusieurs.
        $this->assertSame(['feu'], $this->service->getControlledEffects('eau'));
        $this->assertSame(['eau'], $this->service->getControllersOf('feu'));
        $this->assertSame(['boue'], $this->service->getControllersOf('eau'));
        $this->assertSame([], $this->service->getControlledEffects('poison'));
        $this->assertSame([], $this->service->getControllersOf('poison'));
    }

    public function testCombatAndTurnBehaviorsMatchTheOldHardcodedRules(): void
    {
        $carry = static function (string $name, int $value = 1): \App\Entity\PlayerEffect {
            $entry = new \App\Entity\PlayerEffect();
            $entry->setName($name);
            $entry->setValue($value);
            return $entry;
        };

        // Jets : ex-dexterite/maladresse (attaque), protection/vulnerabilite (défense).
        $mods = $this->service->modifierContributions([$carry('dexterite', 2), $carry('maladresse', 1)], 'getRollAttackMod');
        $this->assertSame(2, $mods['pos']);
        $this->assertSame(1, $mods['neg']);
        $this->assertSame(['Dextérité'], $mods['posLabels']);

        $mods = $this->service->modifierContributions([$carry('protection', 3)], 'getRollDefenseMod');
        $this->assertSame(3, $mods['pos']);

        // Dégâts : ex-agressivite/faiblesse, fragilite/armure, encaisse ×0.75.
        $mods = $this->service->modifierContributions([$carry('agressivite', 2)], 'getDamageDealtMod');
        $this->assertSame(2, $mods['pos']);
        $mods = $this->service->modifierContributions([$carry('armure', 2)], 'getDamageTakenMod');
        $this->assertSame(2, $mods['neg']);
        $this->assertSame(0.75, $this->service->damageTakenFactor([$carry('encaisse')]));
        $this->assertSame(1.0, $this->service->damageTakenFactor([$carry('feu')]));

        // Poussées : ex-renforcement / stabilite / instabilite.
        $this->assertSame(1, $this->service->modifierContributions([$carry('renforcement')], 'getPushAttackMod')['pos']);
        $this->assertSame(1, $this->service->modifierContributions([$carry('instabilite')], 'getPushDefenseMod')['neg']);

        // Tour : poison bloque la récup PV, poison_magique la récup PM,
        // regeneration régénère, ralentissement retire du Mvt.
        $blockers = $this->service->turnEffects([$carry('poison'), $carry('regeneration')], 'block_recovery', 'pv');
        $this->assertCount(1, $blockers);
        $this->assertSame('poison', $blockers[0]->getName());
        $this->assertSame([], $this->service->turnEffects([$carry('poison')], 'block_recovery', 'pm'));
        $this->assertCount(1, $this->service->turnEffects([$carry('regeneration')], 'turn_regen'));
        $this->assertCount(1, $this->service->turnEffects([$carry('ralentissement')], 'turn_mvt_malus'));
    }

    /** The player's text shows the combat modifiers at the carried intensity. */
    public function testTheDescriptionSpellsTheCombatModifiers(): void
    {
        $this->assertStringContainsString('jet d\'attaque −2', $this->service->describe('maladresse', 2));
        $this->assertStringContainsString('jet de défense +3', $this->service->describe('protection', 3));
        $this->assertStringContainsString('dégâts subis ×0.75', $this->service->describe('encaisse'));
    }

    public function testStancesFlightCostAndTradingBehaviors(): void
    {
        $carry = static function (string $name, int $value = 1): \App\Entity\PlayerEffect {
            $entry = new \App\Entity\PlayerEffect();
            $entry->setName($name);
            $entry->setValue($value);
            return $entry;
        };

        // Les cinq postures historiques, à l'identique de DodgeCondition.
        $stances = $this->service->carriedStances([$carry('parade'), $carry('feu'), $carry('pas_de_cote')]);
        $this->assertSame(['parade', 'pas_de_cote'], array_map(fn ($e) => $e->getName(), $stances));

        $parade = $this->service->getEffectByName('parade');
        $this->assertSame('any', $parade->getDodgeScope());
        $this->assertSame('melee', $parade->getDodgeAttackerWeapon());
        $this->assertSame('melee', $parade->getDodgeDefenderWeapon());
        $this->assertSame('', $parade->getDodgeReaction());

        $this->assertSame('spell', $this->service->getEffectByName('dissipation')->getDodgeScope());
        $this->assertSame('delete_double', $this->service->getEffectByName('dedoublement')->getDodgeReaction());
        $cle = $this->service->getEffectByName('cle_de_bras');
        $this->assertSame('poing', $cle->getDodgeDefenderWeapon());
        $this->assertSame('immobilize_attacker', $cle->getDodgeReaction());
        $pas = $this->service->getEffectByName('pas_de_cote');
        $this->assertSame('distance', $pas->getDodgeScope());
        $this->assertSame('step_aside', $pas->getDodgeReaction());

        // Vol, multiplicateur de coût (×(valeur+1)), blocage échanges.
        $this->assertTrue($this->service->grantsFlight([$carry('vol')]));
        $this->assertFalse($this->service->grantsFlight([$carry('feu')]));
        $this->assertSame(3, $this->service->costMultiplier([$carry('imposture', 2)]));
        $this->assertSame(1, $this->service->costMultiplier([$carry('feu')]));
        $this->assertSame('adrenaline', $this->service->tradingBlocker([$carry('adrenaline')])?->getName());
        $this->assertNull($this->service->tradingBlocker([$carry('feu')]));
    }

    /** Mud on the walker makes the footstep last a turn longer; fire adds nothing. */
    public function testWhatTheCarriedEffectsAddToAFootstep(): void
    {
        $carry = static function (string $name): \App\Entity\PlayerEffect {
            $entry = new \App\Entity\PlayerEffect();
            $entry->setName($name);
            return $entry;
        };

        $this->assertSame(1, $this->service->markTurns([$carry('feu'), $carry('boue')]));
        $this->assertSame(0, $this->service->markTurns([$carry('feu')]));
        $this->assertSame(0, $this->service->markTurns([]));
        $this->assertContains('feu', $this->service->getEffectNames());
    }
}
