<?php

namespace App\View;

use App\Service\TurnProcessingService;
use Classes\Player;

/**
 * Page « Nouveau Tour » : PRÉSENTE le récapitulatif du tour traité par
 * TurnProcessingService — la vue ne mute plus rien. Le même récap est
 * journalisé en événement (type 'turn') par le service, relisible dans
 * les Évènements.
 */
class NewTurnView
{
    /** @param string $page the board's page « Jouer » leads back to (index.php, plateau.php) */
    public static function renderNewTurn(Player $player, string $page = 'index.php'): void
    {
        $recap = (new TurnProcessingService())->processIfDue($player);
        if ($recap === null) {
            return;
        }

        if (!empty($recap->death)) {
            DeathView::renderDeathScreen($player, $page);

            return;
        }

        echo '<link rel="stylesheet" href="css/interstitial.css?v=20261219" />';

        echo '<div class="aoo-notice aoo-notice--turn">';

        echo '<h1>Nouveau Tour</h1>';
        echo '<img class="aoo-notice-flourish" src="img/ui/paper/flourish-sep.png" alt="" />';
        echo '<a href="' . $page . '"><img class="aoo-notice-medallion" src="img/ui/illustrations/sunset.webp" alt="" /></a>';

        echo '<p class="aoo-notice-meta">Prochain Tour le ' . date('d/m/Y à H:i', $recap->nextTurnTime) . '.</p>';

        echo '<table class="aoo-notice-ledger">';

        foreach ($recap->rows as [$tooltipKey, $label, $value]) {
            $tooltip = $tooltipKey !== null
                ? ' flow="right" tooltip="' . CARACS_TXT[$tooltipKey] . '"'
                : '';
            echo '<tr><td' . $tooltip . '>' . $label . '</td><td>' . $value . '</td></tr>';
        }

        echo '</table>';

        if ($recap->wearRecap !== []) {
            echo '<div class="new-turn-wear">';
            foreach ($recap->wearRecap as $line) {
                echo '<div>' . $line . '</div>';
            }
            echo '</div>';
        }

        echo '<a href="' . $page . '"><button>Jouer</button></a>';

        if ($recap->showMailPrompt) {
            echo ' <a href="account.php?changeMail"><button>Renseigner mon mail (+20 XP)</button></a>';
        }

        echo '</div>';

        self::renderAutoTutorialRedirect();

        exit();
    }

    /**
     * Redirection auto-tutoriel des tout nouveaux joueurs : la page
     * Nouveau Tour bloque le flux normal, la bascule doit partir d'ici.
     */
    private static function renderAutoTutorialRedirect(): void
    {
        if (empty($_SESSION['auto_start_tutorial']) || isset($_SESSION['in_tutorial'])) {
            return;
        }

        echo '<script>window.location.href = "index.php";</script>';
    }
}
