/*
 * The board kept up to date while the player looks at it, as js/hud.js
 * does on the game's page: every 30 s the server says whether something
 * changed in what the board shows (App\Service\Map\BoardChanges) and
 * whether someone else changed the character's own values (a hit, a
 * spell). Not while the page is hidden, during the tutorial, or while an
 * action's result is open.
 */

const POLL_MS = 30000;

const idle = () => !document.hidden
    && sessionStorage.getItem('tutorial_active') !== 'true'
    && (document.getElementById('hud-action-modal')?.hidden ?? true);

/**
 * Polls for changes: `refresh()` redraws the board and what follows it,
 * `refreshCounters()` the top bar alone.
 */
export function keepLive({ refresh, refreshCounters }) {
    let live = document.getElementById('hud-topbar')?.dataset.live ?? '';
    let asking = false;
    const poll = async () => {
        if (asking || !idle()) {
            return;
        }
        asking = true;
        try {
            const response = await fetch('api/map/board_stale.php');
            const { stale, live: now } = response.ok ? await response.json() : {};
            if (stale) {
                await refresh();
            } else if (now !== undefined && now !== live) {
                await refreshCounters();
            }
            live = now ?? live;
        } catch {
            // Offline for a moment: the next poll asks again
        } finally {
            asking = false;
        }
    };
    setInterval(poll, POLL_MS);
    // Back on the page: what happened meanwhile, at once
    document.addEventListener('visibilitychange', poll);
}
