<?php

namespace App\Service;

use App\Entity\Action;
use App\Entity\Effect;
use App\Service\Action\ActionLogResolver;
use App\Service\Action\ActionXpResolver;
use App\Enum\InstrumentBonus;
use App\Factory\EntityManagerFactory;
use App\Factory\PlayerFactory;
use App\Simulation\SimulationGuard;
use App\View\ActionResultsView;
use Classes\Log;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;

final class DivineChantService
{
    private const PREFIX = 'chant_divin_';
    private const COMBAT = [
        'damage_dealt_mod' => 'Dégâts infligés',
        'damage_taken_mod' => 'Dégâts subis',
        'roll_attack_mod' => 'Jet d’attaque',
        'roll_defense_mod' => 'Jet de défense',
        'push_attack_mod' => 'Poussée en attaque',
        'push_defense_mod' => 'Poussée en défense',
    ];

    public const ICON = 'gi-lorc-lyre';
    private const MOVEMENT = 4;
    private const FAITH_PER_ACTION = 10;
    private const RADIUS = 1;

    public static function intensity(int $base, int $affinity, string $nature): int
    {
        $adjustment = $affinity <=> 0;
        return max(0, $base + ($nature === 'harmful' ? -$adjustment : $adjustment));
    }

    /**
     * A confirmation is the server-side snapshot of a previous preview.
     * @param array<string,mixed>|null $confirmation
     * @return array<string,mixed>
     */
    public static function perform(int $player, int $god, bool $favorite, ?array $confirmation = null): array
    {
        return CultService::db()->transactional(static function (Connection $db) use ($player, $god, $favorite, $confirmation) {
            $execute = $confirmation !== null && !SimulationGuard::isActive();
            if ($execute) {
                // Same lock order as prayers, changes of favorite and settings.
                ChoirAccessService::lock();
            }
            $source = $db->fetchAssociative("SELECT p.pf, p.coords_id, c.x, c.y, c.z, c.plan
                FROM players p JOIN coords c ON c.id=p.coords_id
                WHERE p.id=? AND p.player_type IN ('real','npc','tutorial')".($execute ? ' FOR UPDATE' : ''), [$player]);
            if (!$source) {
                throw new DomainException('Personnage hors de la carte.');
            }
            if ($execute) {
                $db->fetchFirstColumn("SELECT name FROM players_bonus WHERE player_id=? AND name IN ('a','mvt') FOR UPDATE", [$player]);
                $db->fetchFirstColumn('SELECT name FROM players_effects WHERE player_id=? FOR UPDATE', [$player]);
            }
            $cult = CultService::getCult($god);
            $card = PantheonService::cards($player)[$god] ?? null;
            if (!$cult || !$card || $card['affinity'] < PantheonSettingsService::all()['chant']) {
                throw new DomainException('Affinité insuffisante pour ce chant.');
            }
            if ($favorite && !$card['favorite']) {
                throw new DomainException('Votre divinité favorite a changé. Rouvrez la fiche de votre personnage.');
            }
            $actor = PlayerFactory::legacy($player);
            $actor->get_caracs();
            if ($actor->getRemaining('pv') < 1) {
                throw new DomainException('Vous ne pouvez pas chanter dans cet état.');
            }
            $actions = $actor->getRemaining('a');
            if ($actions < 1) {
                throw new DomainException('Il faut au moins 1 A pour chanter.');
            }
            $item = $actor->emplacements->instrument ?? null;
            $instrument = $item && !$item->isBroken() && ($item->data->type ?? '') === 'instrument'
                ? $item->row->name : null;
            $bonuses = $instrument !== null ? InstrumentBonus::forItem($item->data) : [];
            $cost = in_array(InstrumentBonus::FreeMovement, $bonuses, true) ? 0 : self::MOVEMENT;
            $faith = $actions * (in_array(InstrumentBonus::HalfFaith, $bonuses, true) ? intdiv(self::FAITH_PER_ACTION, 2) : self::FAITH_PER_ACTION);
            $base = $actions + (in_array(InstrumentBonus::Intensity, $bonuses, true) ? 1 : 0);
            $movement = $actor->getRemaining('mvt');
            if ($movement < $cost || $source['pf'] < $faith) {
                throw new DomainException("Il faut $cost Mvt et $faith PF pour chanter avec $actions A. Vous avez $movement Mvt et {$source['pf']} PF.");
            }
            $nature = $cult['chant_nature'];
            $duration = (int)$cult['chant_duration'] + (in_array(InstrumentBonus::Duration, $bonuses, true) ? 1 : 0);
            $settings = self::settings($god);
            $choices = self::choices();
            $modifiers = [];
            foreach ($settings['modifiers'] as $key => $value) {
                $modifiers[] = $choices[$key].' '.($value > 0 ? '+' : '').str_replace('.', ',', (string)$value);
            }
            $preview = [
                'player' => $player, 'god' => $god, 'favorite' => $favorite, 'position' => $source['coords_id'],
                'name' => $card['name'], 'nature' => $nature, 'description' => $settings['description'],
                'instrument' => $instrument, 'instrument_bonus' => array_column($bonuses, 'value'),
                'actions' => $actions, 'movement' => $cost, 'faith' => $faith,
                'radius' => in_array(InstrumentBonus::Radius, $bonuses, true) ? 2 : self::RADIUS, 'duration' => $duration, 'modifiers' => $modifiers,
                'intensity' => self::intensity($base, (int)$card['affinity'], $nature),
            ];
            if (!$execute) {
                return $preview;
            }
            if ($confirmation !== $preview) {
                throw new DomainException("Les conditions du chant ont changé. Relancez le chant pour dépenser $actions A, $faith PF et $cost Mvt.");
            }

            $targets = self::nearbyCharacters($db, $god, $source, $preview['radius']);
            // Singer first, even when several occupied cells refer to the same character.
            $targets = [$player => ['name' => $actor->data->name, 'affinity' => $card['affinity']]] + $targets;
            $pool = new PoolSpendService($db);
            if ($pool->spend($actor, 'a', $actions) !== $actions
                || ($cost > 0 && $pool->spend($actor, 'mvt', $cost) !== $cost)
                || $db->executeStatement('UPDATE players SET pf=pf-? WHERE id=? AND pf>=?', [$faith,$player,$faith]) !== 1) {
                throw new DomainException('Les ressources ont changé. Aucun coût n’a été prélevé.');
            }

            $effects = new PlayerEffectService();
            $deity = htmlspecialchars($card['name'], ENT_QUOTES);
            $action = new Action('divine_chant');
            $action->setName('divine_chant');
            $action->setDisplayName('chant divin de '.$card['name']);
            $message = htmlspecialchars((new ActionLogResolver())->resolve($action, $actor, $actor)['actor'], ENT_QUOTES);
            $icon = '<span class="ra fai-s-music" aria-hidden="true"></span>';
            $turns = $duration === 1 ? '1 tour' : "$duration tours";
            $lines = [];
            foreach ($targets as $id => $target) {
                $value = self::intensity($base, (int)$target['affinity'], $nature);
                $effects->addEffectByPlayerId((int)$id, self::key($god), $duration, $value, false);
                $name = htmlspecialchars($target['name'], ENT_QUOTES);
                $lines[] = "L'effet Chant divin ($deity) $icon (x$value) est appliqué à $name pour $turns.";
            }
            // All intensities use the affinities from before the chant.
            foreach (array_keys($targets) as $id) {
                $notice = PantheonService::vary((int)$id, $god, (int)$id === $player ? 'chant_gain' : 'chant_received', false);
                if ($notice !== '') {
                    $reader = (int)$id === $player ? $actor : PlayerFactory::legacy((int)$id);
                    Log::put($reader, $reader, $deity.' · '.$notice, 'revelation');
                }
            }
            $xp = (new ActionXpResolver())->calculate($action, true, $actor, $actor, $actions)['actor'];
            if ($xp > 0) {
                $actor->put_xp($xp);
            }
            $singer = htmlspecialchars($actor->data->name, ENT_QUOTES);
            $spent = '<span data-self="Vous avez dépensé">'.$singer.' a dépensé</span>';
            $lines[] = "$spent $actions A.";
            if ($cost > 0) {
                $lines[] = "$spent $cost Mvt.";
            }
            $lines[] = "$spent $faith points de foi.";
            $details = '<div class="action-details">'.implode('<br>', $lines).'</div>';
            if ($xp > 0) {
                $details .= '<div><span data-self="Vous gagnez">'.$singer.' gagne</span> '.$xp.' XP</div>';
            }
            Log::put($actor, $actor, $message, 'action', ActionResultsView::SUCCESS_HEADER . $details);
            return ['message' => $message, 'details' => Log::detailsForReader($details, true), 'pf' => (int)$source['pf'] - $faith];
        });
    }

    /**
     * @param array<string,mixed> $source
     * @return array<int,array{name:string,affinity:int}>
     */
    private static function nearbyCharacters(Connection $db, int $god, array $source, int $radius): array
    {
        // Occupied cells include all pieces of a large character. Index by id to apply only once.
        $bounds = [$source['plan'], $source['z'], $source['x']-$radius, $source['x']+$radius,
            $source['y']-$radius, $source['y']+$radius];
        return $db->fetchAllAssociativeIndexed("SELECT p.id, p.name, COALESCE(g.affinity,0) AS affinity
            FROM players p JOIN (
                SELECT player_id FROM entity_cells
                WHERE plan=? AND z=? AND x BETWEEN ? AND ? AND y BETWEEN ? AND ?
                UNION
                SELECT a.id FROM players a JOIN coords c ON c.id=a.coords_id
                WHERE c.plan=? AND c.z=? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?
            ) area ON area.player_id=p.id
            LEFT JOIN player_gods g ON g.player_id=p.id AND g.god_id=?
            WHERE p.player_type IN ('real','npc','tutorial') ORDER BY p.id FOR UPDATE",
            [...$bounds, ...$bounds, $god]);
    }

    public static function key(int $god): string
    {
        return self::PREFIX . $god;
    }

    public static function isChant(string $name): bool
    {
        return str_starts_with($name, self::PREFIX);
    }

    public static function syncLabel(int $god): void
    {
        CultService::db()->executeStatement("INSERT INTO effects (name, label, icon)
            SELECT ?, CONCAT('Chant (', LEFT(p.name, 92), ')'), 'fai-s-music'
            FROM players p JOIN cults c ON c.god_id = p.id WHERE p.id = ?
            ON DUPLICATE KEY UPDATE label = VALUES(label)", [self::key($god), $god]);
        EffectService::clearCache();
    }

    /** @return array<string,string> */
    public static function choices(): array
    {
        $choices = self::COMBAT;
        foreach (CARACS as $key => $short) {
            $label = CARACS_TXT[$key] ?? $short;
            $choices[$key] = $label . (in_array($key, Effect::SPENDABLE, true) ? ' (maximum)' : '');
        }
        return $choices;
    }

    /** @return array{description:string, modifiers:array<string,int|float>} */
    public static function settings(int $god): array
    {
        $effect = CultService::db()->fetchAssociative('SELECT * FROM effects WHERE name = ?', [self::key($god)]);
        if (!$effect) {
            throw new InvalidArgumentException('Chant introuvable.');
        }
        $combat = array_map(Effect::coefficient(...), array_intersect_key($effect, self::COMBAT));
        $caracs = json_decode($effect['carac_mods'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        return ['description' => (string)$effect['description'], 'modifiers' => array_filter($combat + $caracs)];
    }

    /** Called under the cult row lock, in the same transaction as the other settings.
     * @param array<string,mixed> $input
     */
    public static function configure(int $god, array $input): void
    {
        $nature = $input['nature'] ?? null;
        $duration = filter_var($input['duration'] ?? null, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        $description = $input['description'] ?? null;
        $rows = $input['modifiers'] ?? [];
        if (!in_array($nature, ['beneficial', 'harmful'], true) || $duration === false
            || !is_string($description) || strlen($description) > 65535 || !is_array($rows)) {
            throw new InvalidArgumentException('Vérifiez la nature, la durée et la description du chant.');
        }

        $choices = self::choices();
        $values = [];
        foreach ($rows as $row) {
            $key = $row['key'] ?? null;
            $raw = $row['value'] ?? null;
            if (!is_string($key) || !isset($choices[$key]) || isset($values[$key])) {
                throw new InvalidArgumentException('Choisissez un modificateur différent pour chaque effet du chant.');
            }
            $decimal = is_scalar($raw) && !is_bool($raw) ? str_replace(',', '.', trim((string)$raw)) : '';
            if (!preg_match('/^[+-]?(?:\d+(?:\.\d{1,6})?|\.\d{1,6})$/D', $decimal)) {
                throw new InvalidArgumentException('Saisissez un nombre avec au maximum six décimales.');
            }
            $value = Effect::coefficient($decimal);
            if ($value === 0 || $value < -128 || $value > 127) {
                throw new InvalidArgumentException('Chaque valeur doit être non nulle et comprise entre −128 et 127.');
            }
            $values[$key] = $value;
        }

        $effect = EntityManagerFactory::getEntityManager()->getRepository(Effect::class)
            ->findOneBy(['name' => self::key($god)]);
        if (!$effect) {
            throw new InvalidArgumentException('Chant introuvable.');
        }
        $effect->setDescription(trim($description));
        $effect->setCaracMods(array_intersect_key($values, CARACS));
        $effect->setDamageDealtMod($values['damage_dealt_mod'] ?? 0);
        $effect->setDamageTakenMod($values['damage_taken_mod'] ?? 0);
        $effect->setRollAttackMod($values['roll_attack_mod'] ?? 0);
        $effect->setRollDefenseMod($values['roll_defense_mod'] ?? 0);
        $effect->setPushAttackMod($values['push_attack_mod'] ?? 0);
        $effect->setPushDefenseMod($values['push_defense_mod'] ?? 0);
        CultService::db()->update('cults', ['chant_nature' => $nature, 'chant_duration' => $duration], ['god_id' => $god]);
        (new EffectService())->save($effect);
    }
}
