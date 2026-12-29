<?php

namespace App\Service\Action;

use App\Action\ActionResults;
use App\Interface\ActionInterface;
use App\Interface\ActorInterface;
use Classes\Log;

/**
 * Écrit l'ÉVÉNEMENT d'une action exécutée (gabarits action_type_logs
 * résolus par l'exécuteur) — extrait d'action.php pour que TOUT point
 * d'exécution du moteur laisse une trace : action.php, mais aussi les
 * actions démarrées par le déplacement (go.php → creuser). Une action
 * sans événement n'existe pas (retour de revue du 2026-07-19).
 */
final class ActionEventLogger
{
    public static function write(
        ActionInterface $action,
        ActionResults $results,
        ActorInterface $actor,
        ActorInterface $target,
        string $logDetails = ''
    ): void {
        $logTime = time();
        if ($results->isBlocked()) {
            // Refused, it did nothing: only its actor reads that they tried
            $on = $target->getId() === $actor->getId() ? '' : ' sur ' . $target->data->name;
            Log::put($actor, $target, $actor->data->name . ' n\'a pas pu utiliser ' . $action->getDisplayName() . $on . '.', 'hidden_action', $logDetails, $logTime);

            return;
        }
        $hideLogs = $results->isSuccess() && $action->hideOnSuccess();

        $actorMainLog = $results->getLogsArray()['actor'] ?? '';
        if (!empty($actorMainLog)) {
            Log::put($actor, $target, $actorMainLog, $hideLogs ? 'hidden_action' : 'action', $logDetails, $logTime);
        }

        if ($target->getId() !== $actor->getId()) {
            $targetMainLog = $results->getLogsArray()['target'] ?? '';
            if (!empty($targetMainLog)) {
                Log::put($target, $actor, $targetMainLog, $hideLogs ? 'hidden_action_other_player' : 'action_other_player', $logDetails, $logTime);
            }
        }

        // Passives that took effect: public lines, so a hidden action writes none.
        if (!$hideLogs) {
            foreach ($results->getPassiveLogs() as $line) {
                Log::put($line['holder'], $line['other'], $line['text'], 'passive', '', $logTime);
            }
        }
    }
}
