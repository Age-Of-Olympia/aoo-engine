<?php
namespace App\Entity;

use App\Enum\PassiveRule;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: "action_passives")]
class ActionPassive
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: "integer")]
    private int $id;

    #[ORM\Column(type: "string", length: 255)]
    private string $name;

    #[ORM\Column(type: "json")]
    private array $traits;

    #[ORM\Column(type: "string", length: 255)]
    private string $type;

    #[ORM\Column(type: "string", length: 255)]
    private string $carac;

    #[ORM\Column(type: "decimal", precision: 6, scale: 4)]
    private ?string $value = null;

    #[ORM\Column(type: "json", nullable: true)]
    private ?array $conditions = null;

    #[ORM\Column(type: "integer")]
    private int $level;

    #[ORM\Column(type: "string", length: 255, nullable: true)]
    private ?string $race = null;

    #[ORM\Column(type: "string", length: 50, nullable: true)]
    protected ?string $category = null;

    #[ORM\Column(type: "string", length: 255, name: "display_name")]
    protected string $displayName;

    #[ORM\Column(type: "string", length: 150)]
    protected string $text;

    #[ORM\Column(type: "string", length: 255, nullable: true)]
    protected ?string $prerequisites = null;

    /** Combat rule the passive switches on; null = its value only. */
    #[ORM\Column(type: "string", length: 50, nullable: true, enumType: PassiveRule::class)]
    protected ?PassiveRule $rule = null;

    /** Public journal line when the passive takes effect during an action; empty = none. */
    #[ORM\Column(type: "text", name: "trigger_template", nullable: true)]
    protected ?string $triggerTemplate = null;

    /** Personal journal line of the player who learns the passive; empty = none. */
    #[ORM\Column(type: "text", name: "learn_template", nullable: true)]
    protected ?string $learnTemplate = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id)
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getTraits(): array
    {
        return $this->traits;
    }

    public function setTraits(array $traits): void
    {
        $this->traits = $traits;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }

    public function getCarac(): string
    {
        return $this->carac;
    }

    public function setCarac(string $carac): void
    {
        $this->carac = $carac;
    }

    public function getValue(): float
    {
        return $this->value !== null ? (float) $this->value : 0.0;
    }

    public function setValue(float $value): void
    {
        // La valeur est stockée en string avec Doctrine
        $this->value = number_format($value, 4, '.', '');
    }

    public function getConditions(): ?array
    {
        return $this->conditions;
    }

    public function setConditions(?array $conditions): self
    {
        $this->conditions = $conditions;
        return $this;
    }

    public function getLevel(): int
    {
        return $this->level;
    }

    public function setLevel(int $level)
    {
        $this->level = $level;
    }

    public function getRace(): ?string
    {
        return $this->race;
    }

    public function setRace(?string $race): void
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

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): void
    {
        $this->displayName = $displayName;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(string $text): void
    {
        $this->text = $text;
    }

    public function getPrerequisites(): ?string
    {
        return $this->prerequisites;
    }

    public function setPrerequisites(string $prerequisites): void
    {
        $this->prerequisites = $prerequisites;
    }

    public function getTriggerTemplate(): ?string
    {
        return $this->triggerTemplate;
    }

    public function setTriggerTemplate(?string $triggerTemplate): void
    {
        $this->triggerTemplate = $triggerTemplate;
    }

    public function getLearnTemplate(): ?string
    {
        return $this->learnTemplate;
    }

    public function setLearnTemplate(?string $learnTemplate): void
    {
        $this->learnTemplate = $learnTemplate;
    }

    public function getCategoryRender(): string
    {
        switch ($this->category) {
            case 'melee':
                return "Mêlée";
            case 'distance':
                return "Distance";
            case 'magic':
                return "Magie";
            case 'stealth':
                return "Furtivité";
            case 'survival':
                return "Survie";
            default:
                return "Inconnue";
        }
    }

    public function getRule(): ?PassiveRule
    {
        return $this->rule;
    }

    public function setRule(?PassiveRule $rule): void
    {
        $this->rule = $rule;
    }
}
