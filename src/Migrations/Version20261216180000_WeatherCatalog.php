<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The weathers leave the code for a table, and each plan names one instead of
 * carrying its own image, speed and direction.
 *
 * A plan whose settings match no weather gets a variant (rain_1s) under the
 * same name, which players read: every board keeps the look it had. plans.mask, scrolling_mask and
 * vertical_scrolling are no longer read: they stay until the code that reads
 * them has left every server.
 */
final class Version20261216180000_WeatherCatalog extends AbstractMigration
{
    /** Images only plans use, named for the players */
    private const OTHER_LABELS = ['sand_storm_green' => 'Tempête de sable verte'];

    /** code => [label, image, direction, seconds]: what View::WEATHER_SCROLL held */
    private const WEATHERS = [
        'rain'           => ['Pluie', 'img/tiles/rain.webp', 'down', 0.2],
        'fog'            => ['Brume', 'img/tiles/fog.webp', 'left', 10],
        'fog_ice'        => ['Brume glacée', 'img/tiles/fog_ice.webp', 'left', 8],
        'sand_storm'     => ['Tempête de sable', 'img/tiles/sand_storm.webp', 'left', 20],
        'sand_storm_red' => ['Tempête de sable rouge', 'img/tiles/sand_storm_red.webp', 'left', 20],
        'dust_storm'     => ['Tempête de poussière', 'img/tiles/dust_storm.webp', 'left', 10],
        'ethereal_storm' => ['Tempête éthérée', 'img/tiles/ethereal_storm.webp', 'left', 60],
        'cloud_shadow'   => ['Ombre des nuages', 'img/tiles/cloud_shadow.webp', 'left', 60],
        'ombres'         => ['Ombres', 'img/tiles/ombres.webp', 'left', 60],
    ];

    public function getDescription(): string
    {
        return 'Table weathers, plans.weather remplace mask, scrolling_mask et vertical_scrolling';
    }

    public function up(Schema $schema): void
    {
        $isNew = !$schema->getTable('plans')->hasColumn('weather');

        $this->addSql(
            "CREATE TABLE IF NOT EXISTS weathers (
                code VARCHAR(50) NOT NULL PRIMARY KEY,
                label VARCHAR(100) NOT NULL,
                image VARCHAR(255) NOT NULL,
                direction VARCHAR(5) NOT NULL DEFAULT 'still',
                seconds DOUBLE NOT NULL DEFAULT 0
            ) DEFAULT CHARSET=utf8mb4"
        );
        $this->addSql('ALTER TABLE plans ADD COLUMN IF NOT EXISTS weather VARCHAR(50) DEFAULT NULL');

        // A replay must not bring back what the admin has changed since.
        if (!$isNew) {
            return;
        }

        $weathers = self::WEATHERS;
        $plans = $this->connection->fetchAllAssociative(
            "SELECT slug, mask, COALESCE(scrolling_mask, 0) AS seconds, vertical_scrolling FROM plans WHERE mask <> '' ORDER BY slug"
        );
        foreach ($plans as $plan) {
            $seconds = (float) $plan['seconds'];
            $direction = $seconds <= 0 ? 'still' : ((bool) $plan['vertical_scrolling'] ? 'down' : 'left');
            $this->addSql('UPDATE plans SET weather = ? WHERE slug = ?', [
                self::codeFor($weathers, (string) $plan['mask'], $direction, max(0.0, $seconds)),
                $plan['slug'],
            ]);
        }

        foreach ($weathers as $code => [$label, $image, $direction, $seconds]) {
            $this->addSql(
                'INSERT IGNORE INTO weathers (code, label, image, direction, seconds) VALUES (?, ?, ?, ?, ?)',
                [$code, $label, $image, $direction, $seconds]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plans DROP COLUMN IF EXISTS weather');
        $this->addSql('DROP TABLE IF EXISTS weathers');
    }

    /**
     * The weather with these settings, added to $weathers when there is none.
     *
     * @param array<string, array{string, string, string, float|int}> $weathers
     */
    private static function codeFor(array &$weathers, string $image, string $direction, float $seconds): string
    {
        foreach ($weathers as $code => [, $knownImage, $knownDirection, $knownSeconds]) {
            if ([$knownImage, $knownDirection, (float) $knownSeconds] === [$image, $direction, $seconds]) {
                return $code;
            }
        }

        $base = (string) preg_replace('/[^a-z0-9_]/', '_', strtolower(pathinfo($image, PATHINFO_FILENAME)));
        $code = $base;
        $label = $weathers[$base][0] ?? self::OTHER_LABELS[$base] ?? ucfirst(strtr($base, '_', ' '));
        if (isset($weathers[$base])) {
            $code .= $direction === 'still' ? '_fixe' : '_' . strtr((string) $seconds, '.', '_') . 's';
        }
        // Same image and speed, other direction
        while (isset($weathers[$code])) {
            $code .= '_bis';
        }
        $weathers[$code] = [$label, $image, $direction, $seconds];

        return $code;
    }
}
