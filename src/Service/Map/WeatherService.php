<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * The weathers: an image laid over the whole board, still or sliding one way.
 * A plan names one (plans.weather); a zone painted in Tiled with the mark
 * meteo_<code> wins over it while the viewer stands there.
 *
 * @phpstan-type Weather array{code: string, label: string, image: string, direction: string, seconds: float}
 */
final class WeatherService
{
    public const MARK_PREFIX = 'meteo_';

    public const STILL = 'still';

    /** direction => label */
    public const DIRECTIONS = [
        self::STILL => 'Immobile',
        'down'      => 'Vers le bas',
        'up'        => 'Vers le haut',
        'left'      => 'Vers la gauche',
        'right'     => 'Vers la droite',
    ];

    /** A brush Tiled accepts: one tile. */
    private const ICON_PX = 50;

    /** @var array<string, Weather>|null by code, read once per request */
    private static ?array $catalog = null;

    private Connection $conn;
    private string $root;

    public function __construct()
    {
        $this->conn = EntityManagerFactory::getEntityManager()->getConnection();
        $this->root = dirname(__DIR__, 3);
    }

    public static function clearCache(): void
    {
        self::$catalog = null;
    }

    /** @return array<string, Weather> by code, sorted by label */
    public function all(): array
    {
        if (self::$catalog === null) {
            self::$catalog = [];
            foreach ($this->conn->fetchAllAssociative('SELECT code, label, image, direction, seconds FROM weathers ORDER BY label') as $row) {
                $row['seconds'] = (float) $row['seconds'];
                self::$catalog[(string) $row['code']] = $row;
            }
        }

        return self::$catalog;
    }

    /** @return Weather|null */
    public function byCode(?string $code): ?array
    {
        return $code === null ? null : ($this->all()[$code] ?? null);
    }

    /** @return Weather|null the weather a map mark lays, null for any other mark */
    public function byMark(string $mark): ?array
    {
        return str_starts_with($mark, self::MARK_PREFIX) ? $this->byCode(substr($mark, strlen(self::MARK_PREFIX))) : null;
    }

    /**
     * Creates or updates a weather, and gives it the icon Tiled needs.
     *
     * @return bool whether Tiled can paint it: false when the icon could not be made
     */
    public function save(string $code, string $label, string $image, string $direction, float $seconds): bool
    {
        $label = trim($label);
        // The mark meteo_<code> is a file name and a Tiled tile name
        if (preg_match('/^[a-z0-9_]{1,50}$/', $code) !== 1) {
            throw new InvalidArgumentException('Code invalide : minuscules, chiffres et _ seulement.');
        }
        if ($label === '' || mb_strlen($label) > 100) {
            throw new InvalidArgumentException('Le nom est obligatoire (100 caractères au plus).');
        }
        if (preg_match('#^img/[a-z]+/[a-zA-Z0-9_.-]+$#', $image) !== 1 || !$this->hasImage($image)) {
            throw new InvalidArgumentException('Image introuvable : ' . $image);
        }
        if (!isset(self::DIRECTIONS[$direction])) {
            throw new InvalidArgumentException('Direction inconnue : ' . $direction);
        }
        if ($direction === self::STILL) {
            $seconds = 0.0;
        } elseif ($seconds < 0.1 || $seconds > 600) {
            throw new InvalidArgumentException('La durée doit être comprise entre 0,1 et 600 secondes.');
        }

        $this->conn->executeStatement(
            'INSERT INTO weathers (code, label, image, direction, seconds) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE label = VALUES(label), image = VALUES(image), direction = VALUES(direction), seconds = VALUES(seconds)',
            [$code, $label, $image, $direction, $seconds]
        );
        self::clearCache();
        BoardChanges::world();

        return $this->hasIcon($code) || $this->makeIcon($code, $image);
    }

    public function delete(string $code): void
    {
        $usage = $this->usage()[$code] ?? ['plans' => [], 'cells' => 0];
        if ($usage['plans'] !== [] || $usage['cells'] > 0) {
            throw new RuntimeException('Impossible de supprimer cette météo, elle est encore utilisée. Plans : '
                . (implode(', ', $usage['plans']) ?: 'aucun') . '. Cases : ' . $usage['cells'] . '.');
        }

        $this->conn->executeStatement('DELETE FROM weathers WHERE code = ?', [$code]);
        self::clearCache();
    }

    /** @return array<string, array{plans: list<string>, cells: int}> by code, the used ones only */
    public function usage(): array
    {
        $usage = [];
        foreach ($this->conn->fetchAllKeyValue('SELECT slug, weather FROM plans WHERE weather IS NOT NULL ORDER BY slug') as $slug => $code) {
            $usage[$code] ??= ['plans' => [], 'cells' => 0];
            $usage[$code]['plans'][] = (string) $slug;
        }
        $cells = $this->conn->fetchAllKeyValue(
            'SELECT name, COUNT(*) FROM map_marks WHERE name LIKE ? GROUP BY name',
            [addcslashes(self::MARK_PREFIX, '_') . '%']
        );
        foreach ($cells as $mark => $count) {
            $code = substr((string) $mark, strlen(self::MARK_PREFIX));
            $usage[$code] ??= ['plans' => [], 'cells' => 0];
            $usage[$code]['cells'] = (int) $count;
        }

        return $usage;
    }

    public function hasImage(string $image): bool
    {
        return is_file($this->root . '/' . $image);
    }

    /** Tiled's palette shows the marks that have an image: without one, no brush. */
    public function hasIcon(string $code): bool
    {
        return glob($this->iconPath($code, '*')) !== [];
    }

    private function iconPath(string $code, string $extension): string
    {
        return $this->root . '/img/marks/' . self::MARK_PREFIX . $code . '.' . $extension;
    }

    /** The middle of the image, one tile wide, on grey: most of them are see-through. */
    private function makeIcon(string $code, string $image): bool
    {
        // False on a server whose GD does not read the format (webp)
        $source = @imagecreatefromstring((string) file_get_contents($this->root . '/' . $image));
        if ($source === false) {
            return false;
        }

        $side = min(imagesx($source), imagesy($source));
        $icon = imagecreatetruecolor(self::ICON_PX, self::ICON_PX);
        imagefill($icon, 0, 0, (int) imagecolorallocate($icon, 110, 110, 110));
        imagecopyresampled(
            $icon,
            $source,
            0,
            0,
            intdiv(imagesx($source) - $side, 2),
            intdiv(imagesy($source) - $side, 2),
            self::ICON_PX,
            self::ICON_PX,
            $side,
            $side
        );

        return @imagepng($icon, $this->iconPath($code, 'png'));
    }
}
