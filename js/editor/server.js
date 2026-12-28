/* The editor's requests (api/editor/): JSON both ways. */

import { spread } from '../board/api.js';

// The plan and level on screen, sent with every request: the server's camera may have gone elsewhere from another tab
let shown = null;

/** Tells which board the page shows: what the next requests are about. */
export function showing({ plan, z }) {
    shown = { plan, z };
}

/** What the server refuses, its reason as the message. */
export class Refusal extends Error {}

/** A change's answer carries the board as it is now (EditorRequest::change). */
export async function request(name, body = {}) {
    const response = await fetch(`api/editor/${name}.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ shown, ...body }),
    });
    if (response.ok) {
        const answer = await response.json();
        if (answer.board) {
            spread(answer.board);
        }
        return answer;
    }
    const { error } = await response.json().catch(() => ({}));
    throw new Refusal(error ?? `Erreur du serveur (${response.status}).`);
}
