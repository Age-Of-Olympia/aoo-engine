/* The editor's requests (api/editor/): JSON both ways. */

/** What the server refuses, its reason as the message. */
export class Refusal extends Error {}

export async function request(name, body = {}) {
    const response = await fetch(`api/editor/${name}.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    });
    if (response.ok) {
        return response.json();
    }
    const { error } = await response.json().catch(() => ({}));
    throw new Refusal(error ?? `Erreur du serveur (${response.status}).`);
}
