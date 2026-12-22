/* The editor's requests to tiled.php, which answers text or a little HTML. */

/** Posts `fields`; an object among them goes as PHP reads it back (zone[beginX]). A refusal throws its text. */
export async function send(fields) {
    const body = new URLSearchParams();
    for (const [name, value] of Object.entries(fields)) {
        if (typeof value === 'object') {
            Object.entries(value).forEach(([key, inner]) => body.set(`${name}[${key}]`, inner));
        } else {
            body.set(name, value);
        }
    }
    const response = await fetch('tiled.php', { method: 'POST', body });
    const answer = await response.text();
    if (!response.ok) {
        throw new Error(answer);
    }
    return answer;
}

/** The answer's HTML, parsed without running or loading anything. */
export const parsed = (html) => new DOMParser().parseFromString(html, 'text/html').body;

export const plainText = (html) => parsed(html).textContent.trim();
