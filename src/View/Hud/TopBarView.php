<?php

namespace App\View\Hud;

use App\Service\PlayerEffectService;
use App\Service\RaceService;
use App\View\MatriculeView;
use Classes\Player;
use Classes\Str;

/**
 * Barre de statut persistante du nouveau HUD (option newHud).
 *
 * Remplace InfosView en mode HUD : reprend ses deux éléments porteurs
 * (#player-avatar avec data-id, hôte de la pastille missives posée par
 * js/main.js, et #next-turn-timer) et ajoute les pastilles de caracs.
 *
 * IMPORTANT : ne pas réutiliser ici les ids #mvt-counter / #action-counter.
 * Ils appartiennent au panneau de caracs (CaracsPanelRenderer) où le
 * tutoriel vient les surligner ; les dupliquer casserait ce ciblage.
 */
final class TopBarView
{
    /** Caracs consommables affichées en restant/total (cf. CARACS_RECOVER). */
    private const CONSUMABLE_PILLS = ['a', 'mvt', 'pv', 'pm'];

    public static function render(Player $player): void
    {
        $player->get_data(false);

        $caracsJson = $player->get_caracsJson();
        $turnJson = $player->get_turnJson();
        $coords = $player->getCoords();

        $raceJson = (new RaceService())->getRaceData($player->data->race);
        $raceName = is_object($raceJson) ? $raceJson->name : $player->data->race;

        $planJson = plans()->read($coords->plan);
        $planName = is_object($planJson) ? $planJson->name : '?';

        ob_start();

        echo '<header id="hud-topbar" data-live="' . self::liveSignature($player->id) . '">';

        /* Hamburger (mobile uniquement, masqué en CSS ≥1024px) :
         * ouvre le rail en tiroir latéral. */
        echo '<button id="hud-burger" title="Menu" aria-label="Menu">&#9776;</button>';

        echo '<div class="hud-chip">'
            . '<div id="player-avatar" data-id="' . $player->id . '" data-new-mails="' . htmlspecialchars((string) json_encode($player->get_new_mails(all: true))) . '">'
            . '<a href="pnjs.php"><img src="' . $player->data->avatar . '" alt="" /></a>'
            . '</div>'
            . '<div class="hud-chip-id">'
            . '<a id="hud-chip-name" href="infos.php?targetId=' . $player->id . '">' . $player->data->name . '</a>'
            . '<sup>' . $raceName . ' · Rang ' . $player->data->rank . ' · mat.' . MatriculeView::label($player) . '</sup>'
            . '</div>'
            . '</div>';

        echo '<div class="hud-pills">';
        foreach (self::CONSUMABLE_PILLS as $k) {
            $total = (int) $caracsJson->$k;

            /* A pool the TYPE does not grant stays off the bar: a
             * building with only A and PV shows only A and PV. A
             * character's four maxima are never zero — no change. */
            if ($total === 0) {
                continue;
            }

            $remaining = isset($turnJson->$k) ? (int) $turnJson->$k : $total;
            $value = isset($turnJson->$k)
                ? $turnJson->$k . '/' . $caracsJson->$k
                : (string) $caracsJson->$k;
            /* Jauge intégrée : la part MANQUANTE teinte la pilule
             * depuis la droite (sang pour les PV, encre pour la
             * dépense) — pleine, la pilule reste papier vierge. Les
             * dégâts se voient d'un coup d'œil dès la connexion
             * (retours joueurs juillet 2026). */
            $missing = (int) round(100 - $remaining / $total * 100);
            echo self::pill($k, CARACS[$k], $value, CARACS_TXT[$k], '', $missing);
        }

        /* Faith and energy belong to PERSONS (the entity design's own
         * grouping — put_malus already early-returns on structures): a
         * driven building carries neither. */
        if (!\App\Enum\EntityCategory::fromPlayerType($player->data->player_type ?? null)->isStructure()) {
            echo self::pill('pf', 'PF', (string) $player->data->pf, 'Points de Foi');
            echo self::pill('en', 'EN', (string) $player->data->energie, 'Énergie');
        }
        if ($player->data->malus > 0) {
            echo self::pill(
                'malus',
                'Malus',
                (string) $player->data->malus,
                'Malus : -' . $player->data->malus . ' aux jets de défense',
                ' hud-pill--warn'
            );
        }
        if (!empty($caracsJson->esquive)) {
            echo self::pill(
                'esquive',
                'Esq',
                (string) $caracsJson->esquive,
                'Esquive',
                $caracsJson->esquive < 0 ? ' hud-pill--warn' : ' hud-pill--bonus'
            );
        }
        echo self::effectChips($player);
        echo '</div>';

        echo '<div class="hud-place">'
            /* Plan name in its own span: the mobile bar hides it and
             * keeps the coordinates (css/hud.css). */
            . '<span id="hud-location" title="Position actuelle">'
            . '<span class="hud-plan">' . $planName . ' — </span>'
            . '(' . $coords->x . ', ' . $coords->y . ', ' . $coords->z . ')'
            . self::biomes($coords)
            . '</span>'
            . '<sup>' . self::nextTurn($player) . '</sup>'
            . '</div>';

        echo '<div class="hud-quick">';

        /* Impersonation STOP — one return gesture for every mask: a PNJ
         * or a driven building alike go back to the account's main
         * character. Hidden when playing oneself; a full identity
         * switch (session open) moves mainPlayerId too and shows
         * nothing. Fragment script: delegated, namespaced. */
        $mainId = (int) ($_SESSION['mainPlayerId'] ?? 0);
        if ($mainId > 0 && (int) $player->id !== $mainId) {
            echo '<button id="hud-stop-impersonation" title="Reprendre son personnage">'
                . '<span class="ra ra-player"></span></button>'
                . '<script>
                    $(document).off("click.stopImpersonation", "#hud-stop-impersonation")
                        .on("click.stopImpersonation", "#hud-stop-impersonation", function(){
                            aooGestureFetch("api/faction/drive.php", { action: "release" }, function(){
                                document.location = "index.php";
                            });
                        });
                </script>';
        }

        /* Panneau d'administration (/admin) pour tout compte qui détient
         * des droits : désactivés, le bouton les active d'abord
         * (api/account/sudo.php). Le menu n'y montre que ce que son niveau
         * ouvre. Fragment script: delegated, namespaced (below). */
        if (\App\Service\AdminAuthorizationService::isAdmin()) {
            echo '<a href="admin/" title="Panneau d\'administration">'
                . '<button><span class="ra ra-cog"></span></button></a>';
        } elseif (\App\Service\AdminAuthorizationService::canElevate()) {
            echo '<button class="hud-sudo-open" data-href="admin/" data-label="Administration" title="Activer ses droits et ouvrir le panneau d\'administration">'
                . '<span class="ra ra-cog"></span></button>';
        }

        /* L'éditeur de carte, pour qui y a droit. Il se trouvait par son
         * adresse et rien d'autre : même condition d'accès que la page
         * elle-même (AdminAuthorizationService), pour qu'un bouton affiché
         * ne mène jamais à un refus. */
        if (\App\Service\AdminAuthorizationService::isAdmin()) {
            echo '<a href="tiled.php" title="Éditer le damier">'
                . '<button><span class="ra ra-hammer"></span></button></a>';
        } elseif ((int) $player->id < 0 && \App\Service\AdminAuthorizationService::canElevate()) {
            /* On a PNJ the rights only wait for sudo; on a PJ the button
             * waits for sudo to have been typed. */
            echo '<button class="hud-sudo-open" data-href="tiled.php" data-label="Tiled" title="Activer ses droits et éditer le damier">'
                . '<span class="ra ra-hammer"></span></button>';
        }

        /* A button standing for disabled rights: enable them
         * (api/account/sudo.php), then go where it leads. */
        if (\App\Service\AdminAuthorizationService::canElevate()) {
            echo '<script>
                $(document).off("click.sudoOpen", ".hud-sudo-open")
                    .on("click.sudoOpen", ".hud-sudo-open", function(){
                        var href = $(this).data("href");
                        aooGestureFetch("api/account/sudo.php", {}, function(){
                            document.location = href;
                        });
                    });
            </script>';
        }

        /* Redraw the board from the board: it is cached per player, and
         * this is the screen where a stale cache shows. Desktop bar too. */
        echo '<a href="refresh_view.php?retour=1" title="Redessiner la vue">'
            . '<button><span class="ra ra-cycle"></span></button></a>';

        /* Badge orange : sujets de forum non lus (les missives ont déjà
         * leurs pastilles rouge — personnage courant — et bleue —
         * autres personnages). Rafraîchi à chaud par js/hud.js via
         * check_forum.php quand un sujet est lu en panneau. */
        $forumUnread = (new \App\Service\ForumService())->GetUnreadCount($player);
        $forumBadge = $forumUnread > 0
            ? '<span id="forum-unread-badge" class="cartouche bulle">' . $forumUnread . '</span>'
            : '';

        /* Icônes seules, comme le rail : le libellé vit dans le title
         * (infobulle ici, texte dans le tiroir mobile via js/hud.js). */
        echo '<a href="classements.php" title="Classements"><button><span class="ra ra-trophy"></span></button></a>'
            /* Le bouton mène à l'ACCUEIL du forum (catégories) ; les
             * derniers messages y restent à un clic. */
            . '<a href="forum.php" data-label="Forum" title="Forum — ' . self::lastPostTitle($player) . '"><button><span class="ra ra-speech-bubbles"></span>' . $forumBadge . '</button></a>'
            . '<a href="account.php" title="Profil"><button><span class="ra ra-wrench"></span></button></a>'
            . '<a href="index.php?menu" title="Menu principal"><button><span class="ra ra-castle-emblem"></span></button></a>'
            . '<a href="index.php?logout" title="Se déconnecter"><button><span class="ra ra-footprint"></span></button></a>'
            . '</div>';

        echo '</header>';

        echo Str::minify(ob_get_clean());
    }

