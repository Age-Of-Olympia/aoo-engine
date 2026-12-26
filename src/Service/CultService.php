<?php
namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class CultService
{
    public static function db(): Connection
    {
        return EntityManagerFactory::getEntityManager()->getConnection();
    }

    public static function isGod(int $id): bool
    {
        return (bool) self::db()->fetchOne('SELECT 1 FROM cults WHERE god_id=?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public static function getCult(int $id): ?array
    {
        return self::db()->fetchAssociative('SELECT * FROM cults WHERE god_id=?', [$id]) ?: null;
    }

    /** @return array<int,string> */
    public static function getGods(): array
    {
        return self::db()->fetchAllKeyValue('SELECT p.id,p.name FROM cults c JOIN players p ON p.id=c.god_id ORDER BY p.name,p.id');
    }

    /** @return array<string,mixed>|null */
    public static function getCultByTemenos(int $id): ?array
    {
        return self::db()->fetchAssociative('SELECT * FROM cults WHERE temenos_id=?', [$id]) ?: null;
    }

    public static function isTemenos(int $id): bool
    {
        return (bool) self::db()->fetchOne("SELECT 1 FROM players WHERE id=? AND race='temenos' AND player_type='building'", [$id]);
    }

    public static function register(int $id): void
    {
        self::db()->transactional(static function (Connection $db) use ($id) {
            $db->insert('cults',['god_id'=>$id]);
            DivineChantService::syncLabel($id);
            $db->executeStatement('INSERT IGNORE INTO choir_sequences(god_id) VALUES (?)',[$id]);
            $db->delete('player_gods',['player_id'=>$id]);
            $db->delete('pending_god_penalties',['player_id'=>$id]);
            $db->insert('player_gods',['player_id'=>$id,'god_id'=>$id,'affinity'=>1000,'max_affinity'=>1000]);
            RevelationService::unlock($id, $id);
            $db->insert('pantheon_favorites',['player_id'=>$id,'god_id'=>$id]);
            ChoirAccessService::sync($id);
        });
    }

    /** @return list<array<string,mixed>> */
    public static function temples(): array
    {
        return self::db()->fetchAllAssociative("SELECT p.id,p.name,c.x,c.y,c.z,c.plan,k.god_id
            FROM players p JOIN coords c ON c.id=p.coords_id JOIN buildings b ON b.player_id=p.id
            JOIN races r ON r.name=p.race LEFT JOIN players_bonus v ON v.player_id=p.id AND v.name='pv'
            LEFT JOIN cults k ON k.temenos_id=p.id
            WHERE p.race='temenos' AND p.player_type='building' AND b.build_state='built'
            AND r.pv+COALESCE(v.n,0)>0 AND NOT EXISTS(SELECT 1 FROM construction_sites WHERE player_id=p.id)
            ORDER BY c.plan,p.name,p.id");
    }

    /** @param array<string,mixed>|null $chant */
    public static function configure(int $god, ?int $temple, string $color, ?array $chant = null): void
    {
        self::db()->transactional(static function (Connection $db) use ($god,$temple,$color,$chant) {
            $old=$db->fetchAssociative('SELECT * FROM cults WHERE god_id=? FOR UPDATE',[$god]);
            if (!$old) {
                throw new InvalidArgumentException('Culte introuvable.');
            }
            if (!preg_match('/^#[0-9a-fA-F]{6}$/D', $color)) {
                throw new InvalidArgumentException('Couleur du culte invalide (format attendu #RRGGBB).');
            }
            if ($temple !== null) {
                $db->fetchOne('SELECT id FROM players WHERE id=? FOR UPDATE',[$temple]);
                $row=array_column(self::temples(),null,'id')[$temple] ?? null;
                if (!$row || ($row['god_id']!==null && (int)$row['god_id']!==$god)) {
                    throw new InvalidArgumentException('Temenos indisponible.');
                }
            }
            $db->update('cults',['temenos_id'=>$temple,'color'=>$color],['god_id'=>$god]);
            if ($chant !== null) {
                DivineChantService::configure($god, $chant);
            }
            foreach (array_filter([$old['temenos_id'],$temple]) as $id) {
                Map\BoardChanges::viewer((int)$id);
                Map\BoardChanges::cellId((int)$db->fetchOne('SELECT coords_id FROM players WHERE id=?',[$id]));
            }
            (new AuditService())->addAuditLog("Culte #$god Temenos #$temple couleur $color");
        });
    }
}
