<?php
namespace App\Entity;

use App\Enum\OutcomeTarget;
use App\Enum\OutcomeTrigger;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

/**
 * What an action does, to whom and when. It belongs to one action, or to an
 * action type ("attack"): every action of that type then inherits it
 * ({@see \App\Service\Action\ActionTypeOutcomeResolver}). Never both.
 */
#[ORM\Entity]
#[ORM\Table(name: "action_outcomes")]
#[ORM\Index(name: "idx_action_outcomes_type_key", columns: ["type_key"])]
class ActionOutcome
{
    /** Who a type's outcome can reach: "both" is about what an action can aim at. */
    public const TYPE_RECEIVERS = [OutcomeTarget::Target, OutcomeTarget::Self];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: "integer")]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Action::class, inversedBy: "outcomes")]
    #[ORM\JoinColumn(nullable: true)]
    private ?Action $action = null;

    #[ORM\Column(type: "string", length: 100, name: "type_key", nullable: true)]
    private ?string $typeKey = null;

    #[ORM\Column(type: "string", length: 10, name: "apply_to", enumType: OutcomeTarget::class, options: ["default" => "target"])]
    private OutcomeTarget $applyTo = OutcomeTarget::Target;

    #[ORM\Column(type: "string", length: 100, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(type: "string", length: 10, name: "runs_on", enumType: OutcomeTrigger::class, options: ["default" => "success"])]
    private OutcomeTrigger $trigger = OutcomeTrigger::Success;

    #[ORM\OneToMany(
        mappedBy: "outcome",
        targetEntity: OutcomeInstruction::class,
        cascade: ["persist", "remove"],
        orphanRemoval: true
    )]
    #[ORM\OrderBy(["orderIndex" => "ASC"])]
    private Collection $instructions;

    public function __construct()
    {
        $this->instructions = new ArrayCollection();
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

    public function getAction(): ?Action
    {
        return $this->action;
    }

    public function setAction(?Action $action): self
    {
        $this->action = $action;
        return $this;
    }

    public function getTypeKey(): ?string
    {
        return $this->typeKey;
    }

    public function setTypeKey(?string $typeKey): self
    {
        $this->typeKey = $typeKey;
        return $this;
    }

    public function getApplyTo(): OutcomeTarget
    {
        return $this->applyTo;
    }

    public function setApplyTo(OutcomeTarget $applyTo): self
    {
        $this->applyTo = $applyTo;
        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function getTrigger(): OutcomeTrigger
    {
        return $this->trigger;
    }

    public function setTrigger(OutcomeTrigger $trigger): self
    {
        $this->trigger = $trigger;
        return $this;
    }

    /**
     * @return Collection<int, OutcomeInstruction>
     */
    public function getInstructions(): Collection
    {
        return $this->instructions;
    }

    public function addInstruction(OutcomeInstruction $instruction): self
    {
        if (!$this->instructions->contains($instruction)) {
            $this->instructions->add($instruction);
            $instruction->setOutcome($this);
        }
        return $this;
    }

    public function removeInstruction(OutcomeInstruction $instruction): self
    {
        if ($this->instructions->removeElement($instruction)) {
            // set the owning side to null (unless already changed)
            if ($instruction->getOutcome() === $this) {
                $instruction->setOutcome(null);
            }
        }
        return $this;
    }
}
