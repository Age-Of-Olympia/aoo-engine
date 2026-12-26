<?php

namespace App\Action\OutcomeInstruction;

use App\Action\Condition\ConditionObject;
use App\Action\RuleMessage;
use App\Entity\OutcomeInstruction;
use App\Enum\FieldType;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\View\Classement\FoiView;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class SetGodOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    private const ACTOR = 'actor';
    private const TARGET = 'target';

    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('from', FieldType::ENUM, 'Dieu pris à', default: self::ACTOR, options: [
                self::ACTOR => 'Celui qui agit',
                self::TARGET => 'La cible',
            ]),
            new ParameterField('to', FieldType::ENUM, 'Donné à', default: self::TARGET, options: [
                self::ACTOR => 'Celui qui agit',
                self::TARGET => 'La cible',
            ]),
            new ParameterField('rename', FieldType::STRING, 'Renommer le receveur', help: '{dieu} = nom du Dieu ; vide = ne pas renommer'),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult
    {
        $params = $this->getParameters() ?? [];
        $from = (string) ($params['from'] ?? self::ACTOR) === self::TARGET ? $target : $actor;
        $to = (string) ($params['to'] ?? self::TARGET) === self::ACTOR ? $actor : $target;

        if ($from->id === $to->id) {
            return new OutcomeResult(
                false,
                outcomeSuccessMessages: array(),
                outcomeFailureMessages: ['SetGod : la source et la destination sont la même entité.']
            );
        }

        if ($actor->isSimulated() || $conditionObject->simulation) {
            $god = (int)$conditionObject->chosenGod;
            $name = \App\Service\CultService::getGods()[$god];
            if ($to === $actor) {
                $preview = \App\Service\PantheonService::previewDiscovery(
                    $actor->id, $god, $actor->isSimulated() ? (int)($actor->data->pendingAffinity ?? 0) : null
                );
                return new OutcomeResult(true, [$name.' · '.$preview['message']]);
            }
            $values = \App\Service\PantheonSettingsService::all();
            $control = new \App\Service\AltarControlService();
            /** @var list<int> $before */
            $before = $actor->isSimulated() ? $target->data->planGods : $control->planGods($target->getCoords()->plan);
            $after = array_values(array_unique([...$before, $god]));
            $cards = $actor->isSimulated() ? $actor->data->pantheon : \App\Service\PantheonService::cards($actor->id);
            $score = (int)$cards[$god]['affinity'];
            $gain = $control::earnsAffinity($before, $after, $god)
                ? \App\Service\PantheonService::bound($score + $values['consecration'], $values) - $score : 0;
            return new OutcomeResult(true, ["Altar consacré à $name (+$gain d’affinité)."]);
        }
        if ($to === $actor) {
            $godId = \App\Service\PantheonService::discovery($actor->id,$target->id);
            $conditionObject->faithFeedback = \App\Service\PantheonService::discover($actor->id,$target->id);
        } else {
            $godId = (int) $conditionObject->chosenGod;
            $conditionObject->faithFeedback = (new \App\Service\AltarControlService())->consecrate(
                $actor->id, $to->id, $godId
            );
            $to->refresh_data();
        }
        $god = \App\Factory\PlayerFactory::legacy($godId);
        $god->get_data();

        // An altar says whose it is: without it, the god is nowhere on screen.
        $rename = trim((string) ($params['rename'] ?? ''));

        if ($to !== $actor && $rename !== '') {
            $name = str_replace('{dieu}', (string) $god->data->name, $rename);

            (new \Classes\Db())->exe('UPDATE players SET name = ? WHERE id = ?', array($name, $to->id));
            $to->refresh_data();
            // An altar without an image shows the initials of its name.
            \App\Service\Map\BoardChanges::cell($to->getCoords());
        }

        // The faith ranking counts altars and followers by god.
        @unlink(FoiView::CACHE);

        // The altar's name and the plan's god show all over the board:
        // the HUD reloads the page when this result is closed.
        return new OutcomeResult(
            true,
            outcomeSuccessMessages: [new RuleMessage(
                '{receveur} est désormais sous la protection de {dieu}.',
                ['receveur' => $to->data->name, 'dieu' => $god->data->name],
                reloadsOnClose: true
            )],
            outcomeFailureMessages: array()
        );
    }
}
