<?php

namespace App\Service;

use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Entity\Effect;
use App\Factory\EntityManagerFactory;
use RuntimeException;

/**
 * Single gateway to effect definitions, now stored in the DB (effects,
 * effect_controls) instead of the EFFECTS_* / ELE_* constants of
 * config/constants.php.
 *
 * The catalog is tiny (~60 rows) and consulted on hot paths (caracs
 * loading, every icon render), so it is loaded whole once per request.
 * The player-state side stays in {@see PlayerEffectService}.
 */
class EffectService
{
    /** Icon shown for a name the catalog does not know. */
    public const FALLBACK_ICON = 'ra-fairy-wand';

    /** admin_settings key: effect a real player receives on death, empty for none. */
    public const SETTING_DEATH_EFFECT = 'death_effect';

    /** Whether the configured death effect loses one intensity per turn. */
    public const SETTING_DEATH_EFFECT_DEGRESSIVE = 'death_effect_degressive';

    /** @var array<string, Effect>|null Per-request catalog, keyed by name. */
    private static ?array $catalog = null;

    /**
     * EM résolu paresseusement : la construction du service doit rester
     * possible sans base (tests unitaires — même contrat de dégradation
     * qu'OptionCatalog), et les instructions d'action l'instancient en
     * plein combat.
     */
    private function entityManager(): \Doctrine\ORM\EntityManager
    {
        return EntityManagerFactory::getEntityManager();
    }

    /** @return array<string, Effect> The whole catalog, keyed by lowercase name. */
    private function catalog(): array
    {
        if (self::$catalog === null) {
            try {
                /* One block, controls included. The static catalog outlives
                 * EntityManager clears (every fixture test starts with one):
                 * a lazy collection initialized AFTER such a clear enters
                 * the identity map MANAGED while its parent stays detached,
                 * and the next flush dies on the "new" entity it finds
                 * through EffectControl#effect. Fetch-joined, parent and
                 * controls detach together. */
                $effects = $this->entityManager()->createQuery(
                    'SELECT e, c FROM ' . Effect::class . ' e LEFT JOIN e.controls c ORDER BY e.id ASC'
                )->getResult();
            } catch (\Throwable) {
                // Base indisponible (bootstrap de tests unitaires) : catalogue
                // vide, NON mis en cache pour ne pas empoisonner une lecture
                // ultérieure avec base.
                return [];
            }

            self::$catalog = [];
            foreach ($effects as $effect) {
                self::$catalog[$effect->getName()] = $effect;
            }
        }

        return self::$catalog;
    }

    public function getEffectByName(string $name): ?Effect
    {
        return $this->catalog()[strtolower($name)] ?? null;
    }

    /**
     * Whether the catalog knows this name — the existence check that
     * gated every effect write when EFFECTS_RA_FONT was the master list.
     */
    public function exists(string $name): bool
    {
        return $this->getEffectByName($name) !== null;
    }

    /**
     * Un élément au sol de ce nom laisse-t-il construire et aménager sa
     * case ? Un nom hors catalogue bloque (prudence : on ne bâtit pas
     * sur l'inconnu).
     */
    public function isBuildableOver(string $name): bool
    {
        return $this->getEffectByName($name)?->isBuildableOver() ?? false;
    }

    /** @param iterable<\App\Entity\PlayerEffect> $carried */
    public static function findCarriedEffect(iterable $carried, string $name): ?\App\Entity\PlayerEffect
    {
        foreach ($carried as $effect) {
            if ($effect->getName() === $name) {
                return $effect;
            }
        }
        return null;
    }

    public function getIcon(string $name): string
    {
        $effect = $this->getEffectByName($name);

        return $effect ? $effect->getIcon() : self::FALLBACK_ICON;
    }

    public function getLabel(string $name): string
    {
        $effect = $this->getEffectByName($name);

        return $effect ? $effect->getLabel() : ucfirst(strtr($name, '_', ' '));
    }

    public function isHidden(string $name): bool
    {
        $effect = $this->getEffectByName($name);

        return $effect !== null && $effect->isHidden();
    }

