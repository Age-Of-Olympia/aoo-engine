<?php

namespace App\View\Hud;

use App\Service\Player\CharacterCounters;
use App\Service\PlayerEffectService;
use App\Service\RaceService;
use App\View\MatriculeView;
use Classes\Player;
use Classes\Str;

/**
 * Barre de statut persistante du HUD.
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
    /** @param bool $newBoard on the new board's page (board.php): its toggle leads back to the current board */
    public static function render(Player $player, bool $newBoard = false): void
    {
        $player->get_data(false);

        $raceJson = (new RaceService())->getRaceData($player->data->race);
        $raceName = is_object($raceJson) ? $raceJson->name : $player->data->race;

        $place = self::place($player);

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
        /* Jauge intégrée : la part MANQUANTE teinte la pilule depuis la
         * droite (sang pour les PV, encre pour la dépense) — pleine, la
         * pilule reste papier vierge. */
        foreach (CharacterCounters::of($player) as $counter) {
            echo self::pill(
                $counter['key'],
                $counter['label'],
                $counter['value'],
                $counter['title'],
                $counter['tone'] === null ? '' : ' hud-pill--' . $counter['tone'],
                $counter['missingPct']
            );
        }
        echo self::effectChips($player);
        echo '</div>';

        echo '<div class="hud-place">'
            /* Plan name in its own span: the mobile bar hides it and
             * keeps the coordinates (css/hud.css). */
            . '<span id="hud-location" title="Position actuelle">'
            . '<span class="hud-plan">' . $place['plan'] . ' — </span>'
            . '(' . $place['x'] . ', ' . $place['y'] . ', ' . $place['z'] . ')'
            . ($place['biome'] === null ? '' : '<span class="hud-biome"> · ' . htmlspecialchars($place['biome'], ENT_QUOTES, 'UTF-8') . '</span>')
            . '</span>'
            . '<sup>' . self::nextTurn($player) . '</sup>'
            . '</div>';

        echo '<div class="hud-quick">';
        $shortcuts = self::shortcuts($player, $newBoard);
        foreach ($shortcuts as $shortcut) {
            echo self::shortcutHtml($shortcut);
        }
        if (array_intersect(array_column($shortcuts, 'kind'), ['release', 'sudo']) !== []) {
            echo self::shortcutScripts();
        }
        echo '</div>';

        echo '</header>';

        echo Str::minify(ob_get_clean());
    }

    /**
     * The top bar's shortcuts, as data: back to one's own character when
     * driving another (a PNJ, a building), the admin panel and the map
     * editor for who holds the rights (or a button that enables them
     * first), redrawing the board, the rankings, the forum and its unread
     * count, the profile, the main menu, logging out. `label` names them
     * in the phone drawer; `title` is their tooltip.
     *
     * @return list<array{kind: string, icon: string, label: string, title: string, href?: string, badge?: int}>
     */
    public static function shortcuts(Player $player, bool $newBoard = false): array
    {
        $shortcuts = [];
        // While both boards live side by side, those who try the new one switch from one to the other
        if (\App\Module\Modules::on(\App\Module\Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
            // A switch: lit while the new board is on
            $shortcuts[] = $newBoard
                ? ['kind' => 'link', 'href' => 'index.php?board=old', 'icon' => 'ra-chessboard', 'label' => 'Nouveau plateau', 'title' => 'Nouveau plateau activé : revenir à l\'ancien', 'on' => true]
                : ['kind' => 'link', 'href' => 'board.php?board=new', 'icon' => 'ra-chessboard', 'label' => 'Nouveau plateau', 'title' => 'Nouveau plateau désactivé : l\'essayer', 'on' => false];
        }
        // Impersonation stop: a full identity switch moves mainPlayerId too and shows nothing
        $mainId = (int) ($_SESSION['mainPlayerId'] ?? 0);
        if ($mainId > 0 && (int) $player->id !== $mainId) {
            $shortcuts[] = ['kind' => 'release', 'icon' => 'ra-player', 'label' => 'Reprendre son personnage', 'title' => 'Reprendre son personnage'];
        }
        $isAdmin = \App\Service\AdminAuthorizationService::isAdmin();
        $canElevate = \App\Service\AdminAuthorizationService::canElevate();
        if ($isAdmin) {
            $shortcuts[] = ['kind' => 'link', 'href' => 'admin/', 'icon' => 'ra-cog', 'label' => 'Panneau d\'administration', 'title' => 'Panneau d\'administration'];
        } elseif ($canElevate) {
            $shortcuts[] = ['kind' => 'sudo', 'href' => 'admin/', 'icon' => 'ra-cog', 'label' => 'Administration', 'title' => 'Activer ses droits et ouvrir le panneau d\'administration'];
        }
        // The map editor, under the same access rule as the page itself
        if ($isAdmin) {
            $shortcuts[] = ['kind' => 'link', 'href' => 'tiled.php', 'icon' => 'ra-hammer', 'label' => 'Éditer le damier', 'title' => 'Éditer le damier'];
        } elseif ((int) $player->id < 0 && $canElevate) {
            // On a PNJ the rights only wait for sudo; on a PJ the button waits for sudo to have been typed
            $shortcuts[] = ['kind' => 'sudo', 'href' => 'tiled.php', 'icon' => 'ra-hammer', 'label' => 'Tiled', 'title' => 'Activer ses droits et éditer le damier'];
        }

        return [
            ...$shortcuts,
            // The board is cached per player: this is the screen where a stale cache shows
            ['kind' => 'link', 'href' => 'refresh_view.php?retour=1', 'icon' => 'ra-cycle', 'label' => 'Redessiner la vue', 'title' => 'Redessiner la vue'],
            ['kind' => 'link', 'href' => 'classements.php', 'icon' => 'ra-trophy', 'label' => 'Classements', 'title' => 'Classements'],
            // The forum's home (categories); its unread topics as an orange badge
            ['kind' => 'link', 'href' => 'forum.php', 'icon' => 'ra-speech-bubbles', 'label' => 'Forum', 'title' => 'Forum — ' . self::lastPostTitle($player),
                'badge' => (new \App\Service\ForumService())->GetUnreadCount($player)],
            ['kind' => 'link', 'href' => 'account.php', 'icon' => 'ra-wrench', 'label' => 'Profil', 'title' => 'Profil'],
            ['kind' => 'link', 'href' => 'index.php?menu', 'icon' => 'ra-castle-emblem', 'label' => 'Menu principal', 'title' => 'Menu principal'],
            ['kind' => 'link', 'href' => 'index.php?logout', 'icon' => 'ra-footprint', 'label' => 'Se déconnecter', 'title' => 'Se déconnecter'],
        ];
    }

    /**
     * A shortcut as the top bar draws it, icon only, or as the phone
     * drawer draws it, named (`$named`).
     *
     * @param array{kind: string, icon: string, label: string, title: string, href?: string, badge?: int, on?: bool} $shortcut a switch carries `on`, lit while it is
     */
    public static function shortcutHtml(array $shortcut, bool $named = false): string
    {
        $icon = '<span class="ra ' . $shortcut['icon'] . '"></span>' . ($named ? ' ' . $shortcut['label'] : '');
        $badge = ($shortcut['badge'] ?? 0) > 0 ? '<span id="forum-unread-badge" class="cartouche bulle">' . $shortcut['badge'] . '</span>' : '';
        $title = htmlspecialchars($shortcut['title'], ENT_QUOTES);
        $clone = $named ? ' class="hud-quick-clone"' : '';

        return match ($shortcut['kind']) {
            'release' => $named
                ? '<a' . $clone . ' title="' . $title . '"><button class="hud-stop-impersonation">' . $icon . '</button></a>'
                : '<button id="hud-stop-impersonation" class="hud-stop-impersonation" title="' . $title . '">' . $icon . '</button>',
            'sudo' => $named
                ? '<a' . $clone . ' title="' . $title . '" data-label="' . $shortcut['label'] . '"><button class="hud-sudo-open" data-href="' . $shortcut['href'] . '">' . $icon . '</button></a>'
                : '<button class="hud-sudo-open" data-href="' . $shortcut['href'] . '" data-label="' . $shortcut['label'] . '" title="' . $title . '">' . $icon . '</button>',
            default => '<a' . $clone . ' href="' . $shortcut['href'] . '"' . ($shortcut['href'] === 'forum.php' ? ' data-label="Forum"' : '') . ' title="' . $title . '">'
                . '<button' . (($shortcut['on'] ?? false) ? ' class="hud-quick--on" aria-pressed="true"' : (isset($shortcut['on']) ? ' aria-pressed="false"' : '')) . '>' . $icon . $badge . '</button></a>',
        };
    }

    /**
     * What the release and sudo buttons do, wherever they are (top bar or
     * drawer): delegated, namespaced, so a page that loads them twice
     * still answers once.
     */
    public static function shortcutScripts(): string
    {
        // A module: it runs after the scripts the page defers (jQuery on the new board)
        return '<script type="module">
                $(document).off("click.stopImpersonation", ".hud-stop-impersonation")
                    .on("click.stopImpersonation", ".hud-stop-impersonation", function(){
                        aooGestureFetch("api/faction/drive.php", { action: "release" }, function(){
                            document.location = "index.php";
                        });
                    });
                $(document).off("click.sudoOpen", ".hud-sudo-open")
                    .on("click.sudoOpen", ".hud-sudo-open", function(){
                        var href = $(this).data("href");
                        aooGestureFetch("api/account/sudo.php", {}, function(){
                            document.location = href;
                        });
                    });
            </script>';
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

            $title = $effectService->summary($effect->getName(), $effect->getValue())
                . ' · ' . PlayerEffectService::describeRemaining($effect->getEndTime());
            $icon = $effectService->getIcon($effect->getName());

            $chips .= '<span class="hud-pill hud-pill--effect" title="' . htmlspecialchars($title, ENT_QUOTES) . '">'
                . '<span class="ra ' . $icon . '"></span>'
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

    /** The top biome of the player's cell, after the coordinates; the cell panel lists them all. */
    /**
     * Where the character stands, as the top bar says it: the plan's name,
     * the coordinates and the first biome of the cell, if any.
     *
     * @return array{plan: string, x: int, y: int, z: int, biome: ?string}
     */
    public static function place(Player $player): array
    {
        $coords = $player->getCoords();
        $planJson = plans()->read($coords->plan);
        $biomes = (new \App\Service\Map\BiomeCellService())->namesAt((string) $coords->plan, (int) $coords->x, (int) $coords->y, (int) $coords->z, (int) $player->id);

        return [
            'plan' => is_object($planJson) ? (string) $planJson->name : '?',
            'x' => (int) $coords->x,
            'y' => (int) $coords->y,
            'z' => (int) $coords->z,
            'biome' => $biomes[0] ?? null,
        ];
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
                . ' -reactive\');" class="tx-danger" title="Nouveau Tour Désactivé (click to copy command)">⌀</a>';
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
        return html_entity_decode(strip_tags((string) $lastPost), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
