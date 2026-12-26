<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use App\Service\Map\BoardChanges;
use App\Service\Map\BiomeEvents;
use App\Service\Map\CharacterMoveService;
use Classes\Player;
use Classes\View;
use Doctrine\DBAL\Connection;

/** Admin roster and lifecycle operations for registered cults. */
final class CultAdminService
{
    private Connection $connection;

    public function __construct()
    {
        $this->connection = EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return array<int,string> */
    public function affinityRecipients(): array
    {
        return $this->connection->fetchAllKeyValue(
            "SELECT p.id, CONCAT(p.name, ' · ', IF(p.player_type='npc','PNJ','Joueur'), ' #', COALESCE(p.display_id,p.id), ' · id ', p.id)
             FROM players p LEFT JOIN cults c ON c.god_id=p.id
             WHERE p.player_type IN ('real','npc') AND c.god_id IS NULL ORDER BY p.name,p.id"
        );
    }

    public function awardAffinity(int $god, int $player, int $amount, string $message): string
    {
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 1000) {
            throw new \InvalidArgumentException('Saisissez un message de 1 à 1 000 caractères.');
        }
        if (!$amount || abs($amount) > 2000000) {
            throw new \InvalidArgumentException('Indiquez un nombre entier positif ou négatif non nul entre −2 000 000 et 2 000 000.');
        }
        return $this->connection->transactional(static function (Connection $db) use ($god, $player, $amount, $message): string {
            ChoirAccessService::lock();
            $name = $db->fetchOne('SELECT p.name FROM players p JOIN cults c ON c.god_id=p.id WHERE p.id=?', [$god]);
            if ($name === false) {
                throw new \InvalidArgumentException('Culte introuvable.');
            }
            $recipient = $db->fetchAssociative(
                "SELECT p.name, c.id AS coords_id, c.plan, CONCAT_WS('_',c.x,c.y,c.z,c.plan) AS position,
                        EXISTS(SELECT 1 FROM players_options o WHERE o.player_id=p.id AND o.name IN ('incognitoMode','invisibleMode')) AS discreet
                   FROM players p LEFT JOIN coords c ON c.id=p.coords_id
                  WHERE p.id=? AND p.player_type IN ('real','npc') FOR UPDATE", [$player]
            );
            if (!$recipient || CultService::isGod($player)) {
                throw new \InvalidArgumentException('Choisissez un personnage dont l’affinité peut varier.');
            }
            ['delta'=>$delta, 'pending'=>$pending, 'notice'=>$notice] = PantheonService::adjustAffinity($player, $god, $amount);
            $subject = $recipient['name'].($delta > 0 ? ' gagne' : ' perd');
            $change = sprintf('%d affinité avec %s.', abs($delta), $name);
            $summary = $subject.' '.$change;
            $details = sprintf('<div class="action-details"><span data-self="%s">%s</span> %s</div>',
                $delta > 0 ? 'Vous gagnez' : 'Vous perdez', htmlspecialchars($subject), htmlspecialchars($change)
            );
            $event = [
                'player_id'=>$player, 'target_id'=>$player, 'time'=>time(),
                'plan'=>$recipient['discreet'] ? 'birdland' : ($recipient['plan'] ?? '-'),
                'coords_id'=>$recipient['coords_id'], 'coords_computed'=>$recipient['coords_id'] === null ? null : $recipient['position'],
            ];
            $db->insert('players_logs', $event + [
                'type'=>'special', 'text'=>nl2br(htmlspecialchars($message), false), 'hiddenText'=>$details,
            ]);
            if ($notice !== '') {
                $db->insert('players_logs', $event + ['type'=>'revelation', 'hiddenText'=>'', 'text'=>htmlspecialchars($name.' · '.$notice)]);
            }
            return $summary.($pending ? ' Variation en attente jusqu’à la découverte de la divinité.' : '');
        });
    }

