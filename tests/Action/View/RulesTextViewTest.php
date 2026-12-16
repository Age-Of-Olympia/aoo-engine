<?php

namespace Tests\Action\View;

use App\Entity\Effect;
use App\Service\EffectService;
use App\View\Action\RulesTextView;
use Tests\Tutorial\Mock\SuiteDbTransactionTestCase;

class RulesTextViewTest extends SuiteDbTransactionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $effects = new EffectService();
        $effects->save($this->effect('term_test', "Coup d'essai", 'Pour "voir".', -1));
        $effects->save($this->effect('term_bare', 'Sans texte', ''));

        $fixed = $this->effect('term_fixed', 'Carapace', 'Absorbe une partie des dégâts.');
        $fixed->setDamageTakenFactor(0.75);
        $effects->save($fixed);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // The rolled back effects are still in the static catalog.
        EffectService::clearCache();
    }

    public function testAnEffectWithItsValueGetsItsDescription(): void
    {
        $term = '<span flow="up" tooltip="Pour &quot;voir&quot;. Par point : jet de défense −1.">Coup d&#039;essai</span>';

        self::assertSame("{$term}(X/3) où X…", $this->render("Coup d'essai(X/3) où X…"));
        self::assertSame("{$term} (x2), {$term}(+1)", $this->render("Coup d'essai (x2), Coup d'essai(+1)"));
    }

    public function testAFixedFactorIsNotGivenPerPoint(): void
    {
        self::assertSame(
            '<span flow="up" tooltip="Absorbe une partie des dégâts.">Carapace</span>(0)',
            $this->render('Carapace(0)')
        );
    }

    public function testATermThatIsNotAnEffectNeedsNoValue(): void
    {
        foreach (['Avantage', 'Jet pur', 'Jet de FM pur', 'Dommages Mentaux', 'Poussée'] as $term) {
            self::assertMatchesRegularExpression(
                '/^<span flow="up" tooltip="[^"]+">' . $term . '<\/span>\. Suite$/u',
                $this->render($term . '. Suite')
            );
        }
    }

    public function testAnythingElseIsOnlyEscaped(): void
    {
        foreach ([
            "Un Coup d'essai sans valeur" => 'Un Coup d&#039;essai sans valeur',
            "ÉCoup d'essai(x1)" => 'ÉCoup d&#039;essai(x1)',
            'Sans texte(x1)' => 'Sans texte(x1)',
            '<b>Désavantage</b>' => '&lt;b&gt;Désavantage&lt;/b&gt;',
            'résister aux Poussées' => 'résister aux Poussées',
            '' => '',
        ] as $text => $html) {
            self::assertSame($html, $this->render($text));
        }
    }

    private function render(string $text): string
    {
        return (new RulesTextView())->render($text);
    }

    private function effect(string $name, string $label, string $description, int $rollDefenseMod = 0): Effect
    {
        $effect = new Effect($name);
        $effect->setLabel($label);
        $effect->setDescription($description);
        $effect->setRollDefenseMod($rollDefenseMod);

        return $effect;
    }
}
