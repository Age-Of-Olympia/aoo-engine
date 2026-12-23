<?php
namespace App\Entity;

use App\Interface\ActionInterface;
use App\Service\Action\ActionTypeRegistry;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

#[ORM\Entity]
#[ORM\Table(name: "actions")]
class Action implements ActionInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: "integer")]
    protected ?int $id = null;

    #[ORM\Column(type: "string", length: 50)]
    protected string $icon;

    /** A colour token from {@see \App\View\Action\ActionIconPalette}; null = default. */
    #[ORM\Column(type: "string", length: 20, name: "icon_color", nullable: true)]
    protected ?string $iconColor = null;

    #[ORM\Column(type: "string", length: 50)]
    protected string $name;

    #[ORM\Column(type: "string", length: 50, name: "display_name")]
    protected string $displayName;

    #[ORM\Column(type: "string", length: 150)]
    protected string $text;

    #[ORM\Column(type: "integer", length: 50)]
    protected int $level = 0;

    #[ORM\Column(type: "string", length: 255, nullable: true)]
    protected ?string $race = null;

    #[ORM\Column(type: "string", length: 50, nullable: true)]
    protected ?string $category = null;

    #[ORM\Column(type: "string", length: 255, nullable: true)]
    protected ?string $cost = null;

    #[ORM\Column(type: "string", length: 255, nullable: true)]
    protected ?string $prerequisites = null;

    /** Known by every character without being learned (« acquis d'office »); never counts toward the cap. */
    #[ORM\Column(type: "boolean", options: ["default" => false])]
    protected bool $innate = false;

    #[ORM\OneToMany(
        mappedBy: "action",
        targetEntity: ActionCondition::class,
        cascade: ["persist", "remove"],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(["executionOrder" => "ASC"])]
    protected Collection $actionConditions;

    #[ORM\OneToMany(
        mappedBy: "action",
        targetEntity: ActionOutcome::class,
        cascade: ["persist", "remove"],
        orphanRemoval: true
    )]
    protected Collection $outcomes;

    protected Collection $automaticOutcomeInstructions;

    /**
     * Many Actions can belong to Many Races by default.
     */
    #[ORM\ManyToMany(targetEntity: Race::class, mappedBy: "actions")]
    protected Collection $races;

    protected bool $refreshScreen = false;
    protected bool $hideOnSuccess = false;

    /** A key of action_types: its parents, label and flags live there. */
    #[ORM\Column(type: "string", length: 50)]
    protected string $type;

    public function __construct(string $type)
    {
        $this->type = $type;
        $this->actionConditions = new ArrayCollection();
        $this->outcomes    = new ArrayCollection();
        $this->automaticOutcomeInstructions = new ArrayCollection();
        $this->races    = new ArrayCollection();
    }

    // -------------------------
    // Getters & Setters
    // -------------------------

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): self
    {
        $this->id = $id;
        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getIcon(): string
    {
        return $this->icon;
    }

    public function setIcon(string $icon): void
    {
        $this->icon = $icon;
    }

    /** A colour token (see ActionIconPalette), or null for the default colour. */
    public function getIconColor(): ?string
    {
        return $this->iconColor;
    }

    public function setIconColor(?string $iconColor): void
    {
        $this->iconColor = $iconColor !== null && $iconColor !== '' ? $iconColor : null;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): void
    {
        $this->displayName = $displayName;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function setText(string $text): void
    {
        $this->text = $text;
    }

    public function isInnate(): bool
    {
        return $this->innate;
    }

    public function setInnate(bool $innate): void
    {
        $this->innate = $innate;
    }

    public function getLevel(): int
    {
        return $this->level;
    }

    public function setLevel(int $level): void
    {
        $this->level = $level;
    }

    public function getRace(): ?string
    {
        return $this->race;
    }

    public function setRace(string $race): void
    {
        $this->race = $race;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function setCategory(string $category): void
    {
        $this->category = $category;
    }

    public function getCost(): ?string
    {
        return $this->cost;
    }

    public function setCost(string $cost): void
    {
        $this->cost = $cost;
    }

    public function getPrerequisites(): ?string
    {
        return $this->prerequisites;
    }

    public function setPrerequisites(string $prerequisites): void
    {
        $this->prerequisites = $prerequisites;
    }

    /**
     * @return Collection<int, ActionCondition>
     */
    public function getConditions(): Collection
    {
        return $this->actionConditions;
    }

    /** Whether one of its conditions lets it through the walls on its line */
    public function canPassWalls(): bool
    {
        return $this->actionConditions->exists(static fn (int $key, ActionCondition $condition): bool => $condition->canPassWalls());
    }

    public function addCondition(ActionCondition $condition): self
    {
        if (!$this->actionConditions->contains($condition)) {
            $this->actionConditions->add($condition);
            $condition->setAction($this);
        }
        return $this;
    }

    public function removeCondition(ActionCondition $condition): self
    {
        if ($this->actionConditions->removeElement($condition)) {
            // set the owning side to null (unless already changed)
            if ($condition->getAction() === $this) {
                $condition->setAction(null);
            }
        }
        return $this;
    }

    /**
     * @return Collection<int, ActionOutcome>
     */
    public function getOutcomes(): Collection
    {
        return $this->outcomes;
    }

    /**
     * @return Collection<int, OutcomeInstruction>
     */
    public function getAutomaticOutcomeInstructions(): Collection
    {
        // Transient (non-mapped) collection: Doctrine hydrates entities without
        // calling the constructor, so initialize lazily to stay safe for callers
        // that read it before initAutomaticOutcomeInstructions() runs.
        if (!isset($this->automaticOutcomeInstructions)) {
            $this->automaticOutcomeInstructions = new ArrayCollection();
        }
        return $this->automaticOutcomeInstructions;
    }

    public function addAutomaticOutcomeInstruction(OutcomeInstruction $outcomeInstruction): self
    {
        if (!isset($this->automaticOutcomeInstructions)) {
            $this->automaticOutcomeInstructions = new ArrayCollection();
        }
        if (!$this->automaticOutcomeInstructions->contains($outcomeInstruction)) {
            $this->automaticOutcomeInstructions->add($outcomeInstruction);
        }
        return $this;
    }

    public function removeAutomaticOutcomeInstruction(OutcomeInstruction $outcome): self
    {
        $this->automaticOutcomeInstructions->removeElement($outcome);
        return $this;
    }

    public function initAutomaticOutcomeInstructions(): self
    {
        if (!isset($this->automaticOutcomeInstructions)) {
            $this->automaticOutcomeInstructions = new ArrayCollection();
        }
        return $this;
    }

    /**
     * The outcomes that run on that result, "always" ones included.
     *
     * @return Collection<int, ActionOutcome>
     */
    public function getOnSuccessOutcomes(bool $success = true): Collection
    {
        $filteredCollection = $this->outcomes->filter(function($element) use ($success) {
            return $element->getTrigger()->matches($success);
        });
        return $filteredCollection;
    }

    public function addOutcome(ActionOutcome $outcome): self
    {
        if (!$this->outcomes->contains($outcome)) {
            $this->outcomes->add($outcome);
            $outcome->setAction($this);
        }
        return $this;
    }

    public function removeOutcome(ActionOutcome $outcome): self
    {
        if ($this->outcomes->removeElement($outcome)) {
            // set the owning side to null (unless already changed)
            if ($outcome->getAction() === $this) {
                $outcome->setAction(null);
            }
        }
        return $this;
    }

    /**
     * @return Collection<int, Race>
     */
    public function getRaces(): Collection
    {
        return $this->races;
    }

    public function addRace(Race $race): self
    {
        if (!$this->races->contains($race)) {
            $this->races->add($race);
            $race->addAction($this); // keep it bidirectional
        }
        return $this;
    }

    public function removeRace(Race $race): self
    {
        if ($this->races->removeElement($race)) {
            $race->removeAction($this);
        }
        return $this;
    }


    /** Set by an outcome during this execution, or always for some types (steal). */
    public function hideOnSuccess(): bool {
        return $this->hideOnSuccess || (new ActionTypeRegistry())->hasFlag($this->type, 'hide_on_success');
    }

    public function setHideOnSuccess(bool $hide): void {
        $this->hideOnSuccess = $hide;
    }

    public function refreshScreen(): bool {
        return $this->refreshScreen;
    }

    public function setRefreshScreen(bool $refresh): void {
        $this->refreshScreen = $refresh;
    }

    public function activateAntiBerserk(): bool {
        return (new ActionTypeRegistry())->hasFlag($this->type, 'anti_berserk');
    }
}
