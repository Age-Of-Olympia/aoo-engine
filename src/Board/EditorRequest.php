<?php

namespace App\Board;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\AdminAuthorizationService;
use App\Service\Map\CellIds;
use Classes\Player;

/**
 * A request of the map editor (api/editor/): an admin's, its body JSON, on
 * the plan and level the page shows. What an admin asks and the
 * map refuses is answered 400 with the reason.
 */
final readonly class EditorRequest
{
    /** Cells one zone may change: past it, a mistyped corner */
    private const MAX_CELLS = 10000;

    /** @param array<string, mixed> $body */
    public function __construct(public array $body, public Player $player, private object $camera)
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

    /**
     * The plan and level the page shows (`shown`). The camera is shared by
     * the session's tabs: once it has left them, a change would land on
     * another map.
     *
     * @return object plan, x, y, z: the camera
     */
    public function here(): object
    {
        $shown = $this->body['shown'] ?? null;
        if (!is_array($shown) || ($shown['plan'] ?? null) !== (string) $this->camera->plan || ($shown['z'] ?? null) !== (int) $this->camera->z) {
            throw new \InvalidArgumentException('La vue de l\'éditeur a changé, sans doute dans un autre onglet : rien n\'a été modifié.');
        }

        return $this->camera;
    }

    /** The plan on screen, refused while its biomes are off */
    public function biomePlan(): string
    {
        $plan = (string) $this->here()->plan;
        if (!Modules::on(Module::Biomes, null, $plan)) {
            throw new \InvalidArgumentException('Module désactivé');
        }

        return $plan;
    }

    /**
     * @param list<string> $names
     * @return array<string, int> those the body gives a number for
     */
    public function ints(array $names): array
    {
        return array_map('intval', array_filter(array_intersect_key($this->body, array_flip($names)), 'is_numeric'));
    }

    /** The coords id of a cell of the level on screen */
    public function cell(): int
    {
        return $this->idsOf([[$this->int('x'), $this->int('y')]])[0];
    }

    /**
     * The cells asked for: `cells`, a list of [x, y], or the rectangle
     * `from` - `to`, both included.
     *
     * @return list<int> coords ids
     */
    public function cells(): array
    {
        $listed = $this->body['cells'] ?? null;
        if (is_array($listed)) {
            self::checkCount(count($listed));

            return $this->idsOf(array_values(array_map(self::point(...), $listed)));
        }
        [$from, $to] = [self::point($this->body['from'] ?? null), self::point($this->body['to'] ?? null)];
        [$xs, $ys] = [[min($from[0], $to[0]), max($from[0], $to[0])], [min($from[1], $to[1]), max($from[1], $to[1])]];
        self::checkCount(($xs[1] - $xs[0] + 1) * ($ys[1] - $ys[0] + 1));
        $cells = [];
        for ($x = $xs[0]; $x <= $xs[1]; $x++) {
            for ($y = $ys[0]; $y <= $ys[1]; $y++) {
                $cells[] = [$x, $y];
            }
        }

        return $this->idsOf($cells);
    }

    private static function checkCount(int $cells): void
    {
        if ($cells > self::MAX_CELLS) {
            throw new \InvalidArgumentException('Zone trop grande : ' . self::MAX_CELLS . ' cases au plus.');
        }
    }

    /** @return array{int, int} */
    private static function point(mixed $point): array
    {
        if (!is_array($point) || !is_numeric($point[0] ?? null) || !is_numeric($point[1] ?? null)) {
            throw new \InvalidArgumentException('Case manquante.');
        }

        return [(int) $point[0], (int) $point[1]];
    }

    /**
     * @param list<array{int, int}> $cells
     * @return list<int>
     */
    private function idsOf(array $cells): array
    {
        $here = $this->here();

        return array_values(CellIds::of(EntityManagerFactory::getEntityManager()->getConnection(), (string) $here->plan, (int) $here->z, $cells));
    }
}
