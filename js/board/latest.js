/**
 * Of several answers asked for one after another, only the last one asked
 * counts, whatever order they come in:
 *
 *     const isLast = asked();
 *     const answer = await fetch(…);
 *     if (!isLast()) return;
 */
export function latest() {
    let last = 0;
    return () => {
        const mine = ++last;
        return () => mine === last;
    };
}
