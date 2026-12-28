<?php

namespace App\Service;

use App\Database\QueryCache;
use App\Entity\Race;
use App\Enum\EntityCategory;
use App\Factory\EntityManagerFactory;
use RuntimeException;

/**
 * Single gateway to race definitions, now stored in the DB (races,
 * race_starter_actions, race_spells) instead of datas/*\/races/*.json.
 *
 * Race lookups happen on hot paths (Player::get_caracs on every request), so
 * loaded entities are kept in a per-request cache.
 */
class RaceService
{
    private const DEFAULT_COLOR = '#000000';
    private const DEFAULT_MAX_MVT = 4;

    /** Le rouge sang du voile de blessure historique. */
    public const DEFAULT_WOUND_COLOR = '#770001';

    /** @var array<string, Race|null> Per-request cache, keyed by lowercase race name. */
    private static array $cache = [];

    /** @var array<string, string>|null race name => image folder, per request */
    private static ?array $imageDirs = null;

    /** @var Race[]|null every row, per request: hydrating 200+ races costs more than any query on them */
    private static ?array $all = null;

    /** The manager $all came from — the tests switch databases mid-process. */
    private static ?\Doctrine\ORM\EntityManagerInterface $allFrom = null;

    private $entityManager;

    public function __construct()
    {
        $this->entityManager = EntityManagerFactory::getEntityManager();
    }

    /**
     * Returns a Race entity that matches the given name (the lowercase code
     * stored in players.race), or null if not found.
     */
    /**
     * The sprite a scenery type wears, borrowed from a placed instance.
     *
     * A type carries no image of its own, and decor lives in img/foregrounds
     * rather than the wall stock the other structures use.
     */
    public function sceneryAvatar(string $name): ?string
    {
        $avatar = $this->entityManager->getConnection()->fetchOne(
            "SELECT avatar FROM players
              WHERE race = ? AND player_type = 'scenery' AND avatar <> ''
              LIMIT 1",
            [$name]
        );

        return $avatar === false ? null : (string) $avatar;
    }

    /**
     * Reads these races at once, for getRaceByName() to answer from.
     *
     * @param array<string> $names
     */
    public function preload(array $names): void
    {
        $missing = array_diff(array_unique(array_map('strtolower', $names)), array_keys(self::$cache));
        if ($missing === []) {
            return;
        }
        self::$cache += array_fill_keys($missing, null);
        foreach ($this->entityManager->getRepository(Race::class)->findBy(['name' => array_values($missing)]) as $race) {
            self::$cache[strtolower((string) $race->getName())] = $race;
        }
    }

    public function getRaceByName(string $name): ?Race
    {
        $name = strtolower($name);

        if (!array_key_exists($name, self::$cache)) {
            self::$cache[$name] = $this->entityManager
                ->getRepository(Race::class)
                ->findOneBy(['name' => $name]);
        }

        return self::$cache[$name];
    }

    /**
     * Full race data in the shape the race JSON files used to have — the
     * historical read model most call sites consume (->name is the display
     * label, ->text the lore, ->actions/->spells the name lists,
     * ->actionsPack their union).
     */
    public function getRaceData(string $raceName): ?object
    {
        $race = $this->getRaceByName($raceName);
        if ($race === null) {
            return null;
        }

        return (object) array_merge(
            [
                'name' => $race->getLabel(),
                'text' => $race->getDescription(),
                'bgColor' => $race->getBgColor(),
                'color' => $race->getColor(),
                'faction' => $race->getFaction(),
                'plan' => $race->getPlan(),
                'actions' => $race->getStarterActionNames(),
                'spells' => $race->getSpellNames(),
                'actionsPack' => $race->getActionsPackNames(),
            ],
            $race->ownCaracs()
        );
    }

    /**
     * Returns the colour used to display a race-gated action/passive name.
     * Empty races (all races / "commun") and unknown races fall back to black.
     */
    public static function getRaceColor(?string $race): string
    {
        if (empty($race)) {
            return self::DEFAULT_COLOR;
        }

        $entity = (new self())->getRaceByName($race);

        return $entity ? $entity->getBgColor() : self::DEFAULT_COLOR;
    }

