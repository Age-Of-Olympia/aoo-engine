<?php

namespace App\Board;

use App\Exception\RefusalException;
use App\Module\Module;
use App\Module\Modules;
use App\Tutorial\TutorialHelper;
use Classes\Player;

/**
 * A request of the new board (api/board/): a character's, on a plan where
 * the module is on. The answer is JSON; what a rule refuses comes back as
 * `refusal`, what the endpoint cannot answer as an HTTP error.
 *
 * An endpoint that writes nothing in the session declares
 * SESSION_READ_ONLY before config.php: the page's requests run together
 * instead of one after the other.
 */
final readonly class BoardRequest
{
    /** @param array<string, mixed> $body of a POST, else empty */
    private function __construct(public Player $player, public bool $posted, public array $body)
    {
    }

    /**
     * @param callable(self): (array<string, mixed>|\JsonSerializable) $answer
     * @param ?Player $player the character asking; by default the one on the board (the tutorial's during a tutorial)
     */
    public static function answer(callable $answer, ?Player $player = null): void
    {
        // The game's paths are relative to the site root (img/…), and PHP runs a script from its own folder
        chdir($_SERVER['DOCUMENT_ROOT']);
        header('Content-Type: application/json; charset=utf-8');
        $player ??= new Player(TutorialHelper::getActivePlayerId());
        // The older code still prints here and there: it would spoil the JSON of what is already done
        ob_start();
        try {
            if (!empty($_SESSION['banned'])) {
                throw new RequestRefused(403, 'Accès refusé');
            }
            if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
                throw new RequestRefused(404, 'Module désactivé');
            }
            $posted = $_SERVER['REQUEST_METHOD'] === 'POST';
            $result = $answer(new self($player, $posted, $posted ? self::body() : []));
        } catch (RefusalException $refusal) {
            $result = ['refusal' => $refusal->getMessage()];
        } catch (RequestRefused $refused) {
            http_response_code($refused->status);
            $result = ['error' => $refused->getMessage()];
        }
        $printed = trim((string) ob_get_clean());
        if ($printed !== '') {
            error_log('[board] ' . $_SERVER['SCRIPT_NAME'] . ' printed: ' . mb_substr($printed, 0, 200));
        }
        EchoCompressedJson(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * JSON only: a cross-site form cannot post it without a preflight.
     *
     * @return array<string, mixed>
     */
    private static function body(): array
    {
        $body = str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')
            ? json_decode((string) file_get_contents('php://input'), true)
            : null;

        return is_array($body) ? $body : throw RequestRefused::invalid();
    }

    /** What an endpoint that only acts asks first. */
    public function mustPost(): void
    {
        if (!$this->posted) {
            throw new RequestRefused(405, 'Invalid request');
        }
    }

    /** A field of the body, or a parameter of the address. */
    public function get(string $name): mixed
    {
        return $this->posted ? $this->body[$name] ?? null : $_GET[$name] ?? null;
    }

    /** A whole number the request must carry. */
    public function int(string $name): int
    {
        $value = filter_var($this->get($name), FILTER_VALIDATE_INT);

        return $value === false ? throw RequestRefused::invalid() : $value;
    }

    /** A text the request must carry. */
    public function text(string $name): string
    {
        $value = $this->get($name);

        return is_string($value) && $value !== '' ? $value : throw RequestRefused::invalid();
    }

    public function flag(string $name): bool
    {
        return filter_var($this->get($name), FILTER_VALIDATE_BOOLEAN);
    }
}
