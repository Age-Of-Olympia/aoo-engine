<?php

declare(strict_types=1);

namespace App\Tutorial;

/**
 * Single source of truth for tutorial context-change and next-step-preparation
 * keys.
 *
 * These keys are the dispatch keys used by:
 *  - {@see \App\Tutorial\Steps\TutorialStep::applyContextChanges()} (CONTEXT_CHANGES)
 *  - {@see \App\Tutorial\TutorialContext::prepareForNextStep()} (NEXT_PREPARATIONS)
 *
 * The admin step editor and {@see \App\Service\TutorialStepValidationService}
 * read from here so authors cannot save a typo that the runtime silently
 * ignores (e.g. `restore_movements` instead of `restore_mvt`).
 */
final class TutorialContextKeys
{
    public const CONTEXT_CHANGES = [
        'consume_movements' => 'Consume MVT on move (boolean)',
        'set_mvt_limit'     => 'Set exact MVT limit (int, -1 for race max)',
    ];

    public const NEXT_PREPARATIONS = [
        'restore_mvt' => 'Restore MVT for next step (int, -1 for race max)',
    ];

    /**
     * @return list<string>
     */
    public static function contextChangeKeys(): array
    {
        return array_keys(self::CONTEXT_CHANGES);
    }

    /**
     * @return list<string>
     */
    public static function nextPreparationKeys(): array
    {
        return array_keys(self::NEXT_PREPARATIONS);
    }
}