    /**
     * Teinte du voile de blessure de la race (rouge sang par défaut,
     * bronze pour un type structure par exemple). Race inconnue ou
     * vide : le rouge historique.
     */
    public function getRaceWoundColor(?string $raceName): string
    {
        $race = $raceName !== null && $raceName !== '' ? $this->getRaceByName($raceName) : null;

        return $race ? $race->getWoundColor() : self::DEFAULT_WOUND_COLOR;
    }

    /**
     * @return string[] Noms des races STRUCTURE qui ne bloquent pas le
     *                  passage (table…) — le déplacement et le damier
     *                  les laissent traverser.
     */
    public function getPassableStructureNames(): array
    {
        // A road never blocks, whatever its column says (RouteType)
        return $this->structuresWhere(static fn (array $type): bool => !$type['blocks_passage'] || $type['type_kind'] === 'route');
    }

    /**
     * Les types dont la fermeture décide du PASSAGE : les portes.
     *
     * Fermer ne veut pas dire la même chose partout, et cela ne se DÉDUIT pas :
     *
     *  - un ÉDIFICE fermé cesse de rendre ses services — on n'a jamais marché
     *    à travers une taverne, ouverte ou non ;
     *  - un COFFRE fermé retient son contenu — son couvercle n'a jamais laissé
     *    passer personne non plus ;
     *  - une PORTE fermée barre le chemin, et c'est tout ce qu'elle ajoute au
     *    mur qu'elle perce.
     *
     * A door is its own structure nature ('porte'), next to édifice and
     * obstacle.
     *
     * @return string[] noms des races dont l'ouverture décide du passage
     */
    public function getDoorRaceNames(): array
    {
        return $this->structuresWhere(static fn (array $type): bool => $type['structure_nature'] === Race::NATURE_DOOR && $type['lockable']);
    }

    /**
     * Every type's flags, without its entity: each step asks which types
     * let through, and building them all to tell took a third of it.
     *
     * @return array<string, array{kind: string, type_kind: string, structure_nature: string, blocks_passage: int, lockable: int, bgColor: string}> by name
     */
    private function flags(): array
    {
        return QueryCache::remember(['races'], 'races:flags', fn (): array => $this->entityManager->getConnection()->fetchAllAssociativeIndexed(
            'SELECT name, kind, type_kind, structure_nature, blocks_passage, lockable, bgColor FROM races ORDER BY BINARY name'
        ));
    }

    /**
     * @param callable(array<string, mixed>): bool $test on flags()
     * @return list<string>
     */
    private function structuresWhere(callable $test): array
    {
        return array_map('strval', array_keys(array_filter(
            $this->flags(),
            static fn (array $type): bool => $type['kind'] === EntityCategory::Structure->value && $test($type)
        )));
    }

    /**
     * @return string[] Noms des races — toutes sortes — qui arrêtent les
     *                  projectiles : les structures par défaut (murs…),
     *                  et toute race de personnage cochée explicitement
     *                  (une race massive peut faire écran ; par défaut
     *                  les tirs passent au-dessus des personnages).
     */
    public function getProjectileBlockingRaceNames(): array
    {
        $names = [];
        foreach ($this->getAllRaces() as $race) {
            if ($race->blocksProjectiles()) {
                $names[] = $race->getName();
            }
        }

        return $names;
    }

    /**
     * Returns the max movement points for a race.
     */
    public function getRaceMaxMvt(string $raceName): int
    {
        $race = $this->getRaceByName($raceName);

        return $race ? $race->getCarac('mvt') : self::DEFAULT_MAX_MVT;
    }

    /**
     * Races offered at registration (replaces the RACES constant).
     *
     * `playable` says a type may be *driven*; `hidden` says it is not put in
     * front of a player. Registration needs both answers, because they are
     * about to stop coinciding: a playable building type is driven through
     * faction access, never registered as and never listed as a player, so it
     * carries `playable` and `hidden` together.
     *
     * @return Race[]
     */
    public function getPlayableRaces(): array
    {
        return array_values(array_filter(
            $this->getAllRaces(),
            /* A playable building type is driven from its faction, never registered as */
            static fn (Race $race): bool => $race->getPlayable() && !$race->getHidden() && !$race->isStructureKind()
        ));
    }

