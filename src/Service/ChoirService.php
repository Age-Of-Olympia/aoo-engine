<?php
namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class ChoirService
{
    private const NOUNS = [
        'Murmure' => 'm', 'Écho' => 'm', 'Souffle' => 'm', 'Chant' => 'm',
        'Soupir' => 'm', 'Serment' => 'm', 'Cantique' => 'm', 'Appel' => 'm',
        'Chuchotement' => 'm', 'Présage' => 'm',
        'Voix' => 'f', 'Prière' => 'f', 'Louange' => 'f', 'Litanie' => 'f',
        'Mélodie' => 'f', 'Incantation' => 'f', 'Plainte' => 'f', 'Invocation' => 'f',
        'Prophétie' => 'f', 'Résonance' => 'f',
    ];

    // Masculine form => feminine form, including invariant expressions.
    private const QUALIFIERS = [
        'lointain' => 'lointaine', 'vibrant' => 'vibrante', 'du soir' => 'du soir',
        'céleste' => 'céleste', 'discret' => 'discrète', 'liturgique' => 'liturgique',
        'ancestral' => 'ancestrale', 'mystérieux' => 'mystérieuse', 'oublié' => 'oubliée',
        'éternel' => 'éternelle', 'sacré' => 'sacrée', 'ancien' => 'ancienne',
        'secret' => 'secrète', 'voilé' => 'voilée', 'solennel' => 'solennelle',
        'ardent' => 'ardente', 'doux' => 'douce', 'furtif' => 'furtive',
        'errant' => 'errante', 'profond' => 'profonde', 'cristallin' => 'cristalline',
        'envoûtant' => 'envoûtante', 'serein' => 'sereine', 'tremblant' => 'tremblante',
        'nocturne' => 'nocturne', 'mystique' => 'mystique', 'funèbre' => 'funèbre',
        'de l’aube' => 'de l’aube', 'des brumes' => 'des brumes', 'des étoiles' => 'des étoiles',
    ];

    private static function mortalVoice(): string
    {
        $nouns = array_keys(self::NOUNS);
        $qualifiers = array_keys(self::QUALIFIERS);
        $noun = $nouns[random_int(0, count($nouns) - 1)];
        $qualifier = $qualifiers[random_int(0, count($qualifiers) - 1)];

        return $noun . ' ' . (self::NOUNS[$noun] === 'f' ? self::QUALIFIERS[$qualifier] : $qualifier);
    }

    /** @return list<array<string,mixed>> */
    public static function exchange(int $player,int $god,int $after=0,?string $body=null): array
    {
        return CultService::db()->transactional(static function(Connection $db) use ($player,$god,$after,$body) {
            $cult=$db->fetchAssociative('SELECT color FROM cults WHERE god_id=? FOR UPDATE',[$god]);
            $v=PantheonSettingsService::all();
            $name=$db->fetchOne('SELECT p.name FROM player_gods g JOIN players p ON p.id=g.god_id
                JOIN choir_access_periods a ON a.player_id=g.player_id AND a.god_id=g.god_id AND a.ends IS NULL
                WHERE g.player_id=? AND g.god_id=? AND g.affinity>=?',[$player,$god,$v['choir']]);
            if (!$cult || $name===false) {
                throw new \DomainException('Accès au Chœur fermé.');
            }
            if ($body!==null) {
                $body=trim($body);
                if ($body==='' || mb_strlen($body)>1500) {
                    throw new InvalidArgumentException('Le message doit contenir de 1 à 1 500 caractères.');
                }
                $db->executeStatement("INSERT IGNORE INTO choir_throttle VALUES (?,'2000-01-01')",[$player]);
                if (!$db->executeStatement('UPDATE choir_throttle SET last_send=UTC_TIMESTAMP(6)
                    WHERE player_id=? AND last_send<=UTC_TIMESTAMP(6)-INTERVAL 5 SECOND',[$player])) {
                    throw new InvalidArgumentException('Patientez cinq secondes entre deux messages.');
                }
                $db->executeStatement('UPDATE choir_sequences SET seq=seq+1 WHERE god_id=?',[$god]);
                $divine=$player===$god;
                $db->executeStatement('INSERT INTO choir_messages(god_id,seq,sent,player_id,voice,color,body)
                    SELECT god_id,seq,UTC_TIMESTAMP(6),?,?,?,? FROM choir_sequences WHERE god_id=?',
                    [$player,$divine?$name:self::mortalVoice(),$divine?$cult['color']:null,$body,$god]);
            }
            $days=$v['days'];
            $visible="m.god_id=? AND m.sent>UTC_TIMESTAMP(6)-INTERVAL $days DAY
                AND EXISTS (SELECT 1 FROM choir_access_periods a WHERE a.player_id=? AND a.god_id=m.god_id
                AND m.seq>=a.starts AND (a.ends IS NULL OR m.seq<a.ends))";
            $order=$after===0?'DESC':'ASC';
            $rows=$db->fetchAllAssociative("SELECT m.seq,m.voice,m.color,m.body,
                TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),m.sent+INTERVAL $days DAY) ttl
                FROM choir_messages m WHERE $visible AND m.seq>? ORDER BY m.seq $order LIMIT 100",[$god,$player,$after]);
            return $after===0?array_reverse($rows):$rows;
        });
    }

    public static function archive(): int
    {
        $days=PantheonSettingsService::all()['days'];
        return CultService::db()->transactional(static function(Connection $db) use ($days) {
            $batch=$db->fetchAllAssociative("SELECT * FROM choir_messages WHERE sent<=UTC_TIMESTAMP(6)-INTERVAL $days DAY
                ORDER BY sent LIMIT 250 FOR UPDATE");
            foreach ($batch as $row) {
                $db->insert('choir_messages_archive',$row);
                $db->delete('choir_messages',['god_id'=>$row['god_id'],'seq'=>$row['seq']]);
            }
            return count($batch);
        });
    }
}
