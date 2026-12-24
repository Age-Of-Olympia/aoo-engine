<?php
/** Moves the map editor's camera, never the character. Body {plan, x, y, z}, or {} to come back to the character. */

use App\Board\EditorRequest;
use App\Board\EditorView;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    $plan = $request->text('plan');
    if ($plan !== '' && !plans()->exists($plan)) {
        throw new InvalidArgumentException('Plan inconnu : ' . $plan);
    }
    EditorView::moveCamera($plan === '' ? null : $plan, $request->int('x'), $request->int('y'), $request->int('z'));

    return [];
});