    /** @return string[] Names of the ephemeral stances (ex-EFFECTS_HIDDEN). */
    public function getHiddenNames(): array
    {
        return array_keys(array_filter(
            $this->catalog(),
            static fn (Effect $effect): bool => $effect->isHidden()
        ));
    }

    /** @return array<string, int> what the effect takes from the pools on landing, at this intensity */
    public function lossesOf(string $name, int $value = 1): array
    {
        $effect = $this->catalog()[$name] ?? null;
        if ($effect === null) {
            return [];
        }

        return array_map(static fn (int $n): int => $n * max(1, $value), $effect->getLossMods());
    }

    /**
     * The line shown when the effect lands on $receiverName: the effect's
     * own sentence ({cible}, {acteur}, {effet}) or the generic one, with
     * value, duration and PV change. $duration in turns (0 = until next
     * turn, negative = no end).
     * @param array<string,int>|null $losses variations réellement appliquées
     */
    public function landingMessage(string $name, string $receiverName, string $actorName, int $duration, int $value = 1, bool $stackable = false, ?array $losses = null): RuleMessage
    {
        $effect = $this->catalog()[$name] ?? null;
        $what = $this->describe($name, $value, losses: $losses);
        $values = [
            'cible' => $receiverName,
            'acteur' => $actorName,
            'effet' => new MessagePart(
                $this->getLabel($name),
                $effect?->getDescription() ?? '',
                $effect?->getIcon() ?? ''
            ),
            'intensite' => ($stackable ? '+' : 'x') . $value,
            'duree' => self::durationText($duration),
            'consequences' => $what === '' ? '' : ', ' . $what,
        ];

        $own = $effect?->getApplyText() ?? '';

        return new RuleMessage(
            trim($own) === ''
                ? 'L\'effet {effet} ({intensite}) est appliqué {duree} à {cible}{consequences}'
                : $own . ' ({intensite}, {duree}{consequences})',
            $values
        );
    }

    /**
     * A carried effect in one line, as plain text for a title attribute:
     * "Vulnérabilité (2) : Diminue votre jet de défense · jet de défense −2".
     */
    public function summary(string $name, ?int $value, ?int $sourcePlayerId = null): string
    {
        if ($sourcePlayerId !== null && $this->getEffectByName($name)?->interceptsAttacks()) {
            $source = EntityManagerFactory::getEntityManager()->getConnection()->fetchOne('SELECT name FROM players WHERE id = ?', [$sourcePlayerId]);
            if ($source) {
                return $this->getLabel($name) . ' (' . $source . ') : ' . $source . ' subira la prochaine attaque avec jet de défense à votre place.';
            }
        }
        $details = array_filter([
            rtrim($this->getEffectByName($name)?->getDescription() ?? '', '.'),
            $this->describe($name, $value ?? 1, false),
        ]);

        return $this->getLabel($name)
            . ($value !== null ? ' (' . $value . ')' : '')
            . ($details !== [] ? ' : ' . implode(' · ', $details) : '');
    }

    /** "pour 3 tours", "jusqu'au prochain tour", "sans limite de durée": a duration in turns, as the player reads it */
    public static function durationText(int $duration): string
    {
        return PlayerEffectService::isInfinite($duration)
            ? 'sans limite de durée'
            : ($duration === 0 ? 'jusqu\'au prochain tour' : 'pour ' . $duration . ' tour' . ($duration > 1 ? 's' : ''));
    }

