<?php
namespace App\Action\Condition;

use App\Entity\Action;

// Object that will contain anything that can be useful to compute conditions
class ConditionObject 
{
    protected ?Action $action = null;
    protected ?int $actorRoll = null;
    protected ?int $targetRoll = null;
    protected ?string $actorRollTrait = null;
    protected ?string $targetRollTrait = null;
    protected ?int $actorRollBonus = null;
    protected ?int $targetRollBonus = null;
    protected ?bool $actorAdvantage = null;
    protected ?bool $targetAdvantage = null;
    protected ?bool $actorDisadvantage = null;
    protected ?bool $targetDisadvantage = null;
    protected ?int $lifeloss = null;
    protected int $obstacleMalus = 0;
    protected int $characterMalus = 0;
    /** Case de construction validée par BuildSiteCondition (x/y/z/plan). */
    protected ?object $buildCoords = null;
    /** Chest owner choice validated by ChestSiteCondition ('self'|'faction'). */
    protected ?string $buildFor = null;
    /** Objet du catalogue validé par ItemPickCondition (possession + admissibilité). */
    protected ?\Classes\Item $pickedItem = null;
    /** Instance PRÉCISE désignée au geste (ligne d'instance cliquée), sinon null. */
    protected ?int $pickedInstanceId = null;
    /** La ligne cliquée était-elle PORTÉE ? Décide du sens de la bascule
     *  équiper/déséquiper ; null = contexte de ligne inconnu (bascule
     *  héritée par objet catalogue dans Player::equip). */
    protected ?bool $pickedEquippedLine = null;
    /** @var array{amount: int, costs: array<string, int>}|null One repair dose, checked by RepairBillCondition. */
    protected ?array $repairBill = null;
    protected ?bool $isMagical = null;
    protected ?array $attackEffects = null;


    public function __construct() {
    }

    public function getBuildCoords(): ?object
    {
        return $this->buildCoords;
    }

    public function setBuildCoords(object $buildCoords): self
    {
        $this->buildCoords = $buildCoords;
        return $this;
    }

    public function getBuildFor(): ?string
    {
        return $this->buildFor;
    }

    public function setBuildFor(string $buildFor): self
    {
        $this->buildFor = $buildFor;
        return $this;
    }

    /** @return array{amount: int, costs: array<string, int>}|null */
    public function getRepairBill(): ?array
    {
        return $this->repairBill;
    }

    /** @param array{amount: int, costs: array<string, int>} $repairBill */
    public function setRepairBill(array $repairBill): self
    {
        $this->repairBill = $repairBill;
        return $this;
    }

    public function getPickedItem(): ?\Classes\Item
    {
        return $this->pickedItem;
    }

    public function setPickedItem(\Classes\Item $item): self
    {
        $this->pickedItem = $item;
        return $this;
    }

    public function getPickedInstanceId(): ?int
    {
        return $this->pickedInstanceId;
    }

    public function setPickedInstanceId(?int $instanceId): self
    {
        $this->pickedInstanceId = $instanceId;
        return $this;
    }

    public function getPickedEquippedLine(): ?bool
    {
        return $this->pickedEquippedLine;
    }

    public function setPickedEquippedLine(?bool $equippedLine): self
    {
        $this->pickedEquippedLine = $equippedLine;
        return $this;
    }

    public function getAction(): ?Action
    {
        return $this->action;
    }

    public function setAction(Action $action): self
    {
        $this->action = $action;
        return $this;
    }

    public function getActorRollBonus(): ?int
    {
        return $this->actorRollBonus;
    }

    public function setActorRollBonus(int $actorRollBonus): self
    {
        $this->actorRollBonus = $actorRollBonus;
        return $this;
    }

    public function getActorRollTrait(): ?string
    {
        return $this->actorRollTrait;
    }

    public function setActorRollTrait(string $actorRollTrait): self
    {
        $this->actorRollTrait = $actorRollTrait;
        return $this;
    }

    public function getTargetRollTrait(): ?string
    {
        return $this->targetRollTrait;
    }

    public function setTargetRollTrait(string $targetRollTrait): self
    {
        $this->targetRollTrait = $targetRollTrait;
        return $this;
    }

    public function getActorRoll(): ?int
    {
        return $this->actorRoll;
    }

    public function setActorRoll(int $actorRoll): self
    {
        $this->actorRoll = $actorRoll;
        return $this;
    }

    public function addActorRollBonus(int $actorBonus): self
    {
        $this->actorRollBonus = ($this->actorRollBonus ?? 0) + $actorBonus;
        return $this;
    }

    public function getTargetRollBonus(): ?int
    {
        return $this->targetRollBonus;
    }

    public function setTargetRollBonus(int $targetRollBonus): self
    {
        $this->targetRollBonus = $targetRollBonus;
        return $this;
    }

    public function getTargetRoll(): ?int
    {
        return $this->targetRoll;
    }

    public function setTargetRoll(int $targetRoll): self
    {
        $this->targetRoll = $targetRoll;
        return $this;
    }

    public function addTargetRollBonus(int $targetBonus): self
    {
        $this->targetRollBonus = ($this->targetRollBonus ?? 0) + $targetBonus;
        return $this;
    }

    public function getActorAdvantage(): ?bool
    {
        return $this->actorAdvantage;
    }

    public function setActorAdvantage(bool $actorAdvantage): self
    {
        $this->actorAdvantage = $actorAdvantage;
        return $this;
    }

    public function getTargetAdvantage(): ?bool
    {
        return $this->targetAdvantage;
    }

    public function setTargetAdvantage(bool $targetAdvantage): self
    {
        $this->targetAdvantage = $targetAdvantage;
        return $this;
    }

    public function getActorDisadvantage(): ?bool
    {
        return $this->actorDisadvantage;
    }

    public function setActorDisadvantage(bool $actorDisadvantage): self
    {
        $this->actorDisadvantage = $actorDisadvantage;
        return $this;
    }

    public function getTargetDisadvantage(): ?bool
    {
        return $this->targetDisadvantage;
    }

    public function setTargetDisadvantage(bool $targetDisadvantage): self
    {
        $this->targetDisadvantage = $targetDisadvantage;
        return $this;
    }

    public function getLifeloss(): ?int
    {
        return $this->lifeloss;
    }

    public function setLifeloss(int $lifeloss): self
    {
        $this->lifeloss = $lifeloss;
        return $this;
    }

    public function getObstacleMalus(): int
    {
        return $this->obstacleMalus;
    }

    public function setObstacleMalus(int $obstacleMalus): self
    {
        $this->obstacleMalus = max(0, $obstacleMalus);
        return $this;
    }

    public function getCharacterMalus(): int
    {
        return $this->characterMalus;
    }

    public function setCharacterMalus(int $characterMalus): self
    {
        $this->characterMalus = max(0, $characterMalus);
        return $this;
    }

    public function getLineOfFireMalus(): int
    {
        return $this->obstacleMalus + $this->characterMalus;
    }

    public function getIsMagical(): ?bool
    {
        return $this->isMagical;
    }

    public function setIsMagical(bool $isMagical): self
    {
        $this->isMagical = $isMagical;
        return $this;
    }

    public function getAttackEffects(): ?array
    {
        return $this->attackEffects;
    }

    public function setAttackEffects(array $attackEffects): self
    {
        $this->attackEffects = $attackEffects;
        return $this;
    }

}
