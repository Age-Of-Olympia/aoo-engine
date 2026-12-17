<?php
namespace App\Entity;

use App\Action\Condition\ConditionObject;
use App\Action\OutcomeInstruction\OutcomeResult;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: "outcome_instructions")]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: 'type', type: 'string')]
// The discriminator map is the src/Action/OutcomeInstruction folder: see ActionTypeDiscovery.
/** An instruction declares its parameters, like a condition does. */
abstract class OutcomeInstruction implements HasParameterSchemaInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: "integer")]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ActionOutcome::class, inversedBy: "instructions")]
    #[ORM\JoinColumn(nullable: false)]
    private ?ActionOutcome $outcome = null;

    #[ORM\Column(type: "json", nullable: true)]
    private ?array $parameters = null;

    #[ORM\Column(type: "integer", options: ["default" => 0])]
    private int $orderIndex = 0;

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

    public function getOutcome(): ?ActionOutcome
    {
        return $this->outcome;
    }

    public function setOutcome(?ActionOutcome $outcome): self
    {
        $this->outcome = $outcome;
        return $this;
    }

    /**
     * Who an instruction acts on, from its outcome's toggle: « sur soi »
     * is the actor; « sur la cible » is whoever the action was aimed at
     * (the actor, for a self-aimed action). No outcome (a bare
     * instruction) means the target.
     */
    public function receiver(ActorInterface $actor, ActorInterface $target): ActorInterface
    {
        return $this->outcome?->getApplyTo() === \App\Enum\OutcomeTarget::Self ? $actor : $target;
    }

    public function getParameters(): ?array
    {
        return $this->parameters;
    }

    public function setParameters(?array $parameters): self
    {
        $this->parameters = $parameters;
        return $this;
    }

    public function getOrderIndex(): int
    {
        return $this->orderIndex;
    }

    public function setOrderIndex(int $orderIndex): self
    {
        $this->orderIndex = $orderIndex;
        return $this;
    }

    abstract public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult;
}