    /**
     * "Effet Brûlure, pour 2 tours. Vous avez perdu 30 PV. L'effet Colle
     * prend fin." — an effect a step put on (ground element, biome), as the
     * player reads it after the step. A hidden effect says only what it
     * takes and what it cancels; an empty message when nothing.
     *
     * @param list<string> $ended the effects it cancelled (Player::add_effect)
     * @param string $until how long it lasts when not its duration ("jusqu'à la sortie du biome")
     * @param array<string,int>|null $losses variations réellement appliquées
     */
    public function landingNotice(string $name, int $duration, int $value, array $ended, string $until = '', ?array $losses = null): RuleMessage
    {
        return RuleMessage::join([
            new RuleMessage($this->isHidden($name) ? '' : 'Effet {effet}, {duree}.', [
                'effet' => new MessagePart($this->getLabel($name), icon: $this->getIcon($name)),
                'duree' => $until !== '' ? $until : self::durationText($duration),
            ]),
            new RuleMessage(ucfirst($this->tookText($losses ?? $this->lossesOf($name, $value)))),
            $this->endNotice($ended),
        ]);
    }

    /**
     * "Lave : vous avez perdu 30 PV.", "Eau : l'effet Brûlure prend fin.":
     * what a step on $where took, then what it cancelled, without the effect
     * itself (module GroundNotices off).
     *
     * @param list<string> $ended the effects it cancelled (Player::add_effect)
     * @return list<RuleMessage>
     * @param array<string,int>|null $losses variations réellement appliquées
     */
    public function shortNotices(string $name, int $value, array $ended, string $where, ?array $losses = null): array
    {
        $end = $this->endNotice($ended, withIcons: false);
        $notices = [];
        foreach ([new RuleMessage($this->tookText($losses ?? $this->lossesOf($name, $value))), new RuleMessage(lcfirst($end->sentence), $end->values)] as $message) {
            if ($message->sentence !== '') {
                $notices[] = $message->under($where);
            }
        }

        return $notices;
    }

    /**
     * "L'effet Brûlure prend fin.", "Les effets A et B prennent fin.":
     * hidden effects left out; an empty message when none.
     *
     * @param list<string> $ended
     */
    public function endNotice(array $ended, bool $withIcons = true): RuleMessage
    {
        $parts = [];
        foreach (array_unique($ended) as $name) {
            if (!$this->isHidden($name)) {
                $parts['effet' . count($parts)] = new MessagePart($this->getLabel($name), icon: $withIcons ? $this->getIcon($name) : '');
            }
        }
        $names = array_map(static fn (string $placeholder): string => '{' . $placeholder . '}', array_keys($parts));
        $last = array_pop($names);

        return new RuleMessage(match (count($parts)) {
            0 => '',
            1 => 'L\'effet ' . $last . ' prend fin.',
            default => 'Les effets ' . implode(', ', $names) . ' et ' . $last . ' prennent fin.',
        }, $parts);
    }

    /**
     * @param array<string,int> $losses variations réellement appliquées
     */
    private function tookText(array $losses): string
    {
        $moved = ['perdu' => [], 'gagné' => []];
        foreach ($losses as $carac => $n) {
            if ($n !== 0) {
                $moved[$n < 0 ? 'perdu' : 'gagné'][] = abs($n) . ' ' . (CARACS[$carac] ?? strtoupper($carac));
            }
        }

        $clauses = [];
        foreach ($moved as $verb => $parts) {
            if ($parts !== []) {
                $last = array_pop($parts);
                $clauses[] = $verb . ' ' . ($parts === [] ? $last : implode(', ', $parts) . ' et ' . $last);
            }
        }

        return $clauses === [] ? '' : 'vous avez ' . implode(' et ', $clauses) . '.';
    }

    /** Combat modifier getters (each × the carried value), as the player reads them. */
    private const COMBAT_MODS = [
        'getRollAttackMod' => 'jet d\'attaque',
        'getRollDefenseMod' => 'jet de défense',
        'getDamageDealtMod' => 'dégâts infligés',
        'getDamageTakenMod' => 'dégâts subis',
        'getPushAttackMod' => 'poussée',
        'getPushDefenseMod' => 'résistance aux poussées',
    ];

