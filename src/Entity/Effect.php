<?php
namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * One entry of the effect catalog (formerly the EFFECTS_RA_FONT,
 * EFFECTS_HIDDEN, EFFECTS_TXT, ELE_DEBUFFS/ELE_BUFFS and ELE_CONTROLS
 * constants).
 *
 * This is the DEFINITION of an effect; the per-player state stays in
 * players_effects ({@see PlayerEffect}), whose `name` references
 * effects.name.
 */
#[ORM\Entity]
#[ORM\Table(name: "effects")]
class Effect
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: "integer")]
    private ?int $id = null;

    /**
     * Lowercase key stored in players_effects.name and in action
     * parameters ('feu', 'parade'…) — the join key. NOT the display
     * name; see $label.
     */
    #[ORM\Column(type: "string", length: 100, unique: true)]
    private string $name;

    /** Display name ("Clé de bras", "Feu"…). */
    #[ORM\Column(type: "string", length: 100, options: ["default" => ""])]
    private string $label = '';

    /** Rule text shown in the wiki / tooltips. */
    #[ORM\Column(type: "text", nullable: true)]
    private ?string $description = null;

    /**
     * Sentence shown when the effect lands, with {cible}, {acteur} and
     * {effet} placeholders. Empty = the generic "L'effet X est appliqué…".
     */
    #[ORM\Column(type: "string", length: 255, options: ["default" => ""], name: "apply_text")]
    private string $applyText = '';

    /**
     * Spendable caracs (PV, PM, A, Mvt) taken from the pool each time the
     * effect lands, {"pv": -10}, × the intensity — a wound, not a ceiling.
     * The legacy pv_on_apply column was folded into it and is no longer read.
     */
    #[ORM\Column(type: "json", nullable: true, name: "loss_mods")]
    private ?array $lossMods = null;

    /** Catalogue icon class ('ra-small-fire'…). */
    #[ORM\Column(type: "string", length: 50, options: ["default" => "ra-fairy-wand"])]
    private string $icon = 'ra-fairy-wand';

    /**
     * Ephemeral combat stance (parade, leurre…) : purged at new turn or
     * on use, never listed on the character sheets.
     */
    #[ORM\Column(type: "boolean", options: ["default" => false])]
    private bool $hidden = false;

    /**
     * Caracs moved while the effect lasts: {"e": -1, "f": 2}, each entry
     * multiplied by the effect's value. The legacy buff_carac / debuff_carac
     * columns were folded into it by migration and are no longer read.
     */
    #[ORM\Column(type: "json", nullable: true, name: "carac_mods")]
    private ?array $caracMods = null;

    /**
     * Cancellation list: applying THIS effect removes each controlled
     * effect from the target, and a target already carrying one of this
     * effect's controllers cancels both (eau éteint feu…). The inverse
     * map the old ELE_IS_CONTROLED constant hand-maintained is computed
     * ({@see \App\Service\EffectService::getControllersOf}).
     *
     * @var Collection<int, EffectControl>
     */
    #[ORM\OneToMany(targetEntity: EffectControl::class, mappedBy: "effect", cascade: ["persist", "remove"], orphanRemoval: true)]
    #[ORM\OrderBy(["position" => "ASC"])]
    private Collection $controls;

    /**
     * Modificateurs de combat, multipliés par la VALEUR portée
     * (players_effects.value) : dexterite(+2) ajoute 2 au jet d'attaque.
     * -1, 0 ou +1.
     */
    #[ORM\Column(type: "smallint", options: ["default" => 0], name: "roll_attack_mod")]
    private int $rollAttackMod = 0;

    #[ORM\Column(type: "smallint", options: ["default" => 0], name: "roll_defense_mod")]
    private int $rollDefenseMod = 0;

    #[ORM\Column(type: "smallint", options: ["default" => 0], name: "damage_dealt_mod")]
    private int $damageDealtMod = 0;

    #[ORM\Column(type: "smallint", options: ["default" => 0], name: "damage_taken_mod")]
    private int $damageTakenMod = 0;

    #[ORM\Column(type: "smallint", options: ["default" => 0], name: "push_attack_mod")]
    private int $pushAttackMod = 0;

    #[ORM\Column(type: "smallint", options: ["default" => 0], name: "push_defense_mod")]
    private int $pushDefenseMod = 0;

    /** Facteur sur les dégâts subis (encaisse : 0.75) — 1 = neutre. */
    #[ORM\Column(type: "float", options: ["default" => 1], name: "damage_taken_factor")]
    private float $damageTakenFactor = 1.0;

    #[ORM\Column(type: "boolean", options: ["default" => false], name: "absorbs_damage")]
    private bool $absorbsDamage = false;

    #[ORM\Column(type: "boolean", options: ["default" => false], name: "survives_lethal_hits")]
    private bool $survivesLethalHits = false;

    #[ORM\Column(type: "boolean", options: ["default" => false], name: "intercepts_attacks")]
    private bool $interceptsAttacks = false;

    /**
     * Carac dont la récupération est bloquée au nouveau tour ('pv' pour
     * le poison, 'pm' pour le poison magique, 'all' pour les deux) —
     * les blocages simples expirent au déclenchement ; 'all' reste actif
     * jusqu'à l'expiration normale de l'effet. '' = aucun blocage.
     */
    #[ORM\Column(type: "string", length: 4, options: ["default" => ""], name: "block_recovery")]
    private string $blockRecovery = '';

    /** Régénération : la récup PV du tour gagne +RM, l'effet expire. */
    #[ORM\Column(type: "boolean", options: ["default" => false], name: "turn_regen")]
    private bool $turnRegen = false;

    /** Au nouveau tour, retire sa valeur en mouvements (ralentissement). */
    #[ORM\Column(type: "boolean", options: ["default" => false], name: "turn_mvt_malus")]
    private bool $turnMvtMalus = false;

    /** Pool reduced at the turn boundary by the carried effect's value. */
    #[ORM\Column(type: "string", length: 4, options: ["default" => ""], name: "turn_loss_carac")]
    private string $turnLossCarac = '';

    #[ORM\Column(type: "string", length: 100, options: ["default" => "{}"], name: "remove_malus_distance")]
    private string $removeMalusDistance = '{}';

    /**
     * Posture de défense : portée d'annulation d'une attaque subie —
     * '' (pas une posture), 'spell', 'physical', 'distance' ou 'any'. La posture
     * est CONSOMMÉE quand elle se déclenche.
     */
    #[ORM\Column(type: "string", length: 10, options: ["default" => ""], name: "dodge_scope")]
    private string $dodgeScope = '';

    /** Arme exigée chez l'attaquant ('' ou 'melee'). */
    #[ORM\Column(type: "string", length: 10, options: ["default" => ""], name: "dodge_attacker_weapon")]
    private string $dodgeAttackerWeapon = '';

    /** Arme exigée chez le défenseur ('', 'melee' ou 'poing'). */
    #[ORM\Column(type: "string", length: 10, options: ["default" => ""], name: "dodge_defender_weapon")]
    private string $dodgeDefenderWeapon = '';

    /**
     * Effet de bord au déclenchement : '', 'immobilize_attacker'
     * (Mvt de l'attaquant à zéro), 'step_aside' (le défenseur se
     * décale d'une case libre), 'delete_double' (efface le double).
     */
    #[ORM\Column(type: "string", length: 20, options: ["default" => ""], name: "dodge_reaction")]
    private string $dodgeReaction = '';

    /** Gabarit du message ({attacker}/{defender}), suffixé du nom + icône. */
    #[ORM\Column(type: "string", length: 255, options: ["default" => ""], name: "dodge_message")]
    private string $dodgeMessage = '';

    /** Vol : traverse les obstacles au déplacement (go.php). */
    #[ORM\Column(type: "boolean", options: ["default" => false], name: "grants_flight")]
    private bool $grantsFlight = false;

    /**
     * Multiplie les coûts des actions qui le déclarent (clé de coût
     * historique « imposture ») : coût × (valeur portée + 1).
     */
    #[ORM\Column(type: "boolean", options: ["default" => false], name: "cost_multiplier")]
    private bool $costMultiplier = false;

    /**
     * Bloque le marchand et les écoles de guerre, des deux côtés
     * (ex-adrénaline). Le cron d'intérêts bancaires reste keyé sur le
     * nom « adrenaline » en attendant sa refonte.
     */
    #[ORM\Column(type: "boolean", options: ["default" => false], name: "blocks_trading")]
    private bool $blocksTrading = false;

    /**
     * À la re-pose d'un effet EMPILABLE, rafraîchit aussi la durée
     * (ex-cas particulier imposture de PlayerEffectService).
     */
    #[ORM\Column(type: "boolean", options: ["default" => false], name: "stack_refresh_duration")]
    private bool $stackRefreshDuration = false;

    /**
     * Turns this effect adds to the footsteps of whoever carries it:
     * mud makes a trace last longer (go.php).
     */
    #[ORM\Column(type: "integer", options: ["default" => 0], name: "mark_turns")]
    private int $markTurns = 0;

    /** Fall damage of whoever carries it, in % (Léger: 50); null = unchanged. */
    #[ORM\Column(type: "smallint", nullable: true, name: "fall_damage_pct")]
    private ?int $fallDamagePct = null;

    /**
     * Un élément au sol portant cet effet laisse-t-il construire et
     * aménager sa case ? Faux par défaut (feu, lave, ronce… rendent la
     * case inconstructible) ; vrai pour les salissures qui ne gênent
     * pas le chantier (sang, boue).
     */
    #[ORM\Column(type: "boolean", options: ["default" => false], name: "buildable_over")]
    private bool $buildableOver = false;

    public function __construct(string $name)
    {
        $this->name = strtolower($name);
        $this->controls = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = strtolower($name);
    }

    public function getLabel(): string
    {
        return $this->label !== '' ? $this->label : ucfirst(strtr($this->name, '_', ' '));
    }

    public function setLabel(string $label): void
    {
        $this->label = $label;
    }

    public function getDescription(): string
    {
        return $this->description ?? '';
    }

    public function setDescription(string $description): void
    {
        $this->description = $description;
    }

    public function getApplyText(): string
    {
        return $this->applyText;
    }

    public function setApplyText(string $text): void
    {
        $this->applyText = $text;
    }

    /** The pools an effect can take from: what has a remaining value. */
    public const SPENDABLE = ['pv', 'pm', 'a', 'mvt'];

    /** @return array<string, int> spendable carac => signed amount × intensity, zeros dropped */
    public function getLossMods(): array
    {
        return array_filter(array_map('intval', $this->lossMods ?? []));
    }

    /** @param array<string, int> $mods */
    public function setLossMods(array $mods): void
    {
        $this->lossMods = array_filter(array_map('intval', array_intersect_key($mods, array_flip(self::SPENDABLE))));
    }

    public function getIcon(): string
    {
        return $this->icon;
    }

    public function setIcon(string $icon): void
    {
        $this->icon = $icon;
    }

    public function isHidden(): bool
    {
        return $this->hidden;
    }

    public function setHidden(bool $hidden): void
    {
        $this->hidden = $hidden;
    }

    /** @return array<string, int> carac => signed multiplier of the value, zeros dropped */
    public function getCaracMods(): array
    {
        return array_filter(array_map('intval', $this->caracMods ?? []));
    }

    /** Whether lowering this carried effect's value weakens an active behavior. */
    public function usesIntensity(): bool
    {
        if ($this->getCaracMods() !== []
            || $this->absorbsDamage()
            || $this->survivesLethalHits()
            || $this->isTurnMvtMalus()
            || $this->getTurnLossCarac() !== ''
            || $this->isCostMultiplier()) {
            return true;
        }

        foreach ([
            'getRollAttackMod', 'getRollDefenseMod', 'getDamageDealtMod',
            'getDamageTakenMod', 'getPushAttackMod', 'getPushDefenseMod',
        ] as $getter) {
            if ($this->{$getter}() !== 0) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, int> $mods */
    public function setCaracMods(array $mods): void
    {
        $this->caracMods = array_filter(array_map('intval', $mods));
    }

    /** @return string[] Names of the effects this one cancels. */
    public function getControlNames(): array
    {
        return array_map(
            static fn (EffectControl $control): string => $control->getName(),
            $this->controls->toArray()
        );
    }

    public function getRollAttackMod(): int
    {
        return $this->rollAttackMod;
    }

    public function setRollAttackMod(int $mod): void
    {
        $this->rollAttackMod = $mod;
    }

    public function getRollDefenseMod(): int
    {
        return $this->rollDefenseMod;
    }

    public function setRollDefenseMod(int $mod): void
    {
        $this->rollDefenseMod = $mod;
    }

    public function getDamageDealtMod(): int
    {
        return $this->damageDealtMod;
    }

    public function setDamageDealtMod(int $mod): void
    {
        $this->damageDealtMod = $mod;
    }

    public function getDamageTakenMod(): int
    {
        return $this->damageTakenMod;
    }

    public function setDamageTakenMod(int $mod): void
    {
        $this->damageTakenMod = $mod;
    }

    public function getPushAttackMod(): int
    {
        return $this->pushAttackMod;
    }

    public function setPushAttackMod(int $mod): void
    {
        $this->pushAttackMod = $mod;
    }

    public function getPushDefenseMod(): int
    {
        return $this->pushDefenseMod;
    }

    public function setPushDefenseMod(int $mod): void
    {
        $this->pushDefenseMod = $mod;
    }

    public function interceptsAttacks(): bool
    {
        return $this->interceptsAttacks;
    }

    public function setInterceptsAttacks(bool $enabled): void
    {
        $this->interceptsAttacks = $enabled;
    }

    public function survivesLethalHits(): bool
    {
        return $this->survivesLethalHits;
    }

    public function setSurvivesLethalHits(bool $enabled): void
    {
        $this->survivesLethalHits = $enabled;
    }

    public function absorbsDamage(): bool
    {
        return $this->absorbsDamage;
    }

    public function setAbsorbsDamage(bool $absorbs): void
    {
        $this->absorbsDamage = $absorbs;
    }

    public function getDamageTakenFactor(): float
    {
        return $this->damageTakenFactor;
    }

    public function setDamageTakenFactor(float $factor): void
    {
        $this->damageTakenFactor = $factor;
    }

    public function getBlockRecovery(): string
    {
        return $this->blockRecovery;
    }

    public function setBlockRecovery(string $carac): void
    {
        $this->blockRecovery = in_array($carac, ['pv', 'pm', 'all'], true) ? $carac : '';
    }

    public function isTurnRegen(): bool
    {
        return $this->turnRegen;
    }

    public function setTurnRegen(bool $turnRegen): void
    {
        $this->turnRegen = $turnRegen;
    }

    public function isTurnMvtMalus(): bool
    {
        return $this->turnMvtMalus;
    }

    public function setTurnMvtMalus(bool $turnMvtMalus): void
    {
        $this->turnMvtMalus = $turnMvtMalus;
    }

    public function getTurnLossCarac(): string
    {
        return $this->turnLossCarac;
    }

    public function setTurnLossCarac(string $carac): void
    {
        $this->turnLossCarac = in_array($carac, ['pv', 'pm'], true) ? $carac : '';
    }

    /** @return array<string, list<string>> */
    public function getRemoveMalusDistance(): array
    {
        return self::normalizeDistanceExemptions(json_decode($this->removeMalusDistance, true));
    }

    public function setRemoveMalusDistance(mixed $exemptions): void
    {
        $this->removeMalusDistance = json_encode((object) self::normalizeDistanceExemptions($exemptions), JSON_THROW_ON_ERROR);
    }

    /** @return array<string, list<string>> */
    private static function normalizeDistanceExemptions(mixed $exemptions): array
    {
        $result = [];
        foreach (['tir', 'jet'] as $weaponType) {
            $components = is_array($exemptions) ? ($exemptions[$weaponType] ?? null) : null;
            if (!is_array($components)) {
                continue;
            }
            foreach (['touche', 'dmg'] as $component) {
                if (in_array($component, $components, true)) {
                    $result[$weaponType][] = $component;
                }
            }
        }

        return $result;
    }

    public function getDodgeScope(): string
    {
        return $this->dodgeScope;
    }

    public function setDodgeScope(string $scope): void
    {
        $this->dodgeScope = in_array($scope, ['spell', 'physical', 'distance', 'any'], true) ? $scope : '';
    }

    public function getDodgeAttackerWeapon(): string
    {
        return $this->dodgeAttackerWeapon;
    }

    public function setDodgeAttackerWeapon(string $weapon): void
    {
        $this->dodgeAttackerWeapon = $weapon === 'melee' ? 'melee' : '';
    }

    public function getDodgeDefenderWeapon(): string
    {
        return $this->dodgeDefenderWeapon;
    }

    public function setDodgeDefenderWeapon(string $weapon): void
    {
        $this->dodgeDefenderWeapon = in_array($weapon, ['melee', 'poing'], true) ? $weapon : '';
    }

    public function getDodgeReaction(): string
    {
        return $this->dodgeReaction;
    }

    public function setDodgeReaction(string $reaction): void
    {
        $this->dodgeReaction = in_array($reaction, ['immobilize_attacker', 'step_aside', 'delete_double'], true)
            ? $reaction : '';
    }

    public function getDodgeMessage(): string
    {
        return $this->dodgeMessage;
    }

    public function setDodgeMessage(string $message): void
    {
        $this->dodgeMessage = $message;
    }

    public function grantsFlight(): bool
    {
        return $this->grantsFlight;
    }

    public function setGrantsFlight(bool $grantsFlight): void
    {
        $this->grantsFlight = $grantsFlight;
    }

    public function isCostMultiplier(): bool
    {
        return $this->costMultiplier;
    }

    public function setCostMultiplier(bool $costMultiplier): void
    {
        $this->costMultiplier = $costMultiplier;
    }

    public function blocksTrading(): bool
    {
        return $this->blocksTrading;
    }

    public function setBlocksTrading(bool $blocksTrading): void
    {
        $this->blocksTrading = $blocksTrading;
    }

    public function isStackRefreshDuration(): bool
    {
        return $this->stackRefreshDuration;
    }

    public function setStackRefreshDuration(bool $stackRefreshDuration): void
    {
        $this->stackRefreshDuration = $stackRefreshDuration;
    }

    public function getFallDamagePct(): ?int
    {
        return $this->fallDamagePct;
    }

    public function setFallDamagePct(?int $fallDamagePct): void
    {
        $this->fallDamagePct = $fallDamagePct === null ? null : max(0, $fallDamagePct);
    }

    public function getMarkTurns(): int
    {
        return $this->markTurns;
    }

    public function setMarkTurns(int $markTurns): void
    {
        $this->markTurns = max(0, $markTurns);
    }

    public function isBuildableOver(): bool
    {
        return $this->buildableOver;
    }

    public function setBuildableOver(bool $buildableOver): void
    {
        $this->buildableOver = $buildableOver;
    }
}
