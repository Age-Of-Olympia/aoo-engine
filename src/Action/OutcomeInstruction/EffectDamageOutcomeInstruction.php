<?php

namespace App\Action\OutcomeInstruction;

use App\Action\Combat\LethalHitProtection;
use App\Action\Condition\ConditionObject;
use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\Entity\OutcomeInstruction;
use App\Enum\FieldType;
use App\Enum\TextStyle;
use App\Interface\ActorInterface;
use App\Service\EffectService;
use Classes\Player;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class EffectDamageOutcomeInstruction extends OutcomeInstruction
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('effect', FieldType::EFFECT, 'Effet porté par la cible', required: true),
            new ParameterField('divisor', FieldType::INT, 'Diviseur de l’intensité', default: 1,
                help: 'La part arrondie à l’inférieur est retirée de l’effet avant absorption, sans critique ni défense.'),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult
    {
        $params = $this->getParameters();
        $name = (string) ($params['effect'] ?? '');
        $divisor = max(1, (int) ($params['divisor'] ?? 1));
        $receiver = $this->receiver($actor, $target);
        if (!$receiver instanceof Player) {
            return new OutcomeResult(false, [], ['La cible doit être un personnage.']);
        }
        $effects = $receiver->getEffects();
        $carried = EffectService::findCarriedEffect($effects, $name);
        $intensity = max(0, (int) $carried?->getValue());
        $base = intdiv($intensity, $divisor);
        $service = new EffectService();
        $absorption = $service->modifierContributions($effects, 'absorbsDamage');
        $absorbed = min($base, $absorption['pos']);
        $damage = $base - $absorbed;
        // Les dégâts absorbés ont aussi été anticipés et ne doivent pas revenir au prochain tour.
        $remaining = $intensity - $base;
        if ($carried === null || $base === 0) {
            return new OutcomeResult(false, [], ['L’intensité de l’effet est insuffisante.']);
        }
        if ($remaining === 0) {
            $receiver->end_effect($name);
        } elseif (!$receiver->playerEffectService->updateEffectByPlayerId(
            $receiver->getId(), $name, $carried->getEndTime(), $remaining
        )) {
            return new OutcomeResult(false, [], ['L’effet n’est plus présent sur la cible.']);
        }

        [$damage, $survival] = LethalHitProtection::resolve($receiver, $damage);
        $conditionObject->setLifeloss($damage);
        if ($damage > 0) {
            $receiver->putBonus(['pv' => -$damage]);
            if ($actor->getId() !== $receiver->getId()) {
                $actor->put_assist($receiver, $damage);
            }
        }

        $tooltip = $service->getLabel($name)." ($intensity) ÷ $divisor = $base";
        if ($absorbed > 0) {
            $tooltip .= " − $absorbed (".implode(' + ', $absorption['posLabels']).") = ".($base - $absorbed);
        }
        if ($survival !== null) {
            $tooltip .= " → $damage (survie)";
        }
        $message = new RuleMessage('Vous infligez {degats} dégâts à {cible}. L’intensité de {effet} passe de {avant} à {apres}.', [
            'effet' => $service->getLabel($name),
            'avant' => (string) $intensity,
            'apres' => (string) $remaining,
            'degats' => new MessagePart((string) $damage, $tooltip, style: TextStyle::Underlined),
            'cible' => $receiver->data->name,
        ]);
        return new OutcomeResult(true, $survival ? [$message, $survival] : [$message], [], $damage);
    }
}
