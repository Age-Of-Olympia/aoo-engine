<?php

namespace App\Module;

/**
 * A complete game feature an admin turns on or off, server by server.
 *
 * The code lists the modules; the `modules` table only holds their state
 * (Modules). A module stays here once its feature ships: it is not a
 * temporary flag. A module with a parent needs it on: the parent is the
 * master switch of its parts.
 */
enum Module: string
{
    case Tutorial = 'tutorial';
    case Biomes = 'biomes';
    case BiomesDisplay = 'biomes_display';
    case BiomesCrossing = 'biomes_crossing';
    case BiomesGrowth = 'biomes_growth';
    case BiomesWeather = 'biomes_weather';
    case SolidGround = 'solid_ground';
    case GroundNotices = 'ground_notices';
    case FrenchSpacing = 'french_spacing';

    public function label(): string
    {
        return match ($this) {
            self::Tutorial => 'Tutoriel',
            self::Biomes => 'Biomes',
            self::BiomesDisplay => 'Biomes : affichage',
            self::BiomesCrossing => 'Biomes : entrée et sortie',
            self::BiomesGrowth => 'Biomes : pousse',
            self::BiomesWeather => 'Biomes : météo',
            self::SolidGround => 'Sous-sol plein',
            self::GroundNotices => 'Éléments au sol : message détaillé',
            self::FrenchSpacing => 'Ponctuation française',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Tutorial => 'Le tutoriel des nouveaux joueurs. Désactivé : seuls les testeurs y ont accès.',
            self::Biomes => 'Des zones de la carte avec leurs propres règles. Activé seul : les admins créent et dessinent'
                . ' les biomes, les joueurs ne voient aucune différence. Désactivé : les autres modules Biomes'
                . ' sont coupés aussi, et les biomes restent en base.',
            self::BiomesDisplay => 'Le nom du biome dans le bandeau du joueur et dans le panneau de case.',
            self::BiomesCrossing => 'Le message et l\'effet quand un personnage entre dans un biome ou en sort.'
                . ' À la désactivation, le jeu retire les effets qui devaient durer jusqu\'à la sortie.',
            self::BiomesGrowth => 'Les plantes que le cron de la nuit fait pousser dans les biomes.'
                . ' Désactivé : seuls les déclencheurs grow et les graines font pousser.',
            self::BiomesWeather => 'La météo du biome à la place de celle du plan. Une marque meteo_ posée sur la case'
                . ' reste prioritaire.',
            self::SolidGround => 'Sous terre, une case sans sol est un obstacle : elle arrête les tirs et les poussées, et on ne peut rien'
                . ' y construire avant de la creuser. Désactivé : les tirs la traversent.',
            self::GroundNotices => 'Après un pas sur un élément (lave, boue, eau…), la fenêtre affiche l\'effet, son icône'
                . ' et sa durée. Désactivé : elle n\'affiche que les points perdus ou gagnés et les effets annulés.',
            self::FrenchSpacing => 'Dans les fenêtres de message, la ponctuation ! ? : ; reste sur la même ligne'
                . ' que le mot qui la précède.',
        };
    }

    /** The module this one needs; off while it is off. */
    public function parent(): ?self
    {
        return match ($this) {
            self::BiomesDisplay, self::BiomesCrossing, self::BiomesGrowth, self::BiomesWeather => self::Biomes,
            default => null,
        };
    }

    /** Whether it can be on for a few players only. The map, the night and combat rules belong to everyone. */
    public function hasTesters(): bool
    {
        return !in_array($this, [self::Biomes, self::BiomesGrowth, self::SolidGround], true);
    }
}
