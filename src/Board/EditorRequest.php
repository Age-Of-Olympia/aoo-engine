<?php

namespace App\Board;

use App\Service\AdminAuthorizationService;
use Classes\Player;
use Classes\View;

/**
 * A request of the map editor (api/editor/): an admin's, its body JSON, on
 * the plan and level the editor's camera shows. What an admin asks and the
 * map refuses is answered 400 with the reason.
 */
final readonly class EditorRequest
{
    /** Cells one zone may change: past it, a mistyped corner */
    private const MAX_CELLS = 10000;

    /** @param array<string, mixed> $body */
    private function __construct(public array $body, public Player $player, public object $here)
    {
    }

    /**
     * A change of the map: its answer carries the board as it is now, so
     * the page asks once, not twice.
     *
     * @param callable(self): array<string, mixed> $answer
     */
    public static function change(callable $answer): void
    {
        // The change first, then the board read
        self::handle(static fn (self $request): array => $answer($request) + ['board' => EditorView::board($request->player)]);
    }

    /** @param callable(self): array<string, mixed> $answer */
    public static function handle(callable $answer): void
    {
        chdir($_SERVER['DOCUMENT_ROOT']);
        header('Content-Type: application/json; charset=utf-8');
        // JSON only: a cross-site form cannot post it without a preflight
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
            http_response_code(400);
            ExitError('Invalid request');
        }
        if (!AdminAuthorizationService::isAdmin()) {
            http_response_code(403);
            ExitError('Action réservée aux admin');
        }
        $body = json_decode((string) file_get_contents('php://input'), true);
        $player = new Player((int) $_SESSION['playerId']);
        try {
            EchoCompressedJson(json_encode($answer(new self(is_array($body) ? $body : [], $player, EditorView::camera($player->getCoords()))), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (\InvalidArgumentException $refusal) {
            http_response_code(400);
            ExitError($refusal->getMessage());
        }
    }

    public function text(string $name): string
    {
        $value = $this->body[$name] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function int(string $name): int
    {
        return (int) $this->text($name);
    }

    /** The coords id of a cell of the level on screen */
    public function cell(): int
    {
        return $this->coordsId($this->int('x'), $this->int('y'));
    }

    /**
     * The cells of the rectangle `from` - `to`, both [x, y] and included.
     *
     * @return list<int> coords ids
     */
    public function cells(): array
    {
        [$from, $to] = [$this->corner('from'), $this->corner('to')];
        [$xs, $ys] = [[min($from[0], $to[0]), max($from[0], $to[0])], [min($from[1], $to[1]), max($from[1], $to[1])]];
        if (($xs[1] - $xs[0] + 1) * ($ys[1] - $ys[0] + 1) > self::MAX_CELLS) {
            throw new \InvalidArgumentException('Zone trop grande : ' . self::MAX_CELLS . ' cases au plus.');
        }
        $cells = [];
        for ($x = $xs[0]; $x <= $xs[1]; $x++) {
            for ($y = $ys[0]; $y <= $ys[1]; $y++) {
                $cells[] = $this->coordsId($x, $y);
            }
        }

        return $cells;
    }

    /** @return array{int, int} */
    private function corner(string $name): array
    {
        $corner = $this->body[$name] ?? null;
        if (!is_array($corner) || !is_numeric($corner[0] ?? null) || !is_numeric($corner[1] ?? null)) {
            throw new \InvalidArgumentException('Case manquante.');
        }

        return [(int) $corner[0], (int) $corner[1]];
    }

    private function coordsId(int $x, int $y): int
    {
        return (int) View::get_coords_id((object) ['x' => $x, 'y' => $y, 'z' => (int) $this->here->z, 'plan' => (string) $this->here->plan]);
    }
}
