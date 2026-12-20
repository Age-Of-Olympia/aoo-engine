<?php

namespace App\Board;

/**
 * An action asked from the new board (api/board/act.php), read from its
 * JSON body: {action, targetId, seenAt: {x, y, z}} (seenAt: where the panel
 * showed the target, on the character's plan), plus what the action reads
 * (a text…).
 */
final readonly class ActRequest
{
    /** @param array<string, mixed> $body */
    private function __construct(
        public string $action,
        public int $targetId,
        public int $x,
        public int $y,
        public int $z,
        private array $body,
    ) {
    }

    /** The request, or null when the body is not one. */
    public static function fromJson(string $json): ?self
    {
        $body = json_decode($json, true);
        $seen = is_array($body) ? $body['seenAt'] ?? null : null;
        if (!is_array($body) || !is_string($body['action'] ?? null) || !is_int($body['targetId'] ?? null)
            || !is_array($seen) || !is_int($seen['x'] ?? null) || !is_int($seen['y'] ?? null) || !is_int($seen['z'] ?? null)) {
            return null;
        }

        return new self($body['action'], $body['targetId'], $seen['x'], $seen['y'], $seen['z'], $body);
    }

    /** Where the target was seen, on `plan`, as ActionRunService compares it. */
    public function seenAt(string $plan): object
    {
        return (object) ['x' => $this->x, 'y' => $this->y, 'z' => $this->z, 'plan' => $plan];
    }

    /**
     * What the action reads, as action.php posted it: the body, with the
     * target's cell among it.
     *
     * @return array<string, mixed>
     */
    public function input(string $plan): array
    {
        return $this->body + ['coordsX' => $this->x, 'coordsY' => $this->y, 'coordsZ' => $this->z, 'coordsPlan' => $plan];
    }
}
