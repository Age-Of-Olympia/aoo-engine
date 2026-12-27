<?php
namespace App\Action;

/**
 * A simple DTO class used to communicate the result of executing an action.
 */
class ActionResults
{
    public function __construct(
        private bool $success,
        private bool $blocked,
        private array $conditionsResultsArray,
        private array $effectsResultsArray,
        private array $costsResultsArray,
        private array $xpResultsArray,
        private array $logsArray,
        /** @var list<array{holder: \App\Interface\ActorInterface, other: \App\Interface\ActorInterface, text: string}> */
        private array $passiveLogs = [],
        public readonly ?\Classes\Player $protector = null
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }

    public function setSuccess(bool $success): self
    {
        $this->success = $success;
        return $this;
    }

    public function isBlocked(): bool
    {
        return $this->blocked;
    }

    public function setBlocked(bool $blocked): self
    {
        $this->blocked = $blocked;
        return $this;
    }

    public function getConditionsResultsArray(): array
    {
        return $this->conditionsResultsArray;
    }

    public function setConditionsResultsArray(array $conditionsResultsArray): self
    {
        $this->conditionsResultsArray = $conditionsResultsArray;
        return $this;
    }

    public function getOutcomesResultsArray(): array
    {
        return $this->effectsResultsArray;
    }

    public function setOutcomesResultsArray(array $effectsResultsArray): self
    {
        $this->effectsResultsArray = $effectsResultsArray;
        return $this;
    }

    public function getCostsResultsArray(): array
    {
        return $this->costsResultsArray;
    }

    public function setCostsResultsArray(array $costsResultsArray): self
    {
        $this->costsResultsArray = $costsResultsArray;
        return $this;
    }

    public function getXpResultsArray(): array
    {
        return $this->xpResultsArray;
    }

    public function setXpResultsArray(array $xpResultsArray): self
    {
        $this->xpResultsArray = $xpResultsArray;
        return $this;
    }

    public function getLogsArray(): array
    {
        return $this->logsArray;
    }

    public function setLogsArray(array $logsArray): self
    {
        $this->logsArray = $logsArray;
        return $this;
    }

    /**
     * One journal line per passive that took effect during the action.
     *
     * @return list<array{holder: \App\Interface\ActorInterface, other: \App\Interface\ActorInterface, text: string}>
     */
    public function getPassiveLogs(): array
    {
        return $this->passiveLogs;
    }
}