    /**
     * Every race the game knows, PNJ/system ones included (replaces the
     * RACES_EXT constant).
     *
     * @return Race[]
     */
    public function getAllRaces(): array
    {
        if (self::$all === null || self::$allFrom !== $this->entityManager) {
            self::$all = $this->entityManager->getRepository(Race::class)->findBy([], ['id' => 'ASC']);
            self::$allFrom = $this->entityManager;
        }

        return self::$all;
    }

    /**
     * @return string[] Lowercase names of playable races (RACES replacement
     *                  for in_array()-style validation and select lists).
     */
    public function getPlayableRaceNames(): array
    {
        return array_map(static fn (Race $race): string => $race->getName(), $this->getPlayableRaces());
    }

    /**
     * @return string[] Lowercase names of all races (RACES_EXT replacement).
     */
    public function getAllRaceNames(): array
    {
        return array_map(static fn (Race $race): string => $race->getName(), $this->getAllRaces());
    }

    /**
     * Rows of the given GameEntity branch (races.kind): 'character' for
     * player/PNJ races, 'structure' for building/unique-object types.
     *
     * @return Race[]
     */
    public function getRacesByKind(string $kind): array
    {
        $races = array_filter($this->getAllRaces(), static fn (Race $race): bool => $race->getKind() === $kind);
        usort($races, static fn (Race $a, Race $b): int => strcmp($a->getName(), $b->getName()));

        return $races;
    }

    /**
     * Names of the structure types of a family (Race::FAMILY_BUILDING or
     * FAMILY_SCENERY) kept out of the tiled / Tiled palettes.
     *
     * @return array<string, true>
     */
    public function tiledHiddenNames(string $family): array
    {
        $hidden = [];
        foreach ($this->getRacesByKind('structure') as $race) {
            if ($race->isTiledHidden() && $race->familyKey() === $family) {
                $hidden[$race->getName()] = true;
            }
        }

        return $hidden;
    }

    /**
     * Building family only: scenery, resource and plant types also carry
     * kind='structure', so getRacesByKind('structure') is wider than this.
     *
     * @return Race[]
     */
    public function getBuildingTypes(): array
    {
        return array_values(array_filter(
            $this->getRacesByKind('structure'),
            static fn (Race $race): bool => $race->familyKey() === Race::FAMILY_BUILDING
        ));
    }

    /**
     * @return string[] Lowercase names of character-kind races — what PNJ
     *                  creation and other character flows must list instead
     *                  of getAllRaceNames() now that structure types share
     *                  the table.
     */
    public function getCharacterRaceNames(): array
    {
        return array_map(
            static fn (Race $race): string => $race->getName(),
            $this->getRacesByKind(EntityCategory::Character->value)
        );
    }

    /**
     * @return array<string, string> race name => bgColor, for every race.
     *                               Used by map layer rendering (one query
     *                               instead of one per player row).
     */
    public function getBgColorMap(): array
    {
        return array_map(static fn (array $type): string => (string) $type['bgColor'], $this->flags());
    }

    /**
     * @return array<string, string> race name => folder under img/ where the
     *                               type's pictures live ({@see Race::imageDir()}).
     *                               Memoised: the board asks per entity row.
     */
    public function getImageDirMap(): array
    {
        if (self::$imageDirs === null) {
            self::$imageDirs = [];
            $families = $this->entityManager->getClassMetadata(Race::class)->discriminatorMap;
            $dirs = array_map(static fn (string $family): string => (new $family())->imageDir(), $families);
            foreach ($this->flags() as $name => $type) {
                self::$imageDirs[$name] = $dirs[$type['type_kind']];
            }
        }

        return self::$imageDirs;
    }

