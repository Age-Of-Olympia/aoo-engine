/*
 * A tree of text and tags from the server (Str::richTextTree for what a
 * player wrote, HtmlTree for what the game stored) as DOM nodes, without
 * parsing HTML. Only the tags the server lets through are built here too.
 */

const TAGS = new Set(['b', 'i', 'u', 'em', 'del', 'br', 'sup', 'strong', 'div', 'span', 'font']);

/** The nodes of `tree`: strings, and {tag, attrs, children}. */
export function drawTree(tree) {
    const fragment = document.createDocumentFragment();
    for (const piece of tree) {
        if (typeof piece === 'string') {
            fragment.append(piece);
            continue;
        }
        if (!TAGS.has(piece.tag)) {
            fragment.append(drawTree(piece.children ?? []));
            continue;
        }
        const tag = document.createElement(piece.tag);
        for (const [name, value] of Object.entries(piece.attrs ?? {})) {
            tag.setAttribute(name, value);
        }
        tag.append(drawTree(piece.children ?? []));
        fragment.append(tag);
    }
    return fragment;
}