    /**
     * What the effect does to its bearer, in the player's words: the caracs
     * it moves at this intensity, the PV taken on landing and the combat
     * modifiers. "E −3, F +6, PV −10, jet d'attaque −2" — '' when it moves nothing.
     * Without $withLosses, only what lasts as long as the effect (a card).
     * @param array<string,int>|null $losses variations réellement appliquées
     */
    public function describe(string $name, int $value = 1, bool $withLosses = true, ?array $losses = null): string
    {
        $effect = $this->catalog()[$name] ?? null;
        if ($effect === null) {
            return '';
        }

        $parts = [];
        foreach ($effect->getCaracMods() as $carac => $sign) {
            $n = $sign * max(1, $value);
            $label = (CARACS[$carac] ?? strtoupper($carac)) . (in_array($carac, Effect::SPENDABLE, true) ? ' max' : '');
            $parts[] = $label . ' ' . ($n > 0 ? '+' : '−') . abs($n);
        }
        foreach ($withLosses ? ($losses ?? $this->lossesOf($name, $value)) : [] as $carac => $n) {
            $parts[] = (CARACS[$carac] ?? strtoupper($carac)) . ' ' . ($n > 0 ? '+' : '−') . abs($n);
        }
        foreach (self::COMBAT_MODS as $getter => $label) {
            $n = $effect->{$getter}() * max(1, $value);
            if ($n !== 0) {
                $parts[] = $label . ' ' . ($n > 0 ? '+' : '−') . abs($n);
            }
        }
        if ($effect->getDamageTakenFactor() != 1.0) {
            $parts[] = 'dégâts subis ×' . $effect->getDamageTakenFactor();
        }

        if ($effect->survivesLethalHits() && $value > 0) {
            $parts[] = 'survie à la mort ×' . $value;
        }

        if ($effect->absorbsDamage() && $value > 0) {
            $parts[] = 'dégâts finaux −' . $value;
        }

        return implode(', ', $parts);
    }

    /** @return array<string, array<string, int>> effect name => carac => signed multiplier of the value */
    public function getCaracMods(): array
    {
        $map = [];
        foreach ($this->catalog() as $name => $effect) {
            $mods = $effect->getCaracMods();
            if ($mods !== []) {
                $map[$name] = $mods;
            }
        }

        return $map;
    }

    /**
     * Effects this one cancels when applied (ex-ELE_CONTROLS : eau
     * éteint feu… — une liste, certains effets en annulent plusieurs).
     *
     * @return string[]
     */
    public function getControlledEffects(string $name): array
    {
        $effect = $this->getEffectByName($name);

        return $effect ? $effect->getControlNames() : [];
    }

    /**
     * Effects that cancel this one (the inverse the old ELE_IS_CONTROLED
     * constant hand-maintained, now computed).
     *
     * @return string[]
     */
    public function getControllersOf(string $name): array
    {
        $name = strtolower($name);

        $controllers = [];
        foreach ($this->catalog() as $controller => $effect) {
            if (in_array($name, $effect->getControlNames(), true)) {
                $controllers[] = $controller;
            }
        }

        return $controllers;
    }

    /**
     * Contributions d'un modificateur de combat sur des effets PORTÉS
     * (players_effects) : chaque effet contribue valeur × modificateur
     * catalogue. Retourne les sommes positive et négative séparées avec
     * les libellés contributeurs — le détail des jets et des dégâts les
     * affiche de part et d'autre du calcul.
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     * @param string $getter getRollAttackMod | getRollDefenseMod |
     *                       getDamageDealtMod | getDamageTakenMod |
     *                       getPushAttackMod | getPushDefenseMod | absorbsDamage
     * @return array{pos: int, neg: int, posLabels: string[], negLabels: string[]}
     */
    public function modifierContributions(iterable $carried, string $getter): array
    {
        $result = ['pos' => 0, 'neg' => 0, 'posLabels' => [], 'negLabels' => []];

        foreach ($carried as $playerEffect) {
            $effect = $this->getEffectByName($playerEffect->getName());
            if ($effect === null) {
                continue;
            }

            $contribution = $effect->{$getter}() * (int) ($playerEffect->getValue() ?? 1);
            if ($contribution > 0) {
                $result['pos'] += $contribution;
                $result['posLabels'][] = $effect->getLabel();
            } elseif ($contribution < 0) {
                $result['neg'] += -$contribution;
                $result['negLabels'][] = $effect->getLabel();
            }
        }

        return $result;
    }