    /**
     * Replace a race's starter-action and spell lists (admin edit). Plain SQL
     * delete+insert: entries are name strings without FK identity, and this
     * sidesteps ORM insert-before-delete collisions on the unique key.
     *
     * @param string[] $starterActions
     * @param string[] $spells
     */
    public function replaceNameLists(Race $race, array $starterActions, array $spells): void
    {
        $connection = $this->entityManager->getConnection();

        foreach (['race_starter_actions' => $starterActions, 'race_spells' => $spells] as $table => $names) {
            $names = array_values(array_unique(array_filter(array_map('trim', $names))));

            $connection->executeStatement("DELETE FROM {$table} WHERE race_id = ?", [$race->getId()]);
            foreach ($names as $position => $name) {
                $connection->executeStatement(
                    "INSERT INTO {$table} (race_id, name, position) VALUES (?, ?, ?)",
                    [$race->getId(), $name, $position]
                );
            }
        }

        // The identity-mapped entity still holds the pre-edit collections;
        // refresh so same-request readers see the new lists.
        $this->entityManager->refresh($race);
        self::clearCache();
    }

    /**
     * Persist a (new or edited) race and drop the request cache.
     */
    public function save(Race $race): void
    {
        $this->entityManager->persist($race);
        $this->entityManager->flush();
        self::clearCache();
        \App\Service\Map\BoardChanges::world();
    }

    /**
     * Nombre de personnages (joueurs ET PNJ, ids négatifs compris) dont
     * players.race référence cette race — le garde-fou de la suppression.
     */
    public function countPlayersUsingRace(string $name): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM players WHERE race = ?',
            [strtolower($name)]
        );
    }

    /**
     * Personnages par race en une requête (la liste admin l'affiche pour
     * toutes les races sans une requête par ligne), ventilés joueurs réels /
     * PNJ (player_type), avec le sous-compte des joueurs inactifs — même
     * seuil que partout ailleurs : pas de connexion depuis INACTIVE_TIME
     * (PlayerService::isInactiveSince, SkillStatsService).
     *
     * @return array<string, array{players: int, inactive: int, npcs: int}>
     */
    public function countCharactersByRaceName(): array
    {
        // Seuil calculé ici (jamais une entrée utilisateur) : inlinable
        $cutoff = time() - INACTIVE_TIME;

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT p.race,
                    COALESCE(SUM(p.player_type = 'real'), 0) AS players,
                    COALESCE(SUM(p.player_type = 'real' AND COALESCE(a.last_login_time, 0) < {$cutoff}), 0) AS inactive,
                    COALESCE(SUM(p.player_type = 'npc'), 0) AS npcs
             FROM players p LEFT JOIN accounts a ON a.player_id = p.id GROUP BY p.race"
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['race']] = [
                'players'  => (int) $row['players'],
                'inactive' => (int) $row['inactive'],
                'npcs'     => (int) $row['npcs'],
            ];
        }

        return $counts;
    }

    /**
     * Supprime une race qu'aucun personnage ne référence. players.race étant
     * une colonne texte sans contrainte, une suppression avec des personnages
     * restants les laisserait avec une race fantôme (stats nulles, couleurs
     * par défaut) — refusée. Les listes (race_starter_actions, race_spells)
     * partent en cascade ; les tables de jointure race_actions/race_recipes
     * sont nettoyées par l'ORM (côté propriétaire).
     *
     * @throws RuntimeException quand des personnages utilisent encore la race
     */
    public function deleteRace(Race $race): void
    {
        $players = $this->countPlayersUsingRace($race->getName());
        if ($players > 0) {
            throw new RuntimeException($race->isStructureKind()
                ? sprintf(
                    'Le type « %s » est encore utilisé par %d entité(s) — posées sur le plateau ou remisées aux limbes — retirez-les avant de le supprimer.',
                    $race->getName(),
                    $players
                )
                : sprintf(
                    'La race « %s » est encore utilisée par %d personnage(s) — retirez-les ou masquez la race au lieu de la supprimer.',
                    $race->getName(),
                    $players
                ));
        }

        $this->entityManager->remove($race);
        $this->entityManager->flush();
        self::clearCache();
        \App\Service\Map\BoardChanges::world();
    }

    /**
     * Drop the per-request cache (after admin edits or in tests).
     */
    public static function clearCache(): void
    {
        self::$cache = [];
        self::$imageDirs = null;
        self::$all = null;
        self::$allFrom = null;
    }
}
