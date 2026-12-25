/*
 * What the mapper had in hand, kept while the page loads again (another
 * plan or level, F5) and for as long as the tab lives: each part of the
 * page gives its state and takes it back.
 */

const KEY = 'aooEditor';

function read() {
    try {
        return JSON.parse(sessionStorage.getItem(KEY)) ?? {};
    } catch {
        return {};
    }
}

/** `parts`: by name, { state(), restore(state) }; nothing is restored the first time. */
export function keepWorkspace(parts) {
    const kept = read();
    for (const [name, part] of Object.entries(parts)) {
        if (kept[name] !== undefined) {
            part.restore(kept[name]);
        }
    }
    window.addEventListener('pagehide', () => {
        sessionStorage.setItem(KEY, JSON.stringify(Object.fromEntries(Object.entries(parts).map(([name, part]) => [name, part.state()]))));
    });
}
