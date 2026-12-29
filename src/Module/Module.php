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
    case BiomesBuilding = 'biomes_building';
    case Monsters = 'monsters';
    case Cooking = 'cooking';
    case Notebook = 'notebook';
    case Materials = 'materials';
    case SolidGround = 'solid_ground';
    case DigLimits = 'dig_limits';
    case LevelFalls = 'level_falls';
    case LevelLowerView = 'level_lower_view';
    case LevelProjection = 'level_projection';
    case GroundNotices = 'ground_notices';
    case FrenchSpacing = 'french_spacing';
    case BoardV2 = 'board_v2';

    public function label(): string
    {
        return match ($this) {
            self::Tutorial => 'Tutoriel',
            self::Biomes => 'Biomes',
            self::BiomesDisplay => 'Biomes : affichage',
            self::BiomesCrossing => 'Biomes : entrée et sortie',
            self::BiomesGrowth => 'Biomes : pousse',
            self::BiomesWeather => 'Biomes : météo',
            self::BiomesBuilding => 'Biomes : construction',
            self::Monsters => 'Monstres',
            self::Cooking => 'Cuisine',
            self::Notebook => 'Carnet de découvertes',
            self::Materials => 'Matières à creuser',
            self::SolidGround => 'Cases pleines : obstacles',
            self::DigLimits => 'Limites de creusage',
            self::LevelFalls => 'Niveaux : chutes',
            self::LevelLowerView => 'Niveaux : vue du dessous',
            self::LevelProjection => 'Niveaux : vue en projection',
            self::GroundNotices => 'Éléments au sol : message détaillé',
            self::FrenchSpacing => 'Ponctuation française',
            self::BoardV2 => 'Nouveau plateau',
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
            self::BiomesBuilding => 'L\'interdiction de construire dans certains biomes.',
            self::Monsters => 'Des monstres contrôlés par le jeu apparaissent la nuit dans les biomes. Ils se promènent, repèrent les joueurs,'
                . ' puis les poursuivent ou s\'enfuient. Quand ils meurent, les joueurs récupèrent leur butin. Un cron joue leurs tours toutes les heures.'
                . ' Désactivé : aucun nouveau monstre n\'apparaît, et ceux qui sont déjà sur la carte ne bougent plus.',
            self::Cooking => 'Près d\'un feu de camp, le joueur mélange des ingrédients pour découvrir des plats et des élixirs.'
                . ' Désactivé : le bouton « Cuisiner » disparaît, mais les joueurs peuvent encore manger les plats déjà cuisinés.',
            self::Notebook => 'Un carnet dans le menu du joueur, avec les créatures qu\'il a observées et chassées, les lieux qu\'il a visités'
                . ' (si "Biomes : entrée et sortie" est activé) et ses plats (si "Cuisine" est activé). Désactivé : le bouton disparaît'
                . ' et le jeu n\'ajoute plus rien au carnet. Le livre de cuisine reste disponible près d\'un feu de camp.',
            self::Materials => 'Ce qui remplit une case et qu\'il faut creuser (terre, roche…) : matières peintes dans Tiled à tous les niveaux,'
                . ' ou matière par défaut d\'un biome sous terre.'
                . ' Chacune a son image, ce qu\'on trouve en la creusant, ou l\'interdiction de la creuser.'
                . ' Pour qu\'elle arrête les tirs, activer aussi "Cases pleines : obstacles". Désactivé : le sous-sol est en roche noire.',
            self::SolidGround => 'Une case à creuser (matière, ou case sans sol sous terre) est un obstacle : elle arrête les tirs et les poussées, et on ne peut rien'
                . ' y construire avant de la creuser. Désactivé : les tirs la traversent.',
            self::DigLimits => 'Le jeu interdit de creuser quand il y a déjà trop de galeries autour, creusées par les joueurs ou dessinées dans Tiled (limite réglée sur la matière)'
                . ' ou dans le biome à ce niveau (part maximum réglée sur le type de biome). Les murs construits par les joueurs augmentent la limite locale. Les admins suivent les mêmes règles.',
            self::LevelFalls => 'En hauteur, un pas vers une case sans sol fait tomber le personnage jusqu\'au premier sol en dessous,'
                . ' après confirmation. Une poussée fait tomber sans confirmation. Les dégâts : un nombre par niveau (réglé sur l\'accueil de'
                . ' l\'admin), moins un jet d\'Agilité et l\'Endurance, puis les effets portés ; tomber sur quelqu\'un partage les dégâts avec celui-ci.'
                . ' Désactivé : seuls les volants peuvent aller sur une case sans sol.',
            self::LevelLowerView => 'En hauteur, une case sans sol montre ce qu\'il y a en dessous : le sol, les éléments et les personnages'
                . ' du premier niveau qui a un sol, plus petits et plus sombres selon la profondeur. On ne peut pas agir dessus.',
            self::LevelProjection => 'En hauteur, le bouton « Vue en projection » de l\'affichage du plateau incline la vue : le niveau du joueur'
                . ' et ceux du dessous s\'empilent comme des étages, chacun limité à la perception, avec son cadre et son numéro.'
                . ' On règle l\'écartement et la rotation. On ne peut agir que sur son propre niveau.',
            self::GroundNotices => 'Après un pas sur un élément (lave, boue, eau…), la fenêtre affiche l\'effet, son icône'
                . ' et sa durée. Désactivé : elle n\'affiche que les points perdus ou gagnés et les effets annulés.',
            self::FrenchSpacing => 'Dans les fenêtres de message, la ponctuation ! ? : ; reste sur la même ligne'
                . ' que le mot qui la précède.',
            self::BoardV2 => 'Le plateau en cours de construction, à côté du plateau actuel : le jeu sert ce que voit le'
                . ' personnage sous forme de données (api/board/view.php). Désactivé : le point d\'accès refuse de répondre.',
        };
    }

    /** The module this one needs; off while it is off. */
    public function parent(): ?self
    {
        return match ($this) {
            self::BiomesDisplay, self::BiomesCrossing, self::BiomesGrowth, self::BiomesWeather,
            self::BiomesBuilding, self::Monsters => self::Biomes,
            self::DigLimits => self::Materials,
            self::LevelProjection => self::LevelLowerView,
            default => null,
        };
    }

    /** Whether it can be on for a few players only. The map, the night and combat rules belong to everyone. */
    public function hasTesters(): bool
    {
        return !in_array($this, [
            self::Biomes, self::BiomesGrowth, self::BiomesBuilding, self::Monsters, self::Materials, self::SolidGround, self::DigLimits, self::LevelFalls,
        ], true);
    }
}
