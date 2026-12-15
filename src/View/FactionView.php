<?php

namespace App\View;

use App\Service\FactionService;
use App\Service\RaceService;

class FactionView
{
    /**
     * @param array<string, mixed>|null $manage the ACTOR's role row
     *        (FactionService::roleOf) — null: plain roster, no gestures.
     *        The flags decide which column cells render; the endpoint
     *        re-checks them server-side either way.
     */
    public static function renderFaction($player,$facJson,$res, ?array $manage = null): void
    {

        $mayKick = !empty($manage['kickMember']);
        $mayEditRole = !empty($manage['editRole']);
        $mayAdd = !empty($manage['addMember']);
        $manages = $mayKick || $mayEditRole;

        self::sectionOpen('membres', 'Membres', open: true);

        echo '
    <table border="1" class="marbre" align="center">
    ';

        echo '
    <tr>
        <th></th>
        <th>Nom</th>
        <th>Peuple</th>
        <th>Xp</th>
        <th>Rang</th>
        <th>Territoire</th>
        ' . ($manages ? '<th>Gestion</th>' : '') . '
    </tr>
    ';

        $raceService = new RaceService();

        /* Territory is shown only to a member whose rank holds showPosition */
        $mayShowPosition = (new FactionService())->mayInFaction((int) $player->id, (string) $_GET['faction'], 'showPosition');

        while ($row = $res->fetch_object()) {


            $raceJson = $raceService->getRaceData($row->race);

            $planJson = plans()->read($row->plan);

            if (!$planJson) {

                $planName = '?';
            } else {

                $planName = $planJson->name;
            }


            echo '
        <tr>
            <td>
                <img src="' . $row->avatar . '" />
            </td>
            <td>
                <a href="infos.php?targetId=' . $row->id . '">' . $row->name . '</a>
            </td>
            <td>
                ' . ($raceJson?->name ?? '???') . '
            </td>
            <td>
                ' . $row->xp . '
            </td>
            <td>
                ' . self::roleTitle($facJson->role[$row->factionRole] ?? null, (int) ($row->factionRoleVariant ?? 0)) . '
            </td>
            <td>
                ';


            // simulate target as a Player()
            $target = (object) array(
                'data' => (object) array(
                    'faction' => $_GET['faction'],
                    'secretFaction' => ""
                )
            );

            if ($mayShowPosition && $player->check_share_factions($target)) {

                echo $planName;
            } else {

                echo '?';
            }

            echo '
            </td>
            ';

            if ($manages) {
                echo '<td>';

                if ($mayEditRole) {
                    /* Highest rank first, and BOTH names of a rank offered as
                     * if they were two — the member bears the chosen one. */
                    echo '<select class="faction-role-select" data-target="' . (int) $row->id . '">';
                    foreach (array_reverse(array_keys($facJson->role)) as $position) {
                        $role = $facJson->role[$position];
                        $memberVariant = (int) ($row->factionRoleVariant ?? 0);

                        echo '<option value="' . (int) $position . ':0"'
                            . ((int) $position === (int) $row->factionRole && $memberVariant === 0 ? ' selected' : '') . '>'
                            . htmlspecialchars($role->name, ENT_QUOTES, 'UTF-8') . '</option>';

                        if (!empty($role->nameAlt)) {
                            echo '<option value="' . (int) $position . ':1"'
                                . ((int) $position === (int) $row->factionRole && $memberVariant === 1 ? ' selected' : '') . '>'
                                . htmlspecialchars($role->nameAlt, ENT_QUOTES, 'UTF-8') . '</option>';
                        }
                    }
                    echo '</select> ';
                }

                if ($mayKick && (int) $row->id !== (int) $player->id) {
                    echo '<button class="faction-kick-btn" data-target="' . (int) $row->id . '"'
                        . ' data-name="' . htmlspecialchars($row->name, ENT_QUOTES, 'UTF-8') . '">Renvoyer</button>';
                }

                echo '</td>';
            }

            echo '
        </tr>
        ';
        }

        echo '
    </table>
    ';

        if ($mayAdd) {
            echo '
    <p>
        <input type="text" id="faction-add-name" placeholder="Nom du personnage" maxlength="100">
        <button id="faction-add-btn">Recruter</button>
        <small>Un personnage sans faction rejoint au rang par défaut.</small>
    </p>
    ';
        }

        self::sectionClose();

        if (!empty($manage['initRole'])) {
            self::renderLadder((string) ($_GET['faction'] ?? ''), (int) $manage['position']);
        }

        if ($manages || $mayAdd || !empty($manage['initRole'])) {
            self::renderManageScript((string) ($_GET['faction'] ?? ''));
        }
    }

