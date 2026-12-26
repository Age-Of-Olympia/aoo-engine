<?php

namespace App\Action\OutcomeInstruction;

use App\Entity\OutcomeInstruction;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use Doctrine\ORM\Mapping as ORM;
use Classes\Player;

#[ORM\Entity]
class PlayerOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('carac', FieldType::STRING, 'Caractéristique / effet', help: 'ex: foi, mvt, fatigue, visible, energie'),
            new ParameterField('value', FieldType::INT, 'Valeur', default: 0),
            new ParameterField('appearance', FieldType::STRING, 'Apparence (carac visible)', help: 'invisible, ou la race montrée sur la carte : nain, elfe, geant…'),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult {
        $params =$this->getParameters();
        // e.g. {"carac": "energie", "value": 4}; the outcome's toggle says who.
        $onActor = $this->receiver($actor, $target) === $actor;
        $carac = $params['carac'] ?? null;
        // The schema declares an INT; the admin form still stores what it is
        // given, so a stray string becomes 0 rather than a broken query.
        $value = (int) ($params['value'] ?? 0);
        $outcomeSuccessMessages = array();

        if ($carac !== null) {
            if ($onActor && $carac === 'foi') {
                if ($actor->isSimulated() || $conditionObject->simulation) {
                    $cards = $actor->isSimulated() ? $actor->data->pantheon : \App\Service\PantheonService::cards($actor->id);
                    $name = $cards[$conditionObject->chosenGod]['name'];
                    $pf = rand(1, 3);
                    $total = $actor->data->pf + $pf;
                    return new OutcomeResult(true, ["Vous priez $name et gagnez $pf Points de Foi (total {$total}Pf).", "1d3 = $pf"]);
                }
                $godId = \App\Service\PantheonService::resolve((int)$actor->id,$conditionObject->chosenGod);
                $conditionObject->faithFeedback = \App\Service\PantheonService::vary(
                    (int) $actor->id, $godId, 'prayer',
                    includeSummary: false
                );
                $god = new Player($godId);
                $god->get_data();
                $pf = rand(1, 3);
                $actor->put_pf($pf);
                $outcomeSuccessMessages[0] = 'Vous priez '. $god->data->name .' et gagnez '. $pf .' Points de Foi (total '. $actor->data->pf .'Pf).';
                $outcomeSuccessMessages[1] = '1d3 = '. $pf;
            } elseif ($onActor && $carac === 'visible') {
                // A word, not a number: 'invisible' or the race shown on the map.
                $appearance = trim((string) ($params['appearance'] ?? ''));
                // SimulatedPlayer has no playerService (skips the DB ctor); the
                // preview just reports the effect without the real visibility write.
                if ($appearance !== '' && !$actor->isSimulated()) {
                    $actor->playerService->playerUpdateVisible($appearance);
                }
                $outcomeSuccessMessages[0] = 'Vous agissez avec furtivité...';
            } else {
                $subject = $onActor ? $actor : $target;
                $subject->putBonus(array($carac => $value));
                $outcomeSuccessMessages[0] = $this->bonusMessage($subject === $actor, $subject, $carac, (int) $value);
            }
        }

        return new OutcomeResult(true, outcomeSuccessMessages:$outcomeSuccessMessages, outcomeFailureMessages: array());
    }

    /**
     * Carac-aware success line: keeps the "Vous courez" flavour for the actor's
     * movement gain, otherwise names the carac (and the subject when it's the
     * target rather than the acting player).
     */
    private function bonusMessage(bool $isActor, ActorInterface $subject, string $carac, int $value): string
    {
        $signed = ($value >= 0 ? '+' : '') . $value;

        if ($carac === 'mvt' && $isActor) {
            return 'Vous courez ! (' . $signed . ' mouvement !)';
        }

        $label = (defined('CARACS') && isset(CARACS[$carac])) ? CARACS[$carac] : $carac;

        return $isActor
            ? 'Vous gagnez ' . $signed . ' ' . $label . '.'
            : $subject->data->name . ' gagne ' . $signed . ' ' . $label . '.';
    }
}
