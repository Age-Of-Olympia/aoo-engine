<?php

namespace App\Action;

/** What a death resolved by the executor did; a view tells it to the player. */
final class DeathReport implements \JsonSerializable
{
    public const KILLED = 'killed';
    public const DESTROYED = 'destroyed';
    public const SUCCUMBED = 'succumbed';

    private const HEADLINES = [
        self::KILLED => 'Vous tuez votre adversaire.',
        self::DESTROYED => 'Vous détruisez la structure.',
        self::SUCCUMBED => 'Vous succombez à vos propres effets.',
    ];

    /**
     * @param list<array{name: string, xp: int, bonus: bool}> $xpGains who earned what from the kill, in sharing order
     * @param ?string $loot what a monster dropped, and where
     */
    public function __construct(
        public readonly string $outcome,
        public readonly int $xpShared = 0,
        public readonly bool $victimInactive = false,
        public readonly array $xpGains = [],
        public readonly ?string $loot = null,
    ) {
    }

    /** What the player reads first: who died. */
    public function headline(): string
    {
        return self::HEADLINES[$this->outcome];
    }

    /** @return array{outcome: string, headline: string, xpShared: int, victimInactive: bool, xpGains: list<array{name: string, xp: int, bonus: bool}>, loot: ?string} */
    public function jsonSerialize(): array
    {
        return ['outcome' => $this->outcome, 'headline' => $this->headline(), 'xpShared' => $this->xpShared, 'victimInactive' => $this->victimInactive, 'xpGains' => $this->xpGains, 'loot' => $this->loot];
    }
}