    /**
     * A collapsible SECTION of the page: native details/summary — no
     * JS needed to fold — whose content scrolls sideways inside the
     * panel instead of overflowing it. The page script remembers each
     * section's state per session.
     */
    private static function sectionOpen(string $key, string $title, bool $open = false): void
    {
        echo '
    <details class="faction-section" data-section="' . $key . '"' . ($open ? ' open' : '') . '>
    <summary><h2>' . $title . '</h2></summary>
    <div class="faction-scroll">
    ';
    }

    private static function sectionClose(): void
    {
        echo '
    </div>
    </details>
    ';
    }

    /** The title a MEMBER bears: the half their variant chose (Roi or Reine). */
    public static function roleTitle(?object $role, int $variant): string
    {
        if ($role === null) {
            return '?';
        }

        $title = $variant === 1 && !empty($role->nameAlt) ? $role->nameAlt : $role->name;

        return htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    }

    /**
     * The ladder editor — the initRole holder's gesture, on ranks strictly
     * below their own: nobody rewrites their own charter. The SUMMIT alone
     * also rules the structure: landing rank, order, add and remove. The
     * endpoint re-checks everything.
     */
    private static function renderLadder(string $factionCode, int $actorPosition): void
    {
        $flagLabels = array_intersect_key(
            \App\Entity\FactionRole::FLAG_LABELS,
            array_flip(\App\Entity\FactionRole::grantableFlags())
        );

        $service = new \App\Service\FactionService();
        $isTop = $actorPosition === $service->topPositionOf($factionCode);

        // One's own rank joins the list: its NAMES rename, its flags freeze.
        // Highest rung first — the ladder reads down from the summit.
        $editable = array_filter(
            $service->rolesOf($factionCode),
            static fn (array $role): bool => (int) $role['position'] <= $actorPosition
        );
        usort($editable, static fn (array $a, array $b): int => $b['position'] <=> $a['position']);

        if ($editable === []) {
            return;
        }

        self::sectionOpen('echelle', 'Échelle des rangs');

        echo '
    <table border="1" class="marbre" align="center">
    <tr><th>Rang</th><th>Autorise</th><th></th></tr>
    ';

        foreach ($editable as $role) {
            $isOwn = (int) $role['position'] === $actorPosition;

            /* Both names share the rank's cell, stacked — two columns of
             * inputs forced a sideways scroll on half a screen. */
            echo '
        <tr class="faction-ladder-row" data-position="' . (int) $role['position'] . '">
            <td class="faction-ladder-names">
                <input type="text" class="faction-ladder-name" maxlength="100"
                 value="' . htmlspecialchars((string) $role['name'], ENT_QUOTES, 'UTF-8') . '">
                <input type="text" class="faction-ladder-name-alt" maxlength="100"
                 placeholder="Second nom (Roi / Reine)"
                 value="' . htmlspecialchars((string) ($role['name_alt'] ?? ''), ENT_QUOTES, 'UTF-8') . '">
            </td>
            <td>';

            // One's own flags freeze: names rename, power does not self-grant.
            foreach ($flagLabels as $flag => $label) {
                echo '<label style="margin-right: 8px; white-space: nowrap;">'
                    . '<input type="checkbox" class="faction-ladder-flag" data-flag="' . $flag . '"'
                    . (!empty($role[$flag]) ? ' checked' : '') . ($isOwn ? ' disabled' : '') . '> ' . $label . '</label> ';
            }

            /* One gesture per line: the row of five controls pushed the
             * table past the panel. The arrows stay paired — they are
             * one gesture with two directions. */
            echo '</td>
            <td><div class="faction-ladder-actions">
                <button class="faction-ladder-save">Enregistrer</button>';

            if ($isTop && !$isOwn) {
                echo '
                <span class="faction-ladder-arrows">
                    <button class="faction-ladder-move" data-direction="1" title="Monter d\'un cran">&#8593;</button>
                    <button class="faction-ladder-move" data-direction="-1" title="Descendre d\'un cran">&#8595;</button>
                </span>
                <label style="white-space: nowrap;"><input type="radio" name="faction-ladder-landing" class="faction-ladder-landing"'
                    . (!empty($role['defaultRole']) ? ' checked' : '') . '> ' . \App\Entity\FactionRole::FLAG_LABELS['defaultRole'] . '</label>
                <button class="faction-ladder-remove" data-name="' . htmlspecialchars((string) $role['name'], ENT_QUOTES, 'UTF-8') . '">Retirer</button>';
            }

            echo '
            </div></td>
        </tr>
        ';
        }

        echo '
    </table>
    ';

        if ($isTop) {
            echo '
    <p>
        <input type="text" id="faction-ladder-add-name" placeholder="Nom du nouveau rang" maxlength="100">
        <button id="faction-ladder-add">Ajouter un rang</button>
        <small>Il entre juste sous le sommet — les flèches le placent ensuite.
        Un rang ne se retire que vide, et jamais le rang d\'accueil.</small>
    </p>
    ';
        } else {
            echo '
    <p><small>Seuls les rangs sous le vôtre se règlent ici — la structure de l\'échelle
    (ajout, ordre, rang d\'accueil) appartient au rang le plus haut.</small></p>
    ';
        }

        self::sectionClose();
    }

    /**
     * The gestures post to api/faction/members.php; the panel reloads on
     * success. Fragment script: delegated, namespaced, off() before on() —
     * it re-executes at every panel load.
     */
    private static function renderManageScript(string $factionCode): void
    {
        ?>
        <script>
        (function(){
            var factionCode = <?php echo json_encode($factionCode); ?>;

            function factionManageCall(payload){
                aooGestureFetch('api/faction/members.php', payload, function(data){
                    aooResultMessage(data).then(function(){
                        aooPanelOrReload('load_faction.php?faction=' + encodeURIComponent(factionCode), 'Faction');
                    });
                });
            }

            $(document).off('click.factionManage', '#faction-add-btn')
                .on('click.factionManage', '#faction-add-btn', function(){
                    var name = ($('#faction-add-name').val() || '').trim();
                    if(!name){ return; }
                    factionManageCall({ action: 'add', name: name });
                });

            $(document).off('click.factionManage', '.faction-kick-btn')
                .on('click.factionManage', '.faction-kick-btn', function(){
                    var $btn = $(this);
                    aooConfirm('Renvoyer ' + $btn.data('name') + ' de la faction ?').then(function(ok){
                        if(!ok){ return; }
                        factionManageCall({ action: 'kick', targetId: $btn.data('target') });
                    });
                });

            $(document).off('change.factionManage', '.faction-role-select')
                .on('change.factionManage', '.faction-role-select', function(){
                    var parts = String($(this).val()).split(':');
                    factionManageCall({
                        action: 'role',
                        targetId: $(this).data('target'),
                        position: parseInt(parts[0], 10),
                        variant: parseInt(parts[1] || '0', 10)
                    });
                });

            $(document).off('click.factionManage', '.faction-ladder-save')
                .on('click.factionManage', '.faction-ladder-save', function(){
                    var $row = $(this).closest('.faction-ladder-row');
                    var flags = {};
                    $row.find('.faction-ladder-flag').each(function(){
                        flags[$(this).data('flag')] = $(this).prop('checked') ? 1 : 0;
                    });
                    factionManageCall({
                        action: 'role-def',
                        position: $row.data('position'),
                        name: ($row.find('.faction-ladder-name').val() || '').trim(),
                        nameAlt: ($row.find('.faction-ladder-name-alt').val() || '').trim(),
                        flags: flags
                    });
                });

            $(document).off('click.factionManage', '.faction-ladder-move')
                .on('click.factionManage', '.faction-ladder-move', function(){
                    factionManageCall({
                        action: 'rank-move',
                        position: $(this).closest('.faction-ladder-row').data('position'),
                        direction: $(this).data('direction')
                    });
                });

            $(document).off('change.factionManage', '.faction-ladder-landing')
                .on('change.factionManage', '.faction-ladder-landing', function(){
                    factionManageCall({
                        action: 'rank-landing',
                        position: $(this).closest('.faction-ladder-row').data('position')
                    });
                });

            $(document).off('click.factionManage', '.faction-ladder-remove')
                .on('click.factionManage', '.faction-ladder-remove', function(){
                    var $btn = $(this);
                    aooConfirm('Retirer le rang « ' + $btn.data('name') + ' » ?').then(function(ok){
                        if(!ok){ return; }
                        factionManageCall({
                            action: 'rank-remove',
                            position: $btn.closest('.faction-ladder-row').data('position')
                        });
                    });
                });

            $(document).off('click.factionManage', '#faction-ladder-add')
                .on('click.factionManage', '#faction-ladder-add', function(){
                    var name = ($('#faction-ladder-add-name').val() || '').trim();
                    if(!name){ return; }
                    factionManageCall({ action: 'rank-add', name: name });
                });
        })();
        </script>
        <?php
    }

    /**
     * The faction's buildings — its assets, shown to its members only (the
     * caller applies that rule, the same one that hides the territory).
     * Members get the lock, contents and command gestures; the upkeep
     * column is the faction's alone (AssetTableView::upkeepCellHtml).
     *
     * @param array<int, array<string, mixed>> $buildings FactionService::buildingsOf() rows
     */
    public static function renderBuildings(array $buildings, bool $mayDrive = false, int $drivenId = 0): void
    {
        if ($buildings === []) {
            return;
        }

        self::sectionOpen('batiments', 'Bâtiments');
        echo AssetTableView::buildingsTable($buildings, $mayDrive, $drivenId, withUpkeep: true);
        self::sectionClose();

        if ($mayDrive) {
            echo AssetTableView::driveScript();
        }
    }

    /**
     * The faction's chests — its standing containers, shown to its
     * members like the buildings: what each holds (for eyes the rank
     * allows), its lock turnable from HERE, and where it stands. With
     * $members (manageChests ranks), each row can be given or abandoned.
     *
     * @param list<array{id: int, name: string, isOpen: bool, x: int, y: int, z: int, plan: string, text: string}> $containers FactionService::containersOf()
     * @param list<array{id: int, name: string}> $members
     */
    public static function renderContainers(array $containers, bool $member = false, int $actorId = 0, array $members = []): void
    {
        $headers = ['Nom'];
        if ($member) {
            $headers[] = 'Contenu';
        }
        array_push($headers, 'État', 'Territoire');
        if ($members !== []) {
            $headers[] = 'Gestion';
        }

        $rows = [];
        foreach ($containers as $chest) {
            $cells = [AssetTableView::entityLinkHtml($chest['id'], $chest['name'])];
            if ($member) {
                $cells[] = AssetTableView::contentsCellHtml($chest['id'], $actorId);
            }
            $cells[] = AssetTableView::stateHtml($chest['id'], $chest['isOpen'], 'Ouvert', 'Fermé')
                . ($member ? AssetTableView::lockCellHtml($chest['id'], $actorId) : '');
            $cells[] = AssetTableView::territoryHtml($chest['plan'], $chest['x'], $chest['y'], $chest['z']);
            if ($members !== []) {
                $cells[] = self::chestStewardCellHtml($chest['id'], $chest['text'], $members);
            }
            $rows[] = $cells;
        }

        self::tableSection('coffres', 'Coffres', $headers, $rows);
    }

    /**
     * The faction's doors: open or shut, the lock turnable from here by
     * the ranks allowed to, and where each stands.
     *
     * @param list<array{id: int, name: string, isOpen: bool, x: int, y: int, z: int, plan: string}> $doors FactionService::doorsOf()
     */
    public static function renderDoors(array $doors, int $actorId): void
    {
        self::tableSection('portes', 'Portes', AssetTableView::DOOR_HEADERS, AssetTableView::doorRows($doors, $actorId));
    }

    /**
     * Give the chest to a member, abandon it to the public, or rewrite its
     * inscription — for the ranks holding manageChests; the endpoint re-checks.
     *
     * @param list<array{id: int, name: string}> $members
     */
    private static function chestStewardCellHtml(int $chestId, string $text, array $members): string
    {
        $options = '<option value="" selected disabled>— Sélectionnez —</option>';
        foreach ($members as $m) {
            $options .= '<option value="' . $m['id'] . '">' . htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') . '</option>';
        }

        return '<select class="faction-chest-member" data-chest="' . $chestId . '">' . $options . '</select>'
            . ' <button class="faction-chest-offer" data-chest="' . $chestId . '">Offrir</button>'
            . ' <button class="faction-chest-abandon" data-chest="' . $chestId . '">Abandonner</button>'
            . ' <button class="faction-chest-inscribe" data-chest="' . $chestId . '"'
            . ' data-text="' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '">Inscription</button>';
    }

    /**
     * Public chests on the faction's bank plans — each one taken back,
     * or left public, by choice.
     *
     * @param list<array{id: int, name: string, plan: string, x: int, y: int, z: int}> $chests FactionChestService::claimableOf()
     */
    public static function renderClaimableChests(array $chests): void
    {
        $rows = [];
        foreach ($chests as $chest) {
            $rows[] = [
                htmlspecialchars($chest['name'], ENT_QUOTES, 'UTF-8'),
                AssetTableView::territoryHtml($chest['plan'], $chest['x'], $chest['y'], $chest['z']),
                '<button class="faction-chest-claim" data-chest="' . $chest['id'] . '">Reprendre</button>',
            ];
        }

        self::tableSection('coffres-publics', 'Coffres publics', ['Nom', 'Territoire', ''], $rows);
    }

    /**
     * The floors of the faction's bank plans, open or closed to its
     * members' chests.
     *
     * @param list<array{plan: string, planName: string, z: int, name: string, open: bool}> $floors FactionChestService::floorsOf()
     */
    public static function renderChestFloors(array $floors): void
    {
        $rows = [];
        foreach ($floors as $floor) {
            $rows[] = [
                htmlspecialchars($floor['planName'], ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($floor['name'], ENT_QUOTES, 'UTF-8'),
                '<input type="checkbox" class="faction-chest-floor"'
                    . ' data-plan="' . htmlspecialchars($floor['plan'], ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-z="' . $floor['z'] . '"' . ($floor['open'] ? ' checked' : '') . ' />',
            ];
        }

        self::tableSection('coffres-niveaux', 'Niveaux des coffres', ['Territoire', 'Niveau', 'Coffres'], $rows);
    }

    /**
     * A folding section holding one table; nothing at all when empty.
     *
     * @param list<string>       $headers
     * @param list<list<string>> $rows    cells as HTML
     */
    private static function tableSection(string $key, string $title, array $headers, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        self::sectionOpen($key, $title);
        echo AssetTableView::table($headers, $rows);
        self::sectionClose();
    }

    /**
     * The faction's JOURNAL — what happened to the house's things:
     * takings, locks turned, commands taken. Members only (the caller
     * gates), newest first, internal theft plainly visible: that is
     * the point.
     *
     * @param array<int, array{time: int, message: string}> $rows FactionLogService::listOf()
     */
    public static function renderJournal(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        self::sectionOpen('journal', 'Journal');

        echo '
    <table border="1" class="marbre" align="center">
    ';

        foreach ($rows as $row) {
            echo '
        <tr>
            <td><small>' . date('d/m H:i', $row['time']) . '</small></td>
            <td>' . htmlspecialchars($row['message'], ENT_QUOTES, 'UTF-8') . '</td>
        </tr>
        ';
        }

        echo '
    </table>
    ';

        self::sectionClose();
    }

    /**
     * The chest management gestures post to their endpoint and reopen
     * the panel; locks are AssetTableView's. Fragment script: delegated,
     * namespaced, off() before on() — it re-executes at every load.
     */
    public static function renderAssetsScript(string $factionCode): void
    {
        echo AssetTableView::script();
        ?>
        <script>
        (function(){
            var factionCode = <?php echo json_encode($factionCode); ?>;

            function reloadFaction(){
                aooPanelOrReload('load_faction.php?faction=' + encodeURIComponent(factionCode), 'Faction');
            }

            function chestCall(payload){
                aooGestureFetch('api/faction/chests.php', payload, function(data){
                    aooResultMessage(data).then(reloadFaction);
                });
            }

            $(document).off('click.factionAssets', '.faction-chest-claim')
                .on('click.factionAssets', '.faction-chest-claim', function(){
                    chestCall({ action: 'claim', chestId: $(this).data('chest') });
                });

            $(document).off('click.factionAssets', '.faction-chest-offer')
                .on('click.factionAssets', '.faction-chest-offer', function(){
                    var chestId = $(this).data('chest');
                    var memberId = $('.faction-chest-member[data-chest="' + chestId + '"]').val();
                    if (!memberId) {
                        aooAlert('Choisissez un membre à qui offrir ce coffre.');
                        return;
                    }
                    chestCall({ action: 'offer', chestId: chestId, memberId: memberId });
                });

            $(document).off('click.factionAssets', '.faction-chest-abandon')
                .on('click.factionAssets', '.faction-chest-abandon', function(){
                    if (confirm('Abandonner ce coffre ? Il deviendra public.')) {
                        chestCall({ action: 'abandon', chestId: $(this).data('chest') });
                    }
                });

            $(document).off('click.factionAssets', '.faction-chest-inscribe')
                .on('click.factionAssets', '.faction-chest-inscribe', function(){
                    var chestId = $(this).data('chest');
                    aooPrompt('Inscription du coffre (vide pour effacer) :', $(this).attr('data-text')).then(function(text){
                        if (text !== null) {
                            chestCall({ action: 'inscribe', chestId: chestId, text: text });
                        }
                    });
                });

            $(document).off('change.factionAssets', '.faction-chest-floor')
                .on('change.factionAssets', '.faction-chest-floor', function(){
                    chestCall({ action: 'floor', plan: $(this).data('plan'), z: $(this).data('z'), open: this.checked ? 1 : 0 });
                });
        })();
        </script>
        <?php
    }
}
