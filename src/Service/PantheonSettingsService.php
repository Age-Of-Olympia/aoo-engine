<?php
namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class PantheonSettingsService
{
    public const DEFAULTS = ['discovery'=>5,'prayer'=>2,'others'=>-1,
        'chant_gain'=>5,'chant_others'=>-2,'chant_received'=>1,'consecration'=>50,'destruction'=>-75,
        'altar'=>0,'chant'=>100,'reward'=>150,'choir'=>250,'floor'=>-1000,'cap'=>1000,'days'=>10];
    public const LABELS = [
        'discovery' => 'Gain d’affinité à la découverte de la divinité',
        'prayer' => 'Gain d’affinité lors d’une prière à la divinité choisie',
        'others' => 'Gain d’affinité avec chacun des autres Dieux connus à chaque prière',
        'chant_gain' => 'Gain d’affinité du chanteur avec la divinité chantée',
        'chant_others' => 'Variation d’affinité du chanteur avec chaque autre divinité connue',
        'chant_received' => 'Gain d’affinité des autres personnages touchés avec la divinité chantée',
        'consecration' => 'Gain d’affinité si la consécration d’un Altar permet de conquérir ou de contester un plan',
        'destruction' => 'Gain d’affinité à la destruction d’un Altar consacré',
        'altar' => 'Affinité requise avec la divinité favorite pour lui consacrer un Altar',
        'chant' => 'Affinité requise avec un Dieu pour entonner son chant divin',
        'reward' => 'Affinité requise pour participer à la distribution des récompenses du culte vainqueur',
        'choir' => 'Affinité requise pour lire et écrire dans le Chœur de la divinité',
        'floor' => 'Affinité minimale possible avec une divinité',
        'cap' => 'Affinité maximale possible avec une divinité',
        'days' => 'Durée de visibilité des messages du Chœur (en jours)',
    ];

    /** @return array<string,int> */
    public static function all(): array
    {
        $values=CultService::db()->fetchAllKeyValue("SELECT SUBSTRING(name,10),value FROM admin_settings WHERE name LIKE 'pantheon_%'");
        $settings = array_map('intval', array_intersect_key($values, self::DEFAULTS)) + self::DEFAULTS;
        // Keep older custom progressions valid until the new threshold is saved.
        if (!isset($values['chant'])) {
            $settings['chant'] = max($settings['altar'], min(self::DEFAULTS['chant'], $settings['reward']));
        }
        return $settings;
    }

    /** @param array<string,mixed> $input */
    public static function save(array $input,bool $confirm): void
    {
        $v=[];
        foreach (self::DEFAULTS as $key=>$default) {
            $n=filter_var($input[$key]??null,FILTER_VALIDATE_INT);
            if ($n===false || abs($n)>1000000 || ($default<0 ? $n>0 : $n<0)) {
                throw new InvalidArgumentException('Valeur invalide pour '.self::LABELS[$key]);
            }
            $v[$key]=$n;
        }
        if ($v['altar'] > $v['chant'] || $v['chant'] > $v['reward'] || $v['reward'] > $v['choir']) {
            throw new InvalidArgumentException('Respectez l’ordre des seuils (consécration ≤ chant divin ≤ récompenses ≤ Chœur).');
        }
        if (!$v['days'] || !$v['floor'] || !$v['cap'] || $v['choir'] > min(1000, $v['cap'])) {
            throw new InvalidArgumentException('Vérifiez les bornes, la durée et le seuil du Chœur.');
        }
        CultService::db()->transactional(static function(Connection $db) use ($v,$confirm) {
            ChoirAccessService::lock();
            $args=[$v['floor'],$v['cap']];
            $count=$db->fetchOne('SELECT COUNT(*) FROM player_gods WHERE player_id<>god_id AND affinity NOT BETWEEN ? AND ?', $args);
            if ($count && !$confirm) {
                throw new InvalidArgumentException("$count scores seront écrêtés. Confirmez pour continuer.");
            }
            foreach ($v as $k=>$n) {
                $db->executeStatement('INSERT INTO admin_settings(name,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)', ['pantheon_'.$k,$n]);
            }
            if ($count) {
                // Raising the floor can unlock an anecdote. Lowering the cap never erases a record.
                $db->executeStatement('UPDATE player_gods SET max_affinity=GREATEST(max_affinity, ?),
                    affinity=GREATEST(?,LEAST(?,affinity)) WHERE player_id<>god_id', [$v['floor'], ...$args]);
                RevelationService::unlock(null);
            }
            $db->executeStatement('UPDATE pending_god_penalties SET penalty=GREATEST(?,LEAST(?,penalty))',$args);
            ChoirAccessService::sync();
            (new AuditService())->addAuditLog('Panthéon '.json_encode($v));
        });
        @unlink(\App\View\Classement\FoiView::CACHE);
    }
}
