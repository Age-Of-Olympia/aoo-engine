<?php
use App\Factory\PlayerFactory;
use App\Service\Map\Step\StepQuestion;
use App\Service\Map\Step\StepRequest;
use App\Service\Map\Step\StepService;
use App\Service\Map\Step\StepStatus;
require_once('config.php');

/* The current board's step: the rules live in StepService, this page turns
 * its result into what js/view.js and js/hud.js expect (scripts calling the
 * board's popups, or the HUD's JSON). The new board asks api/board/move.php. */


/* A refused step: the alert, then the arrow js/view.js swapped for its
 * gear is given back — no reload. */
function refuseStep(string $message): never
{
    echo '<script>aooAlert(' . json_encode($message, JSON_UNESCAPED_UNICODE) . ');'
        . '$("#go-img").attr("href", "img/ui/view/arrow.webp");'
        . 'if (typeof window.bindMapView === "function") { window.bindMapView(false, true); }'
        . '</script>';
    exit();
}

/* A question before the step goes on: asked before anything is spent, the
 * answer re-posts the same step with the question's field. Closed without an
 * answer, the arrow comes back as it was. */
function askStep(StepQuestion $question): never
{
    $ask = $question->choices === []
        ? 'aooConfirm(' . json_encode($question->text, JSON_UNESCAPED_UNICODE) . ').then(function(ok){ return ok ? 1 : null; })'
        : 'aooButtons(' . json_encode($question->text, JSON_UNESCAPED_UNICODE) . ', ' . json_encode($question->choices, JSON_UNESCAPED_UNICODE) . ')';

    echo '<script>
    ' . $ask . '.then(function(answer){
        if(answer === null){
            $("#go-img").attr("href", "img/ui/view/arrow.webp");
            if(typeof window.bindMapView === "function"){ window.bindMapView(); }
            return;
        }
        $.post("go.php", {"coords": ' . json_encode((string) $_POST['coords']) . ', ' . json_encode($question->field) . ': answer}, function(data){
            if($.trim(data) !== ""){ $("#ajax-data").html(data); return; }
            if(typeof window.hudRefreshAfterMove === "function"){ window.hudRefreshAfterMove(); }
            else{ document.location.reload(); }
        });
    });
    </script>';
    exit();
}


if(!isset($_POST['coords'])){

    exit('error coords');
}

$coords = explode(',', $_POST['coords']);
if(count($coords) < 2){
    exit('error coords format');
}
if(!is_numeric($coords[0]) || !is_numeric($coords[1])){
    exit('error coords numeric');
}

$player = PlayerFactory::active();
$player->getCoords();


$step = (new StepService())->step($player, new StepRequest(
    (int) $coords[0],
    (int) $coords[1],
    digConfirmed: !empty($_POST['digConfirmed']),
    jumpConfirmed: !empty($_POST['jumpConfirmed']),
    elevateChoice: isset($_POST['elevateChoice']) ? (int) $_POST['elevateChoice'] : null,
    tutorialCostsMoves: \App\Tutorial\TutorialHelper::movesCost((string) $player->coords->plan),
));

// Digging can cost a life: the executor settles it, the page shows it
echo \App\View\DeathReportView::render($step->deathReports, $player);

match ($step->status) {
    StepStatus::Invalid => exit($step->message),
    StepStatus::Refused => refuseStep($step->message),
    StepStatus::Asks => askStep($step->question),
    // The death page is armed: a reload shows it, no alert in between
    StepStatus::Died => exit('<script>document.location.reload();</script>'),
    StepStatus::Moved => null,
};

if ($step->dugBareHanded) {
    echo '<script>aooAlert("Creuser sans Pioche, qu\'est-ce que ça fatigue !").then(function(){document.location.reload();});</script>';
}

if ($step->fishBites) {
    echo '<script>
        $(document).ready(function(){
            if(!confirm("Ça mord!\nPêcher?")){
                document.location.reload();
                return false;
            }
            document.location = "fish.php";
        });
    </script>';
}

// The step's messages as this page shows them
$html = static fn (array $messages): array => array_map((new \App\View\RuleMessageView())->render(...), $messages);

/* HUD: the board, the feed and the new cell's observation come back with
 * the step, instead of three more requests (App\View\Hud\MoveResponseView).
 * Only when the step printed nothing: an alert (dig without a pickaxe…)
 * keeps its old path, the page reloads once it is closed. */
$printed = ob_get_level() > 0 ? ob_get_contents() : null;
if (($_POST['hud'] ?? '') === '1' && $printed !== null && trim($printed) === '') {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    // The ground's notice opens a window; what the biomes changed goes in the banner with the biome's name
    $json = (string) json_encode(\App\View\Hud\MoveResponseView::render($player, (int) ($_POST['feedLogId'] ?? 0))
        + ['notice' => implode("\n", $html($step->notices)), 'biome' => $html($step->biomeNotices), 'paths' => (object) $step->monsterPaths]);
    // ~500 KB raw, ~35 KB gzipped
    EchoCompressedJson($json);
}
elseif ([...$step->biomeNotices, ...$step->notices] !== []) {
    // The step printed something (an alert): view.js then skips its refresh, so reload here.
    echo '<script>aooAlert(' . json_encode(implode("\n", $html([...$step->biomeNotices, ...$step->notices]))) . ', {html: true}).then(function(){document.location.reload();});</script>';
}