    /** @param iterable<\App\Entity\PlayerEffect> $carried */
    public function removesDistanceMalus(iterable $carried, string $weaponType, string $component): bool
    {
        foreach ($carried as $playerEffect) {
            $exemptions = $this->getEffectByName($playerEffect->getName())?->getRemoveMalusDistance();
            if (in_array($component, $exemptions[$weaponType] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Facteur cumulé sur les dégâts subis (encaisse : ×0.75) — produit
     * des facteurs des effets portés, 1.0 = neutre.
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     */
    public function damageTakenFactor(iterable $carried): float
    {
        $factor = 1.0;
        foreach ($carried as $playerEffect) {
            $effect = $this->getEffectByName($playerEffect->getName());
            if ($effect !== null) {
                $factor *= $effect->getDamageTakenFactor();
            }
        }

        return $factor;
    }

    /**
     * Parmi des effets portés, ceux dont le comportement de tour matche —
     * blocage de récupération d'une carac, régénération ou malus de
     * mouvement (le moteur de tour les consomme).
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     * @return Effect[]
     */
    public function turnEffects(iterable $carried, string $behavior, string $carac = ''): array
    {
        $matching = [];
        foreach ($carried as $playerEffect) {
            $effect = $this->getEffectByName($playerEffect->getName());
            if ($effect === null) {
                continue;
            }

            $matches = match ($behavior) {
                'block_recovery' => $effect->getBlockRecovery() === $carac || $effect->getBlockRecovery() === 'all',
                'turn_regen' => $effect->isTurnRegen(),
                'turn_mvt_malus' => $effect->isTurnMvtMalus(),
                'turn_loss' => $effect->getTurnLossCarac() === $carac,
                default => false,
            };
            if ($matches) {
                $matching[] = $effect;
            }
        }

        return $matching;
    }

    /**
     * Postures de défense PORTÉES (dodge_scope non vide), dans l'ordre
     * des effets portés — DodgeCondition les déclenche toutes si leurs
     * conditions matchent, comme les branches historiques.
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     * @return Effect[]
     */
    public function carriedStances(iterable $carried): array
    {
        $stances = [];
        foreach ($carried as $playerEffect) {
            $effect = $this->getEffectByName($playerEffect->getName());
            if ($effect !== null && $effect->getDodgeScope() !== '') {
                $stances[] = $effect;
            }
        }

        return $stances;
    }

    /**
     * L'un des effets portés donne-t-il le vol (grants_flight) ?
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     */
    public function grantsFlight(iterable $carried): bool
    {
        foreach ($carried as $playerEffect) {
            $effect = $this->getEffectByName($playerEffect->getName());
            if ($effect !== null && $effect->grantsFlight()) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the carried effects make of a fall's damage: the product of their
     * percentages, 1 when none sets one.
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     */
    public function fallDamageFactor(iterable $carried): float
    {
        $factor = 1.0;
        foreach ($carried as $playerEffect) {
            $pct = $this->getEffectByName($playerEffect->getName())?->getFallDamagePct();
            if ($pct !== null) {
                $factor *= $pct / 100;
            }
        }

        return $factor;
    }

    /**
     * Turns the carried effects add to a footstep — the highest one.
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     */
    public function markTurns(iterable $carried): int
    {
        $turns = 0;
        foreach ($carried as $playerEffect) {
            $turns = max($turns, $this->getEffectByName($playerEffect->getName())?->getMarkTurns() ?? 0);
        }

        return $turns;
    }

    /**
     * Multiplicateur des coûts déclarés « imposture » : 1 + la somme des
     * valeurs portées des effets cost_multiplier (un seul effet porté à
     * la valeur v → ×(v+1), la formule historique).
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     */
    public function costMultiplier(iterable $carried): int
    {
        $multiplier = 1;
        foreach ($carried as $playerEffect) {
            $effect = $this->getEffectByName($playerEffect->getName());
            if ($effect !== null && $effect->isCostMultiplier()) {
                $multiplier += (int) ($playerEffect->getValue() ?? 1);
            }
        }

        return $multiplier;
    }

    /**
     * Premier effet porté qui bloque marchand/écoles (blocks_trading),
     * ou null — son libellé sert au message de refus.
     *
     * @param iterable<\App\Entity\PlayerEffect> $carried
     */
    public function tradingBlocker(iterable $carried): ?Effect
    {
        foreach ($carried as $playerEffect) {
            $effect = $this->getEffectByName($playerEffect->getName());
            if ($effect !== null && $effect->blocksTrading()) {
                return $effect;
            }
        }

        return null;
    }

    /** @return Effect[] The whole catalog, map markers included (admin list). */
    public function getAllEffects(): array
    {
        return array_values($this->catalog());
    }

    /** @return string[] Every name of the catalog. */
    public function getEffectNames(): array
    {
        return array_keys($this->catalog());
    }

    /**
     * Persist a (new or edited) effect and drop the request cache.
     */
    public function save(Effect $effect): void
    {
        $this->entityManager()->persist($effect);
        $this->entityManager()->flush();
        self::clearCache();
        \App\Service\Map\BoardChanges::world();
    }

    /**
     * Replace the list of effects this one cancels (admin edit). Plain SQL
     * delete+insert, same rationale as RaceService::replaceNameLists (name
     * strings without FK identity, sidesteps ORM insert-before-delete
     * collisions on the unique key).
     *
     * @param string[] $controlledNames
     */
    public function replaceControls(Effect $effect, array $controlledNames): void
    {
        $connection = $this->entityManager()->getConnection();
        $names = array_values(array_unique(array_filter(array_map('trim', $controlledNames))));

        $connection->executeStatement('DELETE FROM effect_controls WHERE effect_id = ?', [$effect->getId()]);
        foreach ($names as $position => $name) {
            $connection->executeStatement(
                'INSERT INTO effect_controls (effect_id, name, position) VALUES (?, ?, ?)',
                [$effect->getId(), $name, $position]
            );
        }

        $this->entityManager()->refresh($effect);
        self::clearCache();
    }

    /**
     * Porteurs actuels par effet en une requête (la liste admin l'affiche
     * pour tout le catalogue sans une requête par ligne).
     *
     * @return array<string, int> effect name => carriers
     */
    public function countCarriersByEffectName(): array
    {
        $rows = $this->entityManager()->getConnection()->fetchAllAssociative(
            'SELECT name, COUNT(*) AS carriers FROM players_effects GROUP BY name'
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['name']] = (int) $row['carriers'];
        }

        return $counts;
    }

    /**
     * Personnages (joueurs et PNJ) portant actuellement cet effet — le
     * garde-fou de la suppression.
     */
    public function countPlayersUsingEffect(string $name): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM players_effects WHERE name = ?',
            [strtolower($name)]
        );
    }

    /**
     * Supprime un effet qu'aucun personnage ne porte. players_effects.name
     * étant une colonne texte sans contrainte, supprimer un effet encore
     * porté laisserait des lignes fantômes (icône de repli, aucun
     * comportement) — refusé. Les références dans les paramètres
     * d'actions ne sont pas comptées : le workbench affichera la
     * sentinelle « inconnue ».
     *
     * @throws RuntimeException quand des personnages portent encore l'effet
     */
    public function deleteEffect(Effect $effect): void
    {
        $carriers = $this->countPlayersUsingEffect($effect->getName());
        if ($carriers > 0) {
            throw new RuntimeException(sprintf(
                'L\'effet « %s » est encore porté par %d personnage(s) — attendez son expiration ou retirez-le avant de le supprimer.',
                $effect->getName(),
                $carriers
            ));
        }

        $this->entityManager()->remove($effect);
        $this->entityManager()->flush();
        self::clearCache();
        \App\Service\Map\BoardChanges::world();
    }

    /**
     * Drop the per-request cache (after admin edits or in tests).
     */
    public static function clearCache(): void
    {
        self::$catalog = null;
    }
}