    /**
     * Fingerprint of what the pills show: spent/gained points (bonus rows),
     * malus, faith, energy, effects and the turn clock. The HUD poll
     * compares it to the rendered one and redraws the bar when it moved.
     */
    public static function liveSignature(int $playerId): string
    {
        $row = (new \Classes\Db())->exe(
            'SELECT CONCAT_WS("|",
                (SELECT GROUP_CONCAT(name, ":", n ORDER BY name) FROM players_bonus WHERE player_id = ?),
                (SELECT CONCAT_WS(",", malus, pf, energie) FROM players WHERE id = ?),
                (SELECT GROUP_CONCAT(name, ":", COALESCE(endTime, "") ORDER BY name) FROM players_effects WHERE player_id = ?),
                (SELECT next_turn_time FROM turns WHERE player_id = ?)
            ) AS live',
            array($playerId, $playerId, $playerId, $playerId)
        )->fetch_object();

        return md5((string) ($row->live ?? ''));
    }

    /**
     * Effets actifs du personnage (adrénaline, eau, feu…) en pastilles
     * d'icônes à côté des caracs — visibles dès la connexion, sans
     * ouvrir la fiche (retours joueurs juillet 2026). Bureau seulement
     * (masqués en CSS sur mobile, le bandeau y est déjà plein) ; le
     * conteneur #hud-effects est re-rendu par js/hud.js après chaque
     * action, même quand un effet apparaît ou disparaît.
     */
    private static function effectChips(Player $player): string
    {
        $chips = '';
        $count = 0;
        $effectService = new \App\Service\EffectService();

        foreach ((new PlayerEffectService())->getEffectsByPlayerId($player->id) as $effect) {

            if ($effectService->isHidden($effect->getName())) {
                continue;
            }

            $endTime = PlayerEffectService::describeRemaining($effect->getEndTime());

            $what = $effectService->describe($effect->getName(), (int) ($effect->getValue() ?? 1), false);
            $title = ucfirst($effect->getName()) . ' (' . $effect->getValue() . ') · ' . $endTime . ($what !== '' ? ' · ' . $what : '');
            $icon = $effectService->getIcon($effect->getName());

            $chips .= '<span class="hud-pill hud-pill--effect" title="' . htmlspecialchars($title, ENT_QUOTES) . '">'
                . '<span class="ra ' . $icon . '"' . $effectService->getIconStyle($effect->getName()) . '></span>'
                . '</span>';
            $count++;
        }

        /* Mobile only (CSS): one counted chip instead of the row, a
         * link to the sheet where the effects are listed. */
        if ($count > 0) {
            $chips .= '<a class="hud-pill hud-pill--effects-count" href="infos.php?targetId=' . $player->id . '"'
                . ' title="' . $count . ' effet' . ($count > 1 ? 's' : '') . ' actif' . ($count > 1 ? 's' : '') . '">'
                . '<span class="ra ra-aura"></span><span class="hud-pill-value">' . $count . '</span></a>';
        }

        return '<span id="hud-effects">' . $chips . '</span>';
    }

    /** The biome the player stands in, after the coordinates; both of them on a transition. */
    private static function biomes(object $coords): string
    {
        $names = (new \App\Service\Map\BiomeCellService())->namesAt((string) $coords->plan, (int) $coords->x, (int) $coords->y);

        return $names === []
            ? ''
            : '<span class="hud-biome"> · ' . htmlspecialchars(implode(' / ', $names), ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /**
     * @param int|null $missingPct part manquante en % (0-100) : teinte
     *                             la pilule depuis la droite (jauge
     *                             intégrée, css/hud.css) ; null = pas
     *                             de jauge (PF, EN, malus…)
     */
    private static function pill(string $key, string $label, string $value, string $title, string $extraClass = '', ?int $missingPct = null): string
    {
        $class = 'hud-pill' . $extraClass;
        $style = '';

        if ($missingPct !== null) {
            $class .= ' hud-pill--gauge';
            $style = ' style="--hud-missing: ' . $missingPct . '%;"';
        }

        return '<span class="' . $class . '"' . $style . ' id="hud-pill-' . $key . '" title="' . $title . '">'
            . '<span class="hud-pill-label">' . $label . '</span>'
            . '<span class="hud-pill-value">' . $value . '</span>'
            . '</span>';
    }

    /**
     * Prochain tour — horaire informatif, volontairement sans compte à
     * rebours (choix de design : la DLA laisse ~18h pour jouer, aucune
     * urgence à afficher). Logique portée d'InfosView, y compris le
     * marqueur admin ⌀ « Nouveau Tour désactivé ».
     */
    private static function nextTurn(Player $player): string
    {
        $timeToNextTurn = Str::convert_time($player->data->nextTurnTime - time());

        $adminInfos = '';
        if ($player->id == $_SESSION['originalPlayerId']) {
            $_SESSION['nonewturn'] = false;
        } elseif (isset($_SESSION['nonewturn']) && $_SESSION['nonewturn']) {
            $adminInfos = ' <a href="#" onclick="navigator.clipboard.writeText(\'session open ' . $player->id
                . ' -reactive\');" style="color: #e50000;" title="Nouveau Tour Désactivé (click to copy command)">⌀</a>';
        }

        return 'Prochain tour à <a href="#" id="next-turn-timer" title="dans ' . $timeToNextTurn . '">'
            . date('H:i', $player->data->nextTurnTime) . '</a>' . $adminInfos;
    }

    /** Extrait du dernier message du forum (général ou faction), pour l'info-bulle. */
    private static function lastPostTitle(Player $player): string
    {
        $lastPostJson = json()->decode('forum', 'lastPosts');

        $lastPostTime = $lastPostJson->general->time ?? 0;
        $lastPost = $lastPostJson->general->text ?? '';

        foreach ([$player->data->faction, $player->data->secretFaction ?? ''] as $faction) {
            if ($faction !== '' && !empty($lastPostJson->{$faction}) && $lastPostJson->{$faction}->time > $lastPostTime) {
                $lastPostTime = $lastPostJson->{$faction}->time;
                $lastPost = $lastPostJson->{$faction}->text;
            }
        }

        /* Le texte stocké contient déjà des entités HTML (htmlentities
         * dans Forum::refresh_last_posts) : on les décode avant de ré-échapper,
         * sinon l'info-bulle affiche « D&eacute;cision » littéralement. */
        $text = html_entity_decode(strip_tags((string) $lastPost), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return htmlspecialchars($text, ENT_QUOTES);
    }
}
