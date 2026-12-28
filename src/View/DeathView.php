<?php

namespace App\View;

use App\Service\PlayerOptionsService;
use App\Service\PlayerService;
use App\Tutorial\TutorialHelper;
use App\View\Hud\FeedRenderer;
use App\View\Hud\HudLayoutView;
use Classes\Log;
use Classes\Player;

/**
 * "Vous êtes mort" page: interstitial shown when a character got killed,
 * on the NewTurnView model (full-page render then exit). The page
 * mutates nothing: the button only closes it. The character stays put —
 * the way out of the underworld is walked.
 *
 * Being killed is what shows the page, not standing in the underworld:
 * Player::death() arms a persistent option, the player's dismissal
 * disarms it. A living visitor who walked into the underworld through
 * one of its worldly entrances sees nothing. An opened (admin) session
 * closes the page for itself only, in session — the real player must
 * still discover their own.
 */
class DeathView
{
    private const SEEN_KEY = 'deathScreenSeen';
    private const PENDING_OPTION = 'deathScreenPending';
    public const DISMISS_PARAM = 'enterHell';

    /** How many recent events show under the announcement. */
    private const MAX_EVENTS = 10;

    /**
     * POST-then-redirect dismissal, called from the game's page BEFORE
     * any output: the Ui header would make the redirect impossible, and
     * the redirect is what keeps a refresh from dismissing a later death.
     * `$page`: the board's page to come back to (index.php, board.php).
     */
    public static function handleDismissRequest(string $page = 'index.php'): void
    {
        if (!isset($_POST[self::DISMISS_PARAM]) || empty($_SESSION['playerId'])) {
            return;
        }

        if (self::isOpenedSession()) {
            $_SESSION[self::SEEN_KEY] = true;
        } else {
            (new PlayerOptionsService())->endOption((int) $_SESSION['playerId'], self::PENDING_OPTION);
        }

        header('Location: ' . $page);
        exit();
    }

    /** @param string $page the board's page the screen comes back to */
    public static function renderDeathScreen(Player $player, string $page = 'index.php'): void
    {
        if (TutorialHelper::isInTutorial()) {
            return;
        }

        if (!self::isPending($player)) {
            if ($player->have_option(self::PENDING_OPTION) && ($player->getCoords()->plan ?? null) !== plans()->deathPlan()) {
                // Out of the underworld with the page still armed (e.g. walked
                // out by an admin session): the announcement is stale, drop it.
                $player->end_option(self::PENDING_OPTION);
            }

            return;
        }

        $buttonLabel = self::dismissLabel(self::isOpenedSession(), empty($_SESSION['nonewturn']));

        echo '<link rel="stylesheet" href="css/hud.min.css?v=' . HudLayoutView::VERSION . '" />';
        echo '<link rel="stylesheet" href="css/interstitial.css?v=20261219" />';

        echo '<div class="aoo-notice aoo-notice--death">';

        echo '<h1>Vous êtes mort</h1>';
        echo '<img class="aoo-notice-flourish" src="img/ui/paper/flourish-sep.png" alt="" />';
        echo '<img class="aoo-notice-medallion" src="img/ui/illustrations/enfers.webp" alt="" />';

        $player->get_data();
        $words = (new \App\Service\DeathScreenTextService())->forRank((int) ($player->data->rank ?? 0));
        if ($words !== null) {
            // The words are game data (admin home): the scene, the way out, then what the rank opens
            $html = static fn (string $text): string => str_replace('-', '&#8209;', htmlspecialchars($text, ENT_QUOTES));
            echo '<p class="aoo-notice-lead">' . htmlspecialchars($words['lead'], ENT_QUOTES) . '</p>';
            if ($words['guide'] !== []) {
                echo '<div class="aoo-notice-guide">' . implode('', array_map(fn (string $line) => '<p>' . $html($line) . '</p>', $words['guide'])) . '</div>';
            }
            if ($words['fate'] !== '') {
                echo '<p class="aoo-notice-fate">' . $html($words['fate']) . '</p>';
            }
        } else {
            echo '<p class="aoo-notice-lead">Votre dernière aventure s\'est mal terminée :'
                . ' le Styx vous a recraché quelque part dans le royaume de Hadès.<br />'
                . 'N\'hésitez pas à le saluer si vous le croisez.<br />'
                . 'On sait que la sortie est en 0,0. Le chemin, lui, est votre affaire.'
                . ' Une prière ne serait peut-être pas de trop.</p>';
        }

        // The button comes before the events: no scrolling to reach it.
        if ($buttonLabel !== null) {
            echo '<form method="post" action="' . $page . '">'
                . '<button name="' . self::DISMISS_PARAM . '" value="1">' . $buttonLabel . '</button></form>';
        } else {
            echo '<p class="aoo-notice-meta">Session ouverte sans -reactive : rouvrez-la avec'
                . ' <code>session open ' . (int) ($_SESSION['playerId'] ?? 0) . ' -reactive</code>'
                . ' pour incarner ce personnage.</p>';
        }

        self::renderLastEvents($player);

        echo '</div>';

        exit();
    }