    /** @return list<string> */
    public function plans(): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT plan FROM coords ORDER BY plan'
        ));
    }

    /** @return list<array{id:int,name:string,race:string}> */
    public function cultCandidates(bool $includeOtherRaces = false): array
    {
        $raceFilter = $includeOtherRaces ? '' : " AND p.race = 'dieu'";
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'race' => (string) $row['race'],
        ], $this->connection->fetchAllAssociative(
            "SELECT p.id, p.name, p.race
               FROM players p
              WHERE p.player_type = 'npc'{$raceFilter}
                AND NOT EXISTS (
                    SELECT 1 FROM cults o
                     WHERE o.god_id = p.id
                )
              ORDER BY p.name, p.id"
        ));
    }

    public function addCult(int $npcId): void
    {
        $npc = $this->connection->fetchAssociative(
            "SELECT p.id, p.name
               FROM players p
              WHERE p.id = ? AND p.player_type = 'npc'
                AND NOT EXISTS (
                    SELECT 1 FROM cults o
                     WHERE o.god_id = p.id
                )",
            [$npcId]
        );
        if ($npc === false) {
            throw new \InvalidArgumentException('Ce PNJ est introuvable ou possède déjà un culte.');
        }

        CultService::register($npcId);
        PlayerOptionsService::resetCache($npcId);
        BoardChanges::viewer($npcId);
        (new AuditService())->addAuditLog("CultAdminService::addCult #{$npcId} '{$npc['name']}'");
    }

    /** @param array{plan?: string, q?: string} $filters
     *  @return list<array{id:int,name:string,player_type:string,x:int,y:int,z:int,plan:string}>
     */
    public function listGods(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = $this->filterSql($filters);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'player_type' => (string) $row['player_type'],
            'x' => (int) $row['x'],
            'y' => (int) $row['y'],
            'z' => (int) $row['z'],
            'plan' => (string) $row['plan'],
        ], $this->connection->fetchAllAssociative(
            "SELECT p.id, p.name, p.player_type, c.x, c.y, c.z, c.plan
               FROM players p
               JOIN coords c ON c.id = p.coords_id
               {$where}
              ORDER BY p.name, p.id
              LIMIT {$limit} OFFSET {$offset}",
            $params
        ));
    }

    /** @param array{plan?: string, q?: string} $filters */
    public function countGods(array $filters = []): int
    {
        [$where, $params] = $this->filterSql($filters);

        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM players p JOIN coords c ON c.id = p.coords_id {$where}",
            $params
        );
    }

    /** @return array{id:int,name:string,player_type:string,x:int,y:int,z:int,plan:string}|null */
    public function getGod(int $id): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT p.id, p.name, p.player_type, c.x, c.y, c.z, c.plan
               FROM players p
               JOIN coords c ON c.id = p.coords_id
              WHERE p.id = ? AND {$this->cultSql()}",
            [$id]
        );

        return $row === false ? null : [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'player_type' => (string) $row['player_type'],
            'x' => (int) $row['x'],
            'y' => (int) $row['y'],
            'z' => (int) $row['z'],
            'plan' => (string) $row['plan'],
        ];
    }

    /** @return list<array{id:int,name:string,race:string,x:?int,y:?int,z:?int,plan:?string,affinity:int}> */
    public function followers(int $godId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'race' => (string) $row['race'],
            'x' => $row['x'] !== null ? (int) $row['x'] : null,
            'y' => $row['y'] !== null ? (int) $row['y'] : null,
            'z' => $row['z'] !== null ? (int) $row['z'] : null,
            'plan' => $row['plan'] !== null ? (string) $row['plan'] : null,
            'affinity' => (int) $row['affinity'],
        ], $this->connection->fetchAllAssociative(
            "SELECT p.id, p.name, p.race, pg.affinity, c.x, c.y, c.z, c.plan
               FROM players p
               JOIN accounts a ON a.player_id = p.id
               LEFT JOIN coords c ON c.id = p.coords_id
              JOIN player_gods pg ON pg.player_id=p.id WHERE pg.god_id = ? AND pg.affinity > 0 AND p.id <> ?
                AND p.player_type IN ('real', 'npc', 'tutorial')
                AND a.last_login_time >= ?
              ORDER BY p.name, p.id",
            [$godId, $godId, time() - INACTIVE_TIME]
        ));
    }

    /** @return list<array{id:int,name:string,x:int,y:int,z:int,plan:string,pv:int,contested:bool,counted:bool}> */
    public function altars(int $godId): array
    {
        $altarPv = (new RaceService())->getRaceByName('altar')?->getCarac('pv') ?? 0;
        $control = new AltarControlService();
        $seasonPlans = $control->seasonPlans();
        $contestedPlans = array_fill_keys($control->contestedPlans($seasonPlans), true);
        $countedPlans = array_fill_keys($seasonPlans, true);
        $rows = $this->connection->fetchAllAssociative(
            "SELECT p.id, p.name, c.x, c.y, c.z, c.plan, COALESCE(pb.n, 0) AS pv_bonus
               FROM players p
               JOIN coords c ON c.id = p.coords_id
               LEFT JOIN players_bonus pb ON pb.player_id = p.id AND pb.name = 'pv'
              WHERE p.player_type = 'building' AND p.race = 'altar' AND p.godId = ?
              ORDER BY c.plan, p.name, p.id",
            [$godId]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'counted' => isset($countedPlans[(string) $row['plan']]),
            'x' => (int) $row['x'],
            'y' => (int) $row['y'],
            'z' => (int) $row['z'],
            'plan' => (string) $row['plan'],
            'pv' => $altarPv + (int) $row['pv_bonus'],
            'contested' => isset($contestedPlans[(string) $row['plan']]),
        ], $rows);
    }

    public function create(string $name, int $x, int $y, int $z, string $plan): int
    {
        $name = $this->validateName($name);
        $coordsId = $this->coordsId($x, $y, $z, $plan);

        $id = (new NpcAdminService())->createPnj($name, 'dieu');
        $moved = (new CharacterMoveService($this->connection))->move($id, $coordsId, BiomeEvents::None);
        CultService::register($id);
        BoardChanges::cellId((int) $moved['from'], $coordsId);
        BoardChanges::viewer($id);

        (new AuditService())->addAuditLog("CultAdminService::create #{$id} '{$name}'");

        return $id;
    }

    public function update(int $id, string $name, int $x, int $y, int $z, string $plan): void
    {
        $god = $this->getGod($id);
        if ($god === null) {
            throw new \InvalidArgumentException("Aucun dieu #{$id}.");
        }

        $name = $this->validateName($name);
        $coordsId = $this->coordsId($x, $y, $z, $plan);
        $oldCoordsId = $coordsId;
        // Only a god is renamed and moved: a cult member of another race keeps both
        if ($this->connection->fetchOne("SELECT 1 FROM players WHERE id = ? AND race = 'dieu'", [$id]) !== false) {
            $this->connection->executeStatement('UPDATE players SET name = ? WHERE id = ?', [$name, $id]);
            DivineChantService::syncLabel($id);
            $oldCoordsId = (int) (new CharacterMoveService($this->connection))->move($id, $coordsId, BiomeEvents::None)['from'];
        }
        BoardChanges::cellId($oldCoordsId, $coordsId);
        BoardChanges::viewer($id);

        (new AuditService())->addAuditLog("CultAdminService::update #{$id} '{$name}'");
    }

    /** @return array{followers:int,altars:int} Remove the cult, preserving any underlying player account. */
    public function remove(int $id): array
    {
        $god = $this->getGod($id);
        if ($god === null) {
            throw new \InvalidArgumentException("Aucun dieu #{$id}.");
        }

        $memberIds = array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT player_id FROM player_gods WHERE god_id = ? AND player_id<>?',
            [$id,$id]
        ));
        $altarRows = $this->connection->fetchAllAssociative(
            "SELECT id, coords_id FROM players WHERE player_type = 'building' AND race = 'altar' AND godId = ?",
            [$id]
        );
        $altarCoords = array_map(static fn (array $row): int => (int) $row['coords_id'], $altarRows);

        $this->connection->transactional(function (Connection $connection) use ($id): void {
            ChoirAccessService::lock();
            $connection->delete('cults',['god_id'=>$id]);
            $chant = EntityManagerFactory::getEntityManager()->getRepository(\App\Entity\Effect::class)
                ->findOneBy(['name' => DivineChantService::key($id)]);
            if ($chant !== null) {
                (new EffectService())->deleteEffect($chant);
            }
            ChoirAccessService::sync();
            $connection->executeStatement('INSERT INTO pantheon_favorites (player_id,god_id)
                SELECT player_id,god_id FROM (
                    SELECT g.*,ROW_NUMBER() OVER(PARTITION BY player_id ORDER BY discovered_at,god_id) AS n
                    FROM player_gods g WHERE NOT EXISTS (SELECT 1 FROM pantheon_favorites f WHERE f.player_id=g.player_id)
                ) r WHERE n=1');
            $connection->executeStatement(
                "UPDATE players SET godId = 0, name = 'Autel'
                  WHERE player_type = 'building' AND race = 'altar' AND godId = ?",
                [$id]
            );
        });

        PlayerOptionsService::resetCache($id);
        BoardChanges::viewer($id);
        if ($altarCoords !== []) {
            BoardChanges::cellId(...$altarCoords);
        }
        foreach ($memberIds as $memberId) {
            BoardChanges::viewer($memberId);
        }

        @unlink(\App\View\Classement\FoiView::CACHE);
        Player::refresh_classements();

        (new AuditService())->addAuditLog(
            'CultAdminService::remove #' . $id . ' (' . count($memberIds) . ' fidèles, ' . count($altarRows) . ' autels)'
        );

        return ['followers' => count($memberIds), 'altars' => count($altarRows)];
    }

    /** @param array{plan?: string, q?: string} $filters
     *  @return array{0:string,1:list<int|string>}
     */
    private function filterSql(array $filters): array
    {
        $clauses = [$this->cultSql()];
        $params = [];
        if (($filters['plan'] ?? '') !== '') {
            $clauses[] = 'c.plan = ?';
            $params[] = $filters['plan'];
        }
        if (($filters['q'] ?? '') !== '') {
            $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
            if (preg_match('/^-?\d+$/', $filters['q'])) {
                $clauses[] = '(p.name LIKE ? OR p.id = ?)';
                array_push($params, $like, (int) $filters['q']);
            } else {
                $clauses[] = 'p.name LIKE ?';
                $params[] = $like;
            }
        }

        return ['WHERE ' . implode(' AND ', $clauses), $params];
    }

    private function cultSql(): string
    {
        return "EXISTS (SELECT 1 FROM cults o WHERE o.god_id = p.id)";
    }

    private function validateName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255) {
            throw new \InvalidArgumentException('Le nom du dieu doit contenir entre 1 et 255 caractères.');
        }

        return $name;
    }

    private function coordsId(int $x, int $y, int $z, string $plan): int
    {
        if (!in_array($plan, $this->plans(), true)) {
            throw new \InvalidArgumentException('Plan inconnu.');
        }

        $coordsId = View::get_coords_id((object) ['x' => $x, 'y' => $y, 'z' => $z, 'plan' => $plan]);
        if ($coordsId === null) {
            throw new \InvalidArgumentException('Impossible de créer la position choisie.');
        }

        return (int) $coordsId;
    }
}
