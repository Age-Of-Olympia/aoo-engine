<?php

namespace App\Board;

/**
 * An action asked from the new board (api/board/act.php), read from its
 * JSON body: {action, targetId, seenAt: {x, y, z}} (seenAt: where the panel
 * showed the target, on the character's plan), plus what the action reads
 * (a text, an item…). Without targetId nor seenAt, the action is on
 * oneself, as action.php without a target (equipping from the inventory).
 */
final readonly class ActRequest
{
    /**
     * @param ?array{x: int, y: int, z: int} $seen
     * @param array<string, mixed> $body
     */
    private function __construct(
        public string $action,
        public ?int $targetId,
        private ?array $seen,
        private array $body,
    ) {
    }

    /** The request, or null when the body is not one. */
    public static function fromJson(string $json): ?self
    {
        $body = json_decode($json, true);
        if (!is_array($body) || !is_string($body['action'] ?? null)) {
            return null;
        }
        if (!array_key_exists('targetId', $body) && !array_key_exists('seenAt', $body)) {
            return new self($body['action'], null, null, $body);
        }
        $seen = $body['seenAt'] ?? null;
        if (!is_int($body['targetId'] ?? null) || !is_array($seen)
            || !is_int($seen['x'] ?? null) || !is_int($seen['y'] ?? null) || !is_int($seen['z'] ?? null)) {
            return null;
        }

        return new self($body['action'], $body['targetId'], ['x' => $seen['x'], 'y' => $seen['y'], 'z' => $seen['z']], $body);
    }

    /** Where the target was seen, on `plan`, as ActionRunService compares it; null on oneself. */
    public function seenAt(string $plan): ?object
    {
        return $this->seen === null ? null : (object) ($this->seen + ['plan' => $plan]);
    }

    /**
     * What the action reads, as action.php posted it: the body, with the
     * target's cell among it.
     *
     * @return array<string, mixed>
     */
    public function input(string $plan): array
    {
        return $this->seen === null ? $this->body : $this->body + [
            'coordsX' => $this->seen['x'], 'coordsY' => $this->seen['y'], 'coordsZ' => $this->seen['z'], 'coordsPlan' => $plan,
        ];
    }
}
