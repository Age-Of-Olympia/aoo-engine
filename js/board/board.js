/*
 * The new board in play: what each gesture does (gestures.js), on the board
 * (stage.js), with the character's steps (walk.js), the cell looked at
 * (selection-control.js) and the actions. A click on a cell looks at it; on
 * one of the eight around the character it also shows the step arrow, a
 * second click takes the step.
 */

import { actionArmed } from './action-hint.js';
import { showAdminCoords } from './admin-coords.js';
import { failure, postAction, postJson, postTurn, refusedOutright } from './api.js';
import { BuildPicker } from './build-picker.js';
import { refreshCounters, showCharacter } from './counters.js';
import { askText, confirm } from './dialog.js';
import { element } from './dom.js';
import { mountGestures } from './gestures.js';
import { tutorialRuns } from './page-state.js';
import { biomeShown, groundNews, turnNews } from './ground-news.js';
import { actionReport, deathReports, ownDeath, rollsDice, traceOf } from './message.js';
import { createSelection } from './selection-control.js';
import { covered, showResult, withDice } from './sheet.js';
import { Stage } from './stage.js';
import { node } from './svg.js';
import { tutorialActed, tutorialMoved } from './tutorial-hooks.js';
import { Walk } from './walk.js';

const refused = (message) => ({ nodes: [element('div', 'action-blocked', message)], rolls: false });

class BoardPlay {
    constructor(svg, status, panels, hooks) {
        this.status = status;
        this.hooks = hooks;
        this.picker = null;
        this.stage = new Stage(svg, { projection: hooks.projection, onFailure: (error) => this.tell({ message: failure(error) }) });
        this.walk = new Walk(this.stage, {
            asks: () => this.asks(),
            tell: (result) => this.tell(result),
            arrived: (result) => this.arrived(result),
            lost: () => this.readAll(),
        });
        this.selection = createSelection(panels, {
            act: (card, action) => this.act(card, action),
            // What lies on one's own cell, picked up (pickup.php answers a sentence)
            pick: (fields) => this.pick(fields),
            butcher: (x, y) => this.butcher(x, y),
            takePassage: () => this.step(0, 0),
        }, () => this.stage.board?.weather?.label ?? '');
    }

    // What a request tells the server of the page: the levels it shows, the last event its feed has
    asks() {
        return { projection: this.hooks.projection?.wanted() ?? false, feedLogId: this.hooks.lastEvent() };
    }

    // What the server said of a step: deaths, its message; what the ground did comes with the arrival
    tell({ deathReports: deaths = [], message = '' } = {}) {
        const said = [...deathReports(deaths), ...(message ? [message] : [])];
        this.status.replaceChildren(...said.flatMap((line, i) => (i ? [element('br'), line] : [line])));
    }

    /** The board and the character's values, read again: something changed elsewhere. */
    redraw() {
        refreshCounters();
        return this.stage.refresh();
    }

    // The whole page around the character, wherever they now stand; during a step, once it is over
    async readAll() {
        await this.redraw();
        this.hooks.onMoved();
        this.hooks.onChanged();
        this.selection.look(...this.stage.here());
    }

    // All that a step or an action changed, come with its result (Scene::after)
    async showScene({ board, character, cell, feedChanged }, walked = {}) {
        await this.stage.show(board, walked);
        showCharacter(character);
        if (feedChanged) {
            this.hooks.onEvents();
        }
        if (cell) {
            this.selection.showOwnCell(cell);
        }
    }

    /* The turn a gesture started, told once what it changed is drawn; died
     * of the last one's losses, the game's page shows the death screen */
    tellTurn(turn) {
        if (turn?.died) {
            location.href = 'index.php';
        } else if (turn) {
            turnNews(turn);
        }
    }

    /** After a gesture another page answered: the turn it starts, the board and the character's values. */
    async acted() {
        let turn = null;
        try {
            turn = await postTurn();
        } catch (error) {
            // The gesture is done: the turn waits for the next one
            console.error(error);
        }
        await this.redraw();
        this.tellTurn(turn);
    }

    step(dx, dy) {
        return this.walk.step(dx, dy);
    }

