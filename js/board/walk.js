/*
 * The character's steps. The board slides one cell at once and the step
 * goes through api/board/move.php (the game's step rules): moved, the
 * answer brings all that the page shows around the character; refused, the
 * board slides back; a question (dig bare-handed, jump, a choice) opens a
 * dialog, and its answer goes with the same step again.
 */

import { failure, postStep } from './api.js';
import { ask } from './dialog.js';
import { motionOff } from './motion.js';
import { cellLeft, cellTop, node } from './svg.js';
import { tutorialFollows, tutorialHolds } from './tutorial-hooks.js';

export class Walk {
    /**
     * `asks()`: what each request tells of the page; `tell(result)`: what
     * the server said; `arrived(result)`: moved, dead of it, or a turn started;
     * `lost()`: the page no longer knows where the character stands.
     */
    constructor(stage, { asks, tell, arrived, lost }) {
        Object.assign(this, { stage, asks, tell, arrived, lost });
        this.moving = false;
    }

    /** A step by [dx, dy]; [0, 0] takes the passage under one's feet. */
    async step(dx, dy) {
        const { stage } = this;
        if (!stage.board || this.moving || stage.tilted() || tutorialHolds()) {
            return;
        }
        this.moving = true;
        stage.hold();
        try {
            await stage.settled();
            if (stage.tilted()) {
                return;
            }
            stage.aim(null);
            this.tell();
            const [x, y] = [stage.here()[0] + dx, stage.here()[1] + dy];
            const request = { x, y };
            let { result, slid } = await this.attempt(request, stage.blocked([x, y]) ? null : [dx, dy]);
            while (result.status === 'asks') {
                const answer = await ask(result.question);
                if (answer === null) {
                    return;
                }
                request[result.question.field] = answer;
                ({ result, slid } = await this.attempt(request, [dx, dy]));
            }
            if (result.status === 'invalid') {
                // The character is no longer where the page shows it (another tab, a teleport)
                this.tell({ message: 'Votre personnage n\'est plus à cet endroit : le plateau a été relu.' });
                this.lost();
                return;
            }
            this.tell(result);
            if (result.status === 'moved' || result.status === 'died' || result.turn) {
                // The new board, no sooner than the slide's end
                await slid;
                await this.arrived(result);
            }
        } catch (error) {
            this.tell({ message: failure(error) });
            // Walked or not, the page goes back to what the server knows
            this.lost();
        } finally {
            this.moving = false;
            stage.release();
        }
    }

    // Asks for a step, the board sliding by `delta` meanwhile; `slid`: when the slide ends. Not moved, it is undone first
    async attempt(request, delta) {
        const slide = delta && (delta[0] || delta[1]) ? this.stage.slide(delta) : null;
        tutorialFollows(slide?.finished);
        let moved = false;
        // What was asked of the board until now, the step's answer brings
        this.stage.missed = false;
        try {
            const result = await this.waiting(postStep({ ...request, ...this.asks() }));
            moved = result.status === 'moved';
            return { result, slid: slide?.finished };
        } finally {
            if (slide && !moved) {
                const undone = slide.back();
                tutorialFollows(undone);
                await undone;
            }
        }
    }

    /* A step the server is slow to answer: past 600 ms, a small gear
     * turns on the character's cell until the answer (js/hud.js) */
    async waiting(answer) {
        const [x, y] = this.stage.here();
        const gear = node('image', {
            id: 'board-step-pending', href: 'img/ui/view/gear.webp', width: 20, height: 20,
            x: cellLeft(x) + 30, y: cellTop(y), 'pointer-events': 'none',
            style: 'transform-box: fill-box; transform-origin: center',
        });
        const late = setTimeout(() => {
            this.stage.svg.append(gear);
            if (!motionOff()) {
                gear.animate([{ transform: 'rotate(0deg)' }, { transform: 'rotate(360deg)' }], { duration: 1000, iterations: Infinity });
            }
        }, 600);
        try {
            return await answer;
        } finally {
            clearTimeout(late);
            gear.remove();
        }
    }
}