    /**
     * Arm the page for a fresh death. A structure is never driven; a PNJ
     * (negative id) is, through the switch screen, so it gets the page.
     */
    public static function armFor(Player $player): void
    {
        if (\App\Enum\EntityCategory::fromPlayerType($player->getPlayerType()) !== \App\Enum\EntityCategory::Character) {
            return;
        }

        if (!$player->have_option(self::PENDING_OPTION)) {
            $player->add_option(self::PENDING_OPTION);
        }

        /* An opened session marks its dismissal in the PHP session, not on
         * the player: a new death of the character it drives (elements, own
         * effects — armed from this very session) must show the page again.
         * A session opened without -reactive keeps its mark: it never gets
         * the page (sessioncmd sets it on purpose). */
        if ((int) ($_SESSION['playerId'] ?? 0) === (int) $player->id && empty($_SESSION['nonewturn'])) {
            unset($_SESSION[self::SEEN_KEY]);
        }
    }

    /** The player has yet to see this page: nothing starts for them before. */
    public static function isPending(Player $player): bool
    {
        return !TutorialHelper::isInTutorial() && self::shouldDisplay(
            (bool) $player->have_option(self::PENDING_OPTION),
            $player->getCoords()->plan ?? null,
            plans()->deathPlan(),
            !empty($_SESSION[self::SEEN_KEY])
        );
    }

    /** The page only shows to the freshly killed, still in the underworld, and not twice. */
    public static function shouldDisplay(bool $armed, ?string $currentPlan, string $deathPlan, bool $alreadySeen): bool
    {
        return $armed && !$alreadySeen && $currentPlan === $deathPlan;
    }

    /**
     * Label of the exit button, depending on who is looking. An opened
     * session without -reactive gets no button: an admin does not revive
     * a character without meaning to.
     */
    public static function dismissLabel(bool $openedSession, bool $reactive): ?string
    {
        if (!$openedSession) {
            return 'Bienvenue aux Enfers';
        }

        return $reactive ? 'Ressusciter' : null;
    }

    /**
     * A session opened on another character through the admin console.
     * `session open` replaces mainPlayerId; driving one's own PNJ keeps it,
     * so playerId alone cannot tell the two apart.
     */
    private static function isOpenedSession(): bool
    {
        return isset($_SESSION['originalPlayerId'])
            && (int) $_SESSION['originalPlayerId'] !== (int) ($_SESSION['mainPlayerId'] ?? 0);
    }

    /**
     * The character's last events — enough to understand how one died.
     * Same "Du personnage" filter as logs.php?self: the dead is actor
     * or target of every row.
     */
    private static function renderLastEvents(Player $player): void
    {
        $logs = array_slice(
            self::aboutPlayer(Log::get($player, THREE_DAYS, 'light'), (int) $player->id),
            0,
            self::MAX_EVENTS
        );

        if ($logs === []) {
            echo '<p class="aoo-notice-empty">Aucun événement récent.</p>';

            return;
        }

        // Same rendering as the HUD events feed, detail folds included.
        echo '<h2>Vos derniers instants</h2>';
        echo '<div class="aoo-notice-events">';

        $playerService = new PlayerService($player->id);

        foreach ($logs as $e) {
            echo FeedRenderer::renderEventItem($playerService, $player, $e);
        }

        echo '</div>';
    }

    /**
     * @param object[] $logs
     * @return object[]
     */
    public static function aboutPlayer(array $logs, int $playerId): array
    {
        return array_values(array_filter(
            $logs,
            fn (object $e): bool => (int) $e->player_id === $playerId || (int) $e->target_id === $playerId
        ));
    }
}
