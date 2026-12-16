<?php

namespace App\View\Action;

use App\Service\EffectService;
use App\Trait\EscapesHtmlTrait;

/**
 * The rules text of an action or a passive ("Jet pur. Vulnérabilité(X/3) où
 * X est…") with the meaning of each technical term on hover.
 */
final class RulesTextView
{
    use EscapesHtmlTrait;

    private const MENTAL_DAMAGE = 'La cible perd des PM. S\'il ne lui en reste pas assez, elle perd en PV la moitié de ce qui manque.';
    private const PURE_ROLL = 'Un jet de dés seul, sans les Malus ni les effets en cours, pour vous comme pour la cible.';

    /** Terms that are not effects, as the texts spell them. */
    private const TERMS = [
        'Avantage' => 'Vous lancez les dés deux fois et gardez le meilleur résultat.',
        'Jet pur' => self::PURE_ROLL,
        'Jet de FM pur' => self::PURE_ROLL,
        'Essoufflement' => 'Inflige à la cible 1 à 3 Malus, plus la valeur entre parenthèses. Chaque Malus réduit son jet de défense de 1.',
        'Drain' => 'Vous récupérez en PV un tiers des dégâts infligés.',
        'Siphon' => 'Vous récupérez en PM un tiers des dégâts infligés.',
        'Dommages mentaux' => self::MENTAL_DAMAGE,
        'Dommages Mentaux' => self::MENTAL_DAMAGE,
        'Soin' => 'Rend des PV à la cible.',
        'Restauration' => 'Retire des Malus à la cible.',
        'Poussée' => 'Réussit si votre F atteint la résistance de la cible : E + 4 ou Agi (la meilleure des deux), plus 1 par tranche de 10 PV restants. La case d\'arrivée doit être libre.',
    ];

    /** @var array<string, string>|null escaped effect label => description */
    private ?array $effectDescriptions = null;

    public function __construct(private readonly EffectService $effects = new EffectService())
    {
    }

    /** $text is plain text: it comes out escaped. */
    public function render(string $text): string
    {
        $effects = $this->effectDescriptions ??= $this->loadEffectDescriptions();
        // An effect needs its value in brackets: the label alone can be an ordinary word (Feu, Vol).
        $patterns = [self::anyOf(self::TERMS) . '(?!\p{L})'];
        if ($effects !== []) {
            $patterns[] = self::anyOf($effects) . '(?=\s?\()';
        }
        $meanings = self::TERMS + $effects;

        return (string) preg_replace_callback(
            '/(?<!\p{L})(?:' . implode('|', $patterns) . ')/u',
            fn (array $match): string => '<span flow="up" tooltip="' . $this->esc($meanings[$match[0]]) . '">' . $match[0] . '</span>',
            $this->esc($text)
        );
    }

    /** @param array<string, string> $meanings */
    private static function anyOf(array $meanings): string
    {
        return '(?:' . implode('|', array_map(static fn (string $term): string => preg_quote($term, '/'), array_keys($meanings))) . ')';
    }

    /** @return array<string, string> */
    private function loadEffectDescriptions(): array
    {
        $descriptions = [];
        foreach ($this->effects->getAllEffects() as $effect) {
            // A damage factor is fixed: the value in brackets does not change it.
            $perPoint = $effect->getDamageTakenFactor() === 1.0 ? $this->effects->describe($effect->getName()) : '';
            $description = trim($effect->getDescription() . ($perPoint !== '' ? " Par point : {$perPoint}." : ''));
            if ($description !== '') {
                $descriptions[$this->esc($effect->getLabel())] = $description;
            }
        }

        return $descriptions;
    }
}
