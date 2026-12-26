<?php
namespace App\Action\Condition;

use App\Entity\ActionCondition;
use App\Service\CultService;
use App\Service\PantheonService;
use App\Interface\ActorInterface;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;

/**
 * What an action asks about a god, on either side of the gesture.
 *
 * Live religious actions resolve their choice from the pantheon. Simulations use fixture data.
 */
class RequiresGodAffiliationCondition extends BaseCondition implements HasParameterSchemaInterface
{
    /** Whose god is examined. */
    public const SIDE_ACTOR = 'actor';
    public const SIDE_TARGET = 'target';

    /** What is asked of it. */
    public const STATE_ANY = 'any';
    public const STATE_NONE = 'none';
    public const STATE_OTHER = 'other';

    private const DEFAULT_MESSAGE = 'Vos prières ne servent à rien, car vous ne vénérez aucun Dieu !';

    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('side', FieldType::ENUM, 'De qui', default: self::SIDE_ACTOR, options: [
                self::SIDE_ACTOR => 'Celui qui agit',
                self::SIDE_TARGET => 'La cible',
            ]),
            new ParameterField('state', FieldType::ENUM, 'Ce qu\'on exige', default: self::STATE_ANY, options: [
                self::STATE_ANY => 'Vénère un Dieu',
                self::STATE_NONE => 'N\'en vénère aucun',
                self::STATE_OTHER => 'En vénère un AUTRE que celui qui agit',
            ]),
            new ParameterField('message', FieldType::STRING, 'Message de refus', help: 'Vide = message par défaut'),
        );
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        $params = $condition->getParameters() ?? [];
        $side = (string) ($params['side'] ?? self::SIDE_ACTOR);
        $state = (string) ($params['state'] ?? self::STATE_ANY);

        $examined = $side === self::SIDE_TARGET ? $target : $actor;

        if ($examined === null) {
            return new ConditionResult(false, array(), ['Cette action a besoin d\'une cible.'], blocking: true);
        }

        $action = $conditionObject->getAction()?->getName();
        if (in_array($action, ['venerer','prier','consacrer'],true)) {
            try {
                if ($action === 'venerer') {
                    $conditionObject->chosenGod = $actor->isSimulated()
                        ? PantheonService::checkDiscovery((int)($target?->data->temenosGod ?? 0), false, $actor->data->pantheon)
                        : PantheonService::discovery($actor->id,(int)$target?->id);
                } elseif ($action === 'consacrer' && $side === self::SIDE_TARGET) {
                    if (($target->data->race ?? '') !== 'altar' || (int)$target->data->godId !== 0) {
                        throw new \InvalidArgumentException('Cet autel ne peut pas être consacré.');
                    }
                } else {
                    if ($action === 'prier' && $target && $actor->id != $target->id) {
                        throw new \InvalidArgumentException('La prière se fait sur soi.');
                    }
                    $choice = $conditionObject->input('godId');
                    $conditionObject->chosenGod = $actor->isSimulated()
                        ? PantheonService::resolveFromCards($actor->data->pantheon, $actor->data->favorite, $choice, $action === 'consacrer')
                        : PantheonService::resolve($actor->id, $choice, $action === 'consacrer');
                }
                return new ConditionResult(true,[],[]);
            } catch (\InvalidArgumentException $e) {
                return new ConditionResult(false,[],[$e->getMessage()],blocking:true);
            }
        }
        $gods = self::affiliations($examined);
        $satisfied = match ($state) {
            self::STATE_NONE => $gods === [],
            self::STATE_OTHER => array_diff($gods, self::affiliations($actor)) !== [],
            default => $gods !== [],
        };

        if ($satisfied) {
            return new ConditionResult(true, array(), array());
        }

        $message = trim((string) ($params['message'] ?? ''));

        return new ConditionResult(false, array(), [
            $message !== '' ? $message : self::refusal($side, $state),
        ], blocking: true);
    }

    /** @return list<int> */
    private static function affiliations(ActorInterface $entity): array
    {
        $race = $entity->data->race ?? '';
        if ($race === 'altar') {
            $god = (int) ($entity->data->godId ?? 0);
            return $god ? [$god] : [];
        }
        if ($race === 'temenos') {
            $god = $entity->isSimulated()
                ? (int) ($entity->data->temenosGod ?? 0)
                : (int) (CultService::getCultByTemenos($entity->getId())['god_id'] ?? 0);
            return $god ? [$god] : [];
        }
        $cards = $entity->isSimulated() ? ($entity->data->pantheon ?? []) : PantheonService::cards($entity->getId());
        return array_map('intval', array_keys(array_filter($cards, static fn($card) => $card['affinity'] > 0)));
    }

    private static function refusal(string $side, string $state): string
    {
        if ($side === self::SIDE_TARGET) {
            return match ($state) {
                self::STATE_NONE => 'Un Dieu y règne déjà.',
                self::STATE_OTHER => 'Vous vénérez déjà ce Dieu.',
                default => 'Aucun Dieu n\'y règne.',
            };
        }

        return $state === self::STATE_NONE
            ? 'Vous vénérez déjà un Dieu.'
            : self::DEFAULT_MESSAGE;
    }
}
