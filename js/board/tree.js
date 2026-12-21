/*
 * A tree of text and tags from the server (Str::richTextTree for what a
 * player wrote, HtmlTree for what the game stored and for forum posts) as
 * DOM nodes, without parsing HTML. Only the tags and addresses the server
 * lets through are built here too.
 */

const TAGS = new Set([
    'b', 'i', 'u', 'em', 'del', 'br', 'sup', 'strong', 'div', 'span', 'font',
    // A forum post's (HtmlTree::ofPost)
    'ul', 'ol', 'li', 'pre', 'code', 'blockquote', 'a', 'img', 'iframe',
]);
// What an address may be, as the server checked it: relative, or of these schemes; a frame, a YouTube video
const SCHEMES = ['http', 'https', 'ftp', 'mailto'];
const VIDEO = 'https://www.youtube.com/embed/';
function safe(tag, name, value) {
    if (tag === 'iframe' && name === 'src') {
        return value.startsWith(VIDEO);
    }
    const scheme = /^([^/?#]*?):/.exec(value)?.[1].trim().toLowerCase();
    return (name !== 'href' && name !== 'src') || scheme === undefined || SCHEMES.includes(scheme);
}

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
            if (safe(piece.tag, name, value)) {
                tag.setAttribute(name, value);
            }
        }
        tag.append(drawTree(piece.children ?? []));
        fragment.append(tag);
    }
    return fragment;
}
