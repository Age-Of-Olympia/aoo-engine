<?php

namespace App\Cooking;

/**
 * One line of `cooking_rules`: which pots it fits, and the dish they give.
 * The dish has the flavour of the pot when the rule asks for exactly one.
 *
 * @phpstan-import-type Ingredient from CookingCatalog
 */
final readonly class MixRule
{
    /**
     * @param list<string> $needs ingredient kinds that must be in the pot
     * @param list<string> $refuses ingredient kinds that must not
     * @param int $atLeast ingredients of the first needed kind
     * @param ?string $dishKind null: the mix is refused
     */
    public function __construct(
        public string $name,
        public array $needs,
        public array $refuses,
        public ?FlavourCount $flavours,
        public int $atLeast,
        public ?string $dishKind,
        public StrengthSource $strengthFrom,
        public int $strength,
        public int $perfectChance,
        public string $note,
    ) {
    }

    /** @param list<Ingredient> $pot one entry per ingredient put in */
    public function fits(array $pot): bool
    {
        $kinds = array_column($pot, 'kind');

        return array_diff($this->needs, $kinds) === []
            && array_intersect($this->refuses, $kinds) === []
            && ($this->needs === [] || count(array_keys($kinds, $this->needs[0], true)) >= $this->atLeast)
            && ($this->flavours === null || $this->flavours === FlavourCount::of(count(self::flavoursOf($pot))));
    }

    /** @param list<Ingredient> $pot */
    public function flavourOf(array $pot): string
    {
        return $this->flavours === FlavourCount::One ? self::flavoursOf($pot)[0] : '';
    }

    /** @param list<Ingredient> $pot */
    public function strengthOf(array $pot): int
    {
        return match ($this->strengthFrom) {
            StrengthSource::Strength => (int) array_sum(array_column($pot, 'strength')),
            StrengthSource::Food => (int) array_sum(array_column($pot, 'food')),
            StrengthSource::Fixed => $this->strength,
        };
    }

    /**
     * @param list<Ingredient> $pot
     * @return list<string> each flavour once
     */
    public static function flavoursOf(array $pot): array
    {
        return array_values(array_unique(array_filter(array_column($pot, 'flavour'), static fn (?string $flavour): bool => $flavour !== null)));
    }
}