    async arrived(result) {
        if (result.status === 'died') {
            // The death screen is armed: the game's page shows it
            location.href = 'index.php';
            return;
        }
        const biomeBefore = biomeShown();
        if (result.scene) {
            await this.showScene(result.scene, result.monsterPaths);
            groundNews(biomeShown() === biomeBefore ? '' : biomeShown(), result);
            tutorialMoved(this.stage.board.sight);
            this.hooks.onMoved();
        } else {
            groundNews('', result);
            // Moved, but the server could not tell the rest: asked for once the step is over
            this.readAll().then(() => tutorialMoved(this.stage.board.sight));
        }
        this.tellTurn(result.turn);
        if (result.fishBites && await confirm('Ça mord !\nPêcher ?')) {
            location.href = 'fish.php';
        }
    }

    /* An action from the card: its text first when it carries one; the
     * result in the HUD's sheet, dice first when it rolls some; the board
     * and the card read again (wounds, a building gone…) */
    async act(card, action, request = null) {
        const body = request ?? { action: action.name, targetId: card.id, seenAt: card.at };
        if (!request && action.askText) {
            const text = await askText(action.askText.label, action.askText.default);
            if (text === null) {
                return;
            }
            body.text = text;
        }
        if (await this.perform(body, () => this.act(card, action, body))) {
            await this.selection.lookAgain(card.id);
            // The card, drawn again, says it again
            if (tutorialRuns()) {
                showResult(this.said);
            }
        }
    }

    /**
     * Runs the action `body`, its result in the sheet (`replay` behind
     * « Refaire ») and the board drawn again. True when it ran.
     */
    async perform(body, replay) {
        let ran = false;
        let repeatable = false;
        let trace = null;
        let scene = null;
        let walked = {};
        let turn = null;
        let unsure = false;
        const nodes = await withDice(async () => {
            let result;
            try {
                result = await postAction({ ...body, ...this.asks() });
            } catch (error) {
                const said = failure(error);
                if (refusedOutright(error)) {
                    return refused(said);
                }
                // No answer does not mean nothing was done: the board and the counters say what it cost
                unsure = true;
                return refused('Pas de réponse du serveur. Votre action est peut-être passée : regardez vos compteurs et les évènements avant de recommencer.');
            }
            ran = result.status === 'ran';
            repeatable = ran && result.repeatable;
            ({ scene, turn, monsterPaths: walked } = result);
            trace = ran ? traceOf(result.report) : null;
            return ran
                ? { nodes: [...deathReports(result.deathReports), ...actionReport(result.report), ...(result.died ? [ownDeath()] : [])], rolls: rollsDice(result.report) }
                : refused(result.message);
        });
        this.said = nodes;
        showResult(nodes, repeatable ? replay : null);
        if (unsure) {
            this.redraw();
            this.hooks.onChanged();
        }
        if (ran) {
            tutorialActed(body.action);
        }
        if (ran || turn) {
            // During a step, the board is read again once it is over
            await (this.walk.moving || !scene ? this.redraw() : this.showScene(scene, walked));
            // A shot's line of fire, once the board is drawn again
            if (trace) {
                this.stage.lineOfFire.show(trace);
            }
            this.tellTurn(turn);
        }
        return ran;
    }

    async pick(fields) {
        try {
            const response = await fetch('pickup.php', { method: 'POST', body: new URLSearchParams(fields) });
            this.tell({ message: await response.text() });
        } catch (error) {
            this.tell({ message: failure(error) });
            return;
        }
        await this.acted();
        await this.selection.lookAgain(0);
    }

    /* A carcass beside the character: its loot goes to the bags, the events
     * tell it; only what did not fit is said */
    async butcher(x, y) {
        try {
            const { error, result } = await postJson('api/monster/butcher.php', { x, y });
            this.tell({ message: error ?? result?.message ?? '' });
        } catch (failed) {
            this.tell({ message: failure(failed) });
            return;
        }
        await this.acted();
        this.hooks.onChanged();
        await this.selection.lookAgain(0);
    }

    /**
     * Chooses the cell for a build from the inventory (`pending`: the
     * action, the item, its form and picture, for whom), then builds there.
     */
    pickBuildCell(pending) {
        this.picker?.leave();
        const { stage } = this;
        stage.aim(null);
        // The cell is chosen on the flat board
        stage.projection?.close();
        const layer = node('g', { id: 'board-build-picker' });
        stage.svg.append(layer);
        this.picker = new BuildPicker(pending, stage.board, layer, (x, y) => this.perform({
            action: pending.action, itemId: pending.itemId, buildX: x, buildY: y, buildFor: pending.buildFor ?? 'self',
        }, null), () => {
            this.picker = null;
            stage.over = null;
            layer.remove();
        });
        // Over each board drawn while the cell is being chosen
        stage.over = (board) => {
            stage.svg.append(layer);
            this.picker.moveTo(board);
        };
        this.picker.start();
    }

    hover(cell) {
        this.picker?.hover(cell());
    }

    click(cell) {
        const { stage } = this;
        if (!stage.board) {
            return;
        }
        if (this.picker) {
            this.picker.click(cell);
            return;
        }
        stage.lineOfFire.clear();
        const [dx, dy] = [cell[0] - stage.here()[0], cell[1] - stage.here()[1]];
        if (stage.aimed && String(stage.aimed) === String(cell)) {
            stage.aim(null);
            this.step(dx, dy);
            return;
        }
        // The arrow, unless the step would be refused
        stage.aim(stage.steppable(cell) ? cell : null);
        this.selection.look(...cell);
    }

    press(cell) {
        this.stage.lineOfFire.ask(...cell);
    }

    /* A right click selects the cell and traces the line of fire to it:
     * what one traces is what one hits. An admin also gets the cell's
     * coordinates and a way to teleport there */
    async trace(cell, event) {
        const { board, lineOfFire } = this.stage;
        if (!board) {
            return;
        }
        if (board.admin) {
            showAdminCoords(cell, board.sight, event, async () => {
                await this.redraw();
                this.hooks.onMoved();
                this.hooks.onChanged();
            });
        }
        await Promise.all([this.selection.look(...cell), lineOfFire.ask(...cell)]);
    }
}

/**
 * Draws the board in `svg` and plays it; the selection lives in
 * `panels.strip` and `panels.actions`, `status` tells what the server
 * answered. Hooks: onMoved after a step, onChanged after anything that
 * changes the feeds, onEvents when the events feed has news since
 * lastEvent(), `projection` around a redraw.
 */
export async function loadBoard(svg, status, panels, {
    onMoved = () => {}, onChanged = () => {}, onEvents = onChanged, lastEvent = () => 0, projection = null,
} = {}) {
    const play = new BoardPlay(svg, status, panels, { onMoved, onChanged, onEvents, lastEvent, projection });
    mountGestures(svg, play, covered);
    document.addEventListener('board:option', ({ detail }) => play.stage.switchOption(detail));
    // Tilted, the step's mark goes: the projection is only a view
    document.addEventListener('board:tilted', () => play.stage.aim(null));

    // The page comes with the character's values: only the board is read
    await play.stage.refresh();
    // A tutorial drives the selection itself: looking at a cell behind its back would validate steps not taken
    if (!play.stage.board.tutorial) {
        play.selection.reopen(play.stage.board.sight);
    }

    const followed = async (drawn) => {
        await drawn;
        onChanged();
        // An action awaits its second click: the card stays as it is
        if (!actionArmed()) {
            await play.selection.lookAgain();
        }
    };

    return {
        // The cell in the strip again (one's message of the day shows on one's card)
        refreshSelection: () => play.selection.lookAgain(),
        redraw: () => play.redraw(),
        // A build from the inventory: its cell chosen on the board
        pickBuildCell: (pending) => play.pickBuildCell(pending),
        // An action on oneself from a screen in the panel (equipping…): its result in the sheet, the card looked at again
        async actOnSelf(body, replay) {
            if (await play.perform(body, replay)) {
                await play.selection.lookAgain();
            }
        },
        // Something changed without the player: the board, the counters, the feeds, the card. It starts no turn
        refresh: () => followed(play.redraw()),
        // The player did something in a screen of the panel: the same, and the turn it starts
        acted: () => followed(play.acted()),
    };
}
